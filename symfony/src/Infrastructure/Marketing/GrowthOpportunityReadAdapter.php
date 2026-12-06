<?php
declare(strict_types=1);

namespace App\Infrastructure\Marketing;

use DomainException;
use Domains\Growth\Application\Contract\GrowthApplicationBoundary;
use Domains\Marketing\Application\Contract\MarketingGrowthOpportunityReadPort;
use Kernel\Module\ActiveModuleResolver;

/** Only Growth-owned read contracts; no direct cross-domain SQL or mutation. */
final readonly class GrowthOpportunityReadAdapter implements MarketingGrowthOpportunityReadPort
{
    public function __construct(
        private GrowthApplicationBoundary $growth,
        private ActiveModuleResolver $modules,
    ) {}

    public function snapshot(string $organizationId,string $candidateId): array
    {
        if (!$this->modules->isEnabled($organizationId,'growth')
            || !preg_match('/^GCND-[A-F0-9]{20}$/D',$candidateId)) {
            throw new DomainException('Growth opportunity unavailable.');
        }
        $candidate=$this->growth->viewCandidate($organizationId,$candidateId);
        if ($candidate===null || ($candidate['organization_id']??null)!==$organizationId
            || ($candidate['candidate_id']??null)!==$candidateId
            || !in_array($candidate['status']??null,['qualified','ready_for_handoff','handoff_pending','handed_off'],true)
            || !in_array($candidate['target_domain']??null,['sales','marketing'],true)
            || !in_array($candidate['opportunity_type']??null,['customer_acquisition','customer_expansion','reactivation'],true)
            || !is_array($candidate['rationale']??null) || !is_array($candidate['score']??null)
            || !is_string($candidate['updated_at']??null) || $candidate['updated_at']==='') {
            throw new DomainException('Qualified commercial Growth opportunity unavailable.');
        }
        $ids=$candidate['signal_ids']??null;
        if (!is_array($ids)||!array_is_list($ids)||$ids===[]||count($ids)>50) {
            throw new DomainException('Bounded Growth signal evidence unavailable.');
        }
        foreach ($ids as $id) {
            if (!is_string($id)||!preg_match('/^GSIG-[A-F0-9]{20}$/D',$id)) {
                throw new DomainException('Invalid Growth signal reference.');
            }
        }
        if (count(array_unique($ids))!==count($ids)) throw new DomainException('Duplicate Growth signal reference.');
        sort($ids,SORT_STRING);
        $proof=[];
        foreach ($ids as $id) {
            $signal=$this->growth->viewSignal($organizationId,$id);
            if ($signal===null||($signal['organization_id']??null)!==$organizationId
                ||($signal['signal_id']??null)!==$id
                ||!is_string($signal['source_reference']??null)||trim($signal['source_reference'])===''
                ||!is_string($signal['occurred_at']??null)||$signal['occurred_at']===''
                ||!is_array($signal['facts']??null)||$signal['facts']===[]) {
                throw new DomainException('Native Growth signal readback unavailable.');
            }
            // Source facts stay in Growth. Only the digest and references cross the boundary.
            $proof[]=$signal;
        }
        $snapshot=[
            'model'=>'growth-commercial-evidence-v1',
            'candidate_id'=>$candidateId,
            'candidate_status'=>$candidate['status'],
            'target_domain'=>$candidate['target_domain'],
            'candidate_updated_at'=>$candidate['updated_at'],
            'signal_ids'=>$ids,
            'evidence_sha256'=>hash('sha256',json_encode([$organizationId,$candidateId,$candidate['status'],
                $candidate['target_domain'],$candidate['opportunity_type'],$candidate['updated_at'],
                $candidate['rationale'],$candidate['score'],$proof],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        ];
        return $snapshot;
    }
}
