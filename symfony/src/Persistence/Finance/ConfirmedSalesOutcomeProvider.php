<?php
declare(strict_types=1);

namespace App\Persistence\Finance;

use App\Persistence\Federation\FederationOutcomeSourceNotReady;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use DomainException;
use Domains\Finance\Domain\ConfirmedSaleEvidence;
use Domains\Sales\Application\Contract\SalesCommerceOrderEvidencePort;
use Domains\Sales\Application\Contract\SalesCommerceOrderLifecycleEvidencePort;
use Kernel\Module\ActiveModuleResolver;
use Platform\Orchestration\Goal\FederationCommercialGoalProfile;
use Platform\Orchestration\Goal\GoalOutcomeEvidenceProviderInterface;

/** Finance-owned period query. Sales is consumed only through its trusted read ports. */
final readonly class ConfirmedSalesOutcomeProvider implements GoalOutcomeEvidenceProviderInterface
{
    private const MAX_ORDERS = 500;
    private const MAX_EVENTS = 500;
    private const MAX_TOTAL_EVENTS = 4000;

    public function __construct(
        private Connection $db,
        private SalesCommerceOrderEvidencePort $placements,
        private SalesCommerceOrderLifecycleEvidencePort $lifecycles,
        private ActiveModuleResolver $modules,
    ) {}

    public function domain(): string { return 'finance'; }
    public function supports(string $criterionId): bool { return $criterionId === FederationCommercialGoalProfile::METRIC; }

    public function observe(string $organizationId, string $criterionId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if (!$this->supports($criterionId) || $organizationId === '' || strlen($organizationId)>40 || $to <= $from) {
            throw new DomainException('Invalid confirmed sales observation scope.');
        }
        foreach (['sales','finance'] as $domain) {
            if (!$this->modules->isEnabled($organizationId,$domain)) {
                throw new FederationOutcomeSourceNotReady('Required confirmed sales Domain is disabled.');
            }
        }
        $utc = new DateTimeZone('UTC');
        $start = $from->setTimezone($utc)->format('Y-m-d H:i:s.u');
        $end = $to->setTimezone($utc)->format('Y-m-d H:i:s.u');
        // A new sale necessarily has reconciled cash in the same window.
        // Load all reconciled entries before the cutoff for each candidate.
        $candidates = $this->db->fetchAllAssociative(
            'SELECT DISTINCT r.order_id,b.currency,b.order_total_minor
             FROM cos_finance_order_reconciliations r
             JOIN cos_finance_order_balances b ON b.organization_id=r.organization_id AND b.order_id=r.order_id
             WHERE r.organization_id=? AND BINARY r.organization_id=BINARY ?
               AND r.created_at>=? AND r.created_at<?
             ORDER BY r.order_id LIMIT '.(self::MAX_ORDERS+1),
            [$organizationId,$organizationId,$start,$end],
        );
        if (count($candidates)>self::MAX_ORDERS) throw new FederationOutcomeSourceNotReady('Confirmed sales cohort exceeds bounded read coverage.');
        $count=0;
        $readEvents=0;
        $refs=[];
        foreach ($candidates as $candidate) {
            $order=(string)$candidate['order_id'];
            $placement=$this->placements->placement($organizationId,$order);
            if ($placement===null) throw new DomainException('Finance reconciliation has no native Sales placement.');
            $placed=ConfirmedSaleEvidence::time($placement['occurred_at']??null);
            if ($placed<$from || $placed>=$to) continue;
            $events=[];
            $cursor=1;
            do {
                $page=$this->lifecycles->lifecycleEvidence($organizationId,$order,$cursor,100);
                if ($page===null || !is_array($page['events']??null) || !is_bool($page['has_more']??null)
                    || !is_int($page['next_after_revision']??null) || $page['next_after_revision']<$cursor
                    || ($page['has_more'] && $page['next_after_revision']===$cursor)) {
                    throw new DomainException('Native Sales lifecycle evidence unavailable or malformed.');
                }
                array_push($events,...$page['events']);
                if (count($events)>self::MAX_EVENTS) throw new FederationOutcomeSourceNotReady('Sales history exceeds bounded read coverage.');
                $cursor=$page['next_after_revision'];
                $last=$page['events']===[]?null:$page['events'][count($page['events'])-1];
            } while ($page['has_more'] && ($last===null || ConfirmedSaleEvidence::time($last['occurred_at']??null)<$to));
            $rows=$this->db->fetchAllAssociative(
                'SELECT r.organization_id,r.order_id,r.id AS reconciliation_id,r.operation_id,r.revision,r.created_at,
                        r.actor_id,r.source_account,o.actor_id AS registration_actor,o.source_account AS registration_account,
                        o.kind,o.amount_minor,o.parent_id
                 FROM cos_finance_order_reconciliations r
                 LEFT JOIN cos_finance_order_operations o ON o.organization_id=r.organization_id AND o.id=r.operation_id AND o.order_id=r.order_id
                 WHERE r.organization_id=? AND BINARY r.organization_id=BINARY ? AND r.order_id=? AND r.created_at<?
                 ORDER BY r.revision LIMIT '.(self::MAX_EVENTS+1),
                [$organizationId,$organizationId,$order,$end],
            );
            if (count($rows)>self::MAX_EVENTS) throw new FederationOutcomeSourceNotReady('Finance history exceeds bounded read coverage.');
            if ($rows===[]) throw new DomainException('Candidate reconciliation disappeared.');
            $readEvents+=count($events)+count($rows);
            if ($readEvents>self::MAX_TOTAL_EVENTS) throw new FederationOutcomeSourceNotReady('Commercial journal exceeds bounded aggregate coverage.');
            $proof=ConfirmedSaleEvidence::qualify($organizationId,$order,$placement,$events,$rows,
                (string)$candidate['currency'],(int)$candidate['order_total_minor'],$from,$to);
            if ($proof!==null) { ++$count; array_push($refs,...$proof); }
        }
        $source='finance.confirmed_sales_by_native_placement.v1';
        $windowStart=$from->format('Y-m-d\\TH:i:s.uP');
        $windowEnd=$to->format('Y-m-d\\TH:i:s.uP');
        // A successful, bounded query with zero results has reproducible
        // aggregate provenance, not a made-up Sale receipt.
        $aggregate=hash('sha256',json_encode([$source,$organizationId,$windowStart,$windowEnd,$count,$refs],JSON_THROW_ON_ERROR));
        return ['value'=>$count,'evidence'=>['finance:confirmed_sales:v1:'.$aggregate,...$refs],
            'source'=>$source,'window_start'=>$windowStart,'window_end'=>$windowEnd,'attribution'=>'temporal_only'];
    }
}
