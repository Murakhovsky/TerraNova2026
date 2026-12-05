<?php
declare(strict_types=1);
namespace Domains\Marketing\Infrastructure\Persistence\MySql;

use DomainException;
use Domains\Marketing\Application\Contract\MarketingCampaignRepository;
use PDO;
use PDOException;
use Throwable;

final readonly class MysqlMarketingCampaignRepository implements MarketingCampaignRepository
{
    public function __construct(private PDO $connection) {}

    public function createDraft(string $organizationId, string $ownerId, array $draft, string $idempotencyKey): array
    {
        // The request identity includes the candidate ID, not a mutable readback.
        // A replay never replaces the initial immutable source snapshot.
        $request=$draft;
        unset($request['growth_source']);
        if (isset($draft['growth_candidate_id']) && (($draft['growth_source']['candidate_id']??null)!==$draft['growth_candidate_id'])) {
            throw new DomainException('Growth source snapshot required.');
        }
        if (isset($draft['growth_source'])&&!isset($draft['growth_candidate_id'])) throw new DomainException('Unexpected Growth source snapshot.');
        $fingerprint = self::fingerprint($request);
        $pdo = $this->connection;
        try {
            $pdo->beginTransaction();
            $statement = $pdo->prepare('SELECT campaign_id, fingerprint FROM marketing_campaign_intents WHERE organization_id=? AND BINARY organization_id=BINARY ? AND idempotency_key=? FOR UPDATE');
            $statement->execute([$organizationId,$organizationId,$idempotencyKey]);
            $existing = $statement->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                if (!hash_equals((string)$existing['fingerprint'], $fingerprint)) throw new DomainException('Idempotency conflict.');
                $pdo->commit();
                return $this->get($organizationId, (string)$existing['campaign_id']) ?? throw new DomainException('Missing committed draft.');
            }
            $id = 'mkt-'.bin2hex(random_bytes(12));
            $pdo->prepare('INSERT INTO marketing_campaigns (organization_id,id,owner_id,name,business_objective,brief,product_refs_json,status,revision) VALUES (?,?,?,?,?,?,?, ?,1)')
                ->execute([$organizationId,$id,$ownerId,$draft['name'],$draft['business_objective'],$draft['brief'],json_encode($draft['product_refs'], JSON_THROW_ON_ERROR),'DRAFT']);
            $pdo->prepare('INSERT INTO marketing_campaign_revisions (organization_id,campaign_id,revision,actor_id,snapshot_json,reason) VALUES (?,?,1,?,?,?)')
                ->execute([$organizationId,$id,$ownerId,json_encode($draft, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),'initial_draft']);
            $pdo->prepare('INSERT INTO marketing_campaign_intents (organization_id,idempotency_key,fingerprint,campaign_id) VALUES (?,?,?,?)')
                ->execute([$organizationId,$idempotencyKey,$fingerprint,$id]);
            $pdo->commit();
            return $this->get($organizationId,$id) ?? throw new DomainException('Committed draft missing.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException && $e->getCode() === '23000') {
                $stmt=$pdo->prepare('SELECT campaign_id,fingerprint FROM marketing_campaign_intents WHERE organization_id=? AND BINARY organization_id=BINARY ? AND idempotency_key=?');
                $stmt->execute([$organizationId,$organizationId,$idempotencyKey]);
                $entry=$stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($entry)) {
                    if (!hash_equals((string)$entry['fingerprint'],$fingerprint)) throw new DomainException('Idempotency conflict.');
                    return $this->get($organizationId,(string)$entry['campaign_id']) ?? throw new DomainException('Draft receipt missing.');
                }
            }
            throw $e;
        }
    }

    public function draftReceipt(string $organizationId,array $request,string $idempotencyKey): ?array
    {
        $statement=$this->connection->prepare('SELECT campaign_id,fingerprint FROM marketing_campaign_intents WHERE organization_id=? AND BINARY organization_id=BINARY ? AND idempotency_key=?');
        $statement->execute([$organizationId,$organizationId,$idempotencyKey]);
        $existing=$statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($existing)) return null;
        if (!hash_equals((string)$existing['fingerprint'],self::fingerprint($request))) throw new DomainException('Idempotency conflict.');
        return $this->get($organizationId,(string)$existing['campaign_id']) ?? throw new DomainException('Missing committed draft.');
    }

    private static function fingerprint(array $request): string
    {
        return hash('sha256',json_encode($request,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function get(string $organizationId, string $campaignId): ?array
    {
        $stmt=$this->connection->prepare('SELECT c.id,c.owner_id,c.name,c.business_objective,c.brief,c.product_refs_json,c.status,c.revision,c.created_at,c.updated_at,r.snapshot_json AS initial_snapshot FROM marketing_campaigns c LEFT JOIN marketing_campaign_revisions r ON r.organization_id=c.organization_id AND r.campaign_id=c.id AND r.revision=1 WHERE c.organization_id=? AND BINARY c.organization_id=BINARY ? AND c.id=?');
        $stmt->execute([$organizationId,$organizationId,$campaignId]);
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::normalize($row) : null;
    }

    public function search(string $organizationId, string $query = '', int $limit = 50, int $offset = 0): array
    {
        if($organizationId===''||$limit<1||$limit>100||$offset<0||$offset>200000||mb_strlen($query)>180)throw new DomainException('Invalid campaign page.');
        $stmt=$this->connection->prepare("SELECT c.id,c.owner_id,c.name,c.business_objective,c.brief,c.product_refs_json,c.status,c.revision,c.created_at,c.updated_at,r.snapshot_json AS initial_snapshot
            FROM marketing_campaigns c LEFT JOIN marketing_campaign_revisions r ON r.organization_id=c.organization_id AND r.campaign_id=c.id AND r.revision=1 WHERE c.organization_id=? AND BINARY c.organization_id=BINARY ? AND c.name LIKE ? ESCAPE '!'
            ORDER BY c.updated_at DESC,c.id DESC LIMIT ".$limit.' OFFSET '.$offset);
        $stmt->execute([$organizationId,$organizationId,'%'.strtr($query,['!'=>'!!','%'=>'!%','_'=>'!_']).'%']);
        return array_map(self::normalize(...),$stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function normalize(array $row): array
    {
        $row['product_refs'] = json_decode((string)($row['product_refs_json'] ?? '[]'), true, 32, JSON_THROW_ON_ERROR);
        unset($row['product_refs_json']);
        $initial=json_decode((string)($row['initial_snapshot']??'{}'),true,32,JSON_THROW_ON_ERROR);
        unset($row['initial_snapshot']);
        if (is_array($initial['growth_source']??null)) $row['growth_source']=$initial['growth_source'];
        $row['revision'] = (int)$row['revision'];
        return $row;
    }
}
