<?php
declare(strict_types=1);

use Domains\Sales\Application\Contract\ClientCaseCommandRepositoryInterface;
use Domains\Sales\Application\Contract\ClientCaseReadModelInterface;
use Domains\Sales\Application\Service\SalesInboundService;
use Kernel\Event\Contract\EventStoreInterface;
use Kernel\Event\DomainEvent;
use Kernel\Event\EventBus;
use Kernel\Transaction\Contract\TransactionManagerInterface;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

function ensure(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

$transactions = new class implements TransactionManagerInterface {
    private bool $active = false;
    public function transactional(callable $operation): mixed { $was = $this->active; $this->active = true; try { return $operation(); } finally { $this->active = $was; } }
    public function isActive(): bool { return $this->active; }
    public function afterCommit(callable $callback): void { $callback(); }
};
$events = [];
$store = new class($events) implements EventStoreInterface {
    public function __construct(private array &$events) {}
    public function append(DomainEvent $event): void { $this->events[] = $event; }
    public function find(string $eventId): ?DomainEvent { return null; }
    public function findByAggregate(string $organizationId, string $aggregateType, string $aggregateId, int $limit = 100): array { return []; }
};
$eventBus = new EventBus($store, $transactions);

$readModel = new class implements ClientCaseReadModelInterface {
    public function filters(array $query): array { return []; }
    public function cases(array $filters): array { return []; }
    public function stats(): array { return []; }
    public function case(int $id): ?array
    {
        if ($id === 10) {
            return [
                'id' => 10, 'organization_id' => 'org-1', 'person_id' => 20, 'full_name' => 'Existing Person',
                'phone' => '+380000000000', 'email' => 'old@example.test', 'telegram' => null, 'person_notes' => null,
                'type' => 'buy', 'title' => 'Existing case', 'status' => 'active', 'stage' => 'new', 'priority' => 'normal',
                'pipeline_id' => null, 'stage_id' => null,
                'assigned_user_id' => null, 'property_type_id' => null, 'location_id' => null, 'source' => 'manual',
                'budget_min' => null, 'budget_max' => null, 'currency' => 'USD', 'area_min' => null, 'area_max' => null,
                'description' => null, 'next_contact_at' => null, 'closed_at' => null,
            ];
        }
        if ($id >= 200) {
            return [
                'id' => $id, 'organization_id' => 'org-1', 'person_id' => 100 + ($id - 200), 'full_name' => 'Created Person',
                'phone' => '+3804', 'email' => null, 'telegram' => null, 'person_notes' => null,
                'type' => 'buy', 'title' => 'Created case', 'status' => 'active', 'stage' => 'new', 'priority' => 'normal',
                'pipeline_id' => null, 'stage_id' => null,
                'assigned_user_id' => null, 'property_type_id' => null, 'location_id' => null, 'source' => 'manual',
                'budget_min' => null, 'budget_max' => null, 'currency' => 'USD', 'area_min' => null, 'area_max' => null,
                'description' => null, 'next_contact_at' => null, 'closed_at' => null,
            ];
        }
        return null;
    }
    public function inboundRequests(int $caseId): array { return []; }
    public function activities(int $caseId): array { return []; }
    public function propertyMatches(int $caseId): array { return []; }
    public function requestMatches(int $caseId): array { return []; }
    public function unlinkedInboundRequests(): array { return []; }
    public function inboundFilters(array $query): array { return []; }
    public function inboundInbox(array $filters): array { return []; }
    public function inboundInboxStats(): array { return []; }
    public function leadActivities(int $leadId): array { return []; }
    public function openCaseOptions(): array { return []; }
    public function managerOptions(): array { return []; }
};

$repository = new class($transactions) implements ClientCaseCommandRepositoryInterface {
    public int $lockCalls = 0;
    public function __construct(private TransactionManagerInterface $transactions) {}
    public array $writes = [];
    private int $nextPersonId = 100;
    private int $nextCaseId = 200;
    private array $inbound = [
        40 => ['id' => 40, 'next_contact_at'=>'2030-01-01 10:00:00', 'full_name' => 'Attach Lead', 'phone' => '+3801', 'email' => null, 'status' => 'new', 'client_case_id' => null, 'assigned_user_id' => null],
        41 => ['id' => 41, 'full_name' => 'Linked Lead', 'phone' => '+3802', 'email' => null, 'status' => 'new', 'client_case_id' => 10, 'assigned_user_id' => null],
        42 => ['id' => 42, 'full_name' => 'Create Lead', 'phone' => '+3803', 'email' => null, 'status' => 'new', 'client_case_id' => null, 'assigned_user_id' => null,
            'property_id' => 50, 'property_type_id' => 7, 'location_id' => 8, 'source_page' => '/listing', 'message' => 'Interested'],
    ];
    public function activeManagerId(string $organizationId, mixed $value): ?int { return (int) $value === 5 ? 5 : null; }
    public function activePropertyTypeId(mixed $value): ?int { return (int) $value === 7 ? 7 : null; }
    public function activeLocationId(mixed $value): ?int { return (int) $value === 8 ? 8 : null; }
    public function property(int $propertyId, bool $activeOnly = false): ?array
    {
        if ($propertyId === 50) return ['id' => 50, 'public_id' => 'PR-50', 'title' => 'Property', 'status' => 'published'];
        if ($propertyId === 51 && !$activeOnly) return ['id' => 51, 'public_id' => 'PR-51', 'title' => 'Draft', 'status' => 'draft'];
        return null;
    }
    public function propertyMatch(string $organizationId, int $matchId): ?array { return $matchId === 60 ? ['id' => 60, 'client_case_id' => 10, 'property_id' => 50, 'public_id' => 'PR-50', 'title' => 'Property'] : null; }
    public function inboundRequest(string $organizationId, int $requestId): ?array { return $organizationId === 'org-1' ? ($this->inbound[$requestId] ?? null) : null; }
    public function lockInboundRequest(string $organizationId, int $requestId): ?array { ensure($this->transactions->isActive(), 'Lead lock outside transaction.'); $this->lockCalls++; return $this->inboundRequest($organizationId, $requestId); }
    public array $peopleByEmail = [];
    public array $peopleByPhone = [];
    public function findPerson(string $organizationId, ?string $email, ?string $phone): ?array
    {
        if ($organizationId!=='org-1') return null;
        $id=($email!==null?$this->peopleByEmail[$email]??null:null)??($phone!==null?$this->peopleByPhone[$phone]??null:null);
        return $id===null?null:['id'=>$id];
    }
    public function createPerson(string $organizationId, array $person): int { $id = ++$this->nextPersonId; $this->writes[] = ['create_person', $organizationId, $id, $person]; return $id; }
    public function refreshPerson(string $organizationId, int $personId, array $person): bool { $this->writes[] = ['refresh_person', $organizationId, $personId, $person]; return true; }
    public function updatePerson(string $organizationId, int $personId, array $person): bool { $this->writes[] = ['update_person', $organizationId, $personId, $person]; return $personId === 20; }
    public function createCase(string $organizationId, int $personId, array $case): int { $id = ++$this->nextCaseId; $this->writes[] = ['create_case', $organizationId, $id, $personId, $case]; return $id; }
    public function updateCase(string $organizationId, int $caseId, array $case): bool { $this->writes[] = ['update_case', $organizationId, $caseId, $case]; return $caseId === 10; }
    public function quickUpdate(string $organizationId, int $caseId, array $changes): bool { $this->writes[] = ['quick', $organizationId, $caseId, $changes]; return $caseId === 10; }
    public function addActivity(string $organizationId, int $caseId, int $personId, ?int $userId, array $activity): int { $this->writes[] = ['activity', $organizationId, $caseId, $personId, $userId, $activity]; return count($this->writes) + 1000; }
    public function clearNextContact(string $organizationId, int $caseId): void { $this->writes[] = ['clear', $organizationId, $caseId]; }
    public function updateInboundRequest(string $organizationId, int $requestId, array $changes): bool { $this->writes[] = ['update_inbound', $organizationId, $requestId, $changes]; if(!isset($this->inbound[$requestId]))return false; $this->inbound[$requestId]=array_replace($this->inbound[$requestId],$changes); return true; }
    public function addLeadActivity(string $organizationId, int $requestId, ?int $userId, array $activity): int { $this->writes[] = ['lead_activity', $organizationId, $requestId, $userId, $activity]; return count($this->writes) + 2000; }
    public function syncCaseFromLead(string $organizationId, int $caseId, array $changes): bool { $this->writes[] = ['sync_case', $organizationId, $caseId, $changes]; return $caseId === 10; }
    public function attachInboundRequest(string $organizationId, int $caseId, int $personId, int $requestId, ?int $userId): bool
    { $this->writes[] = ['attach', $organizationId, $caseId, $personId, $requestId, $userId]; if (!isset($this->inbound[$requestId])) return false; $this->inbound[$requestId]['client_case_id'] = $caseId; return true; }
    public function registerInboundRequest(string $organizationId, int $caseId, int $requestId): bool { $this->writes[] = ['register', $organizationId, $caseId, $requestId]; return isset($this->inbound[$requestId]); }
    public function upsertPropertyMatch(string $organizationId, int $caseId, int $propertyId, array $match): bool { $this->writes[] = ['upsert_match', $organizationId, $caseId, $propertyId, $match]; return true; }
    public function updatePropertyMatch(string $organizationId, int $matchId, array $match): bool { $this->writes[] = ['update_match', $organizationId, $matchId, $match]; return $matchId === 60; }
};

$organizationId = 'org-1';
$user = ['id' => 5];
$inbound = new SalesInboundService($readModel, $repository, $eventBus, $transactions, $organizationId);
$created = $inbound->createCaseFromRequest(42, ['assigned_user_id' => 5], $user, 'convert');
ensure($created->ok && $created->code === 'created' && ($created->data['case_id'] ?? null) === 201, 'Lead conversion failed.');
$writes = count($repository->writes);
$eventCount = count($events);
$replay = $inbound->createCaseFromRequest(42, [], $user, 'replay');
ensure($replay->ok && $replay->code === 'already_attached' && ($replay->data['case_id'] ?? null) === 201, 'Replay must return existing case.');
ensure(count($repository->writes) === $writes && count($events) === $eventCount, 'Replay repeated business effects.');
ensure(!$inbound->attachRequest(10, 42, $user)->ok, 'Reassignment must not silently replace conversion.');
ensure($inbound->attachRequest(201, 42, $user)->code === 'already_attached', 'Same-case attach must be idempotent.');
ensure(!$inbound->createCaseFromRequest(999, [], $user)->ok, 'Missing lead was accepted.');
ensure(count($repository->writes) === $writes && count($events) === $eventCount, 'Denied/replayed operation changed state.');
$foreign = new SalesInboundService($readModel, $repository, $eventBus, $transactions, 'org-2');
ensure(!$foreign->createCaseFromRequest(42, [], $user)->ok, 'Cross-tenant lead conversion was accepted.');
ensure(count($repository->writes) === $writes && count($events) === $eventCount, 'Foreign conversion changed state.');
ensure($repository->lockCalls === 6, 'Every conversion/attachment must lock the lead first.');
foreach ($repository->writes as $write) ensure(($write[1] ?? null) === $organizationId, 'Write lost tenant scope.');
$qualification=$inbound->updateRequest(40,['expected_status'=>'new','status'=>'contacted'],$user,'qualify-1');
ensure($qualification->ok && $qualification->code==='updated','Qualification failed.');
ensure($repository->inboundRequest($organizationId,40)['next_contact_at']==='2030-01-01 10:00:00','Qualification erased omitted next contact.');
$writes=count($repository->writes);$eventCount=count($events);
ensure($inbound->updateRequest(40,['expected_status'=>'new','status'=>'contacted'],$user,'qualify-replay')->code==='already_applied','Qualification replay failed.');
ensure(count($repository->writes)===$writes && count($events)===$eventCount,'Qualification replay duplicated effects.');
ensure(!$inbound->updateRequest(40,['expected_status'=>'new','status'=>'qualified'],$user,'stale')->ok,'Stale qualification accepted.');
ensure($inbound->updateRequest(40,['expected_status'=>'contacted','status'=>'disqualified'],$user,'disqualify')->ok,'Disqualification failed.');
ensure(!$inbound->updateRequest(40,['status'=>'new'],$user)->ok,'Terminal lead reopened without a dedicated command.');
ensure(!$inbound->createCaseFromRequest(40,[],$user)->ok,'Disqualified lead was converted.');
foreach (['new'=>['contacted','qualified','disqualified','spam','closed','lost'],'qualified'=>['viewing_planned','viewing','negotiation','won','lost','closed','spam','disqualified']] as $from=>$targets) {
    foreach ($targets as $to) ensure(\Domains\Sales\Domain\Policy\LeadLifecyclePolicy::allows($from,$to),'Missing lifecycle edge.');
}
foreach (['won','lost','closed','spam','disqualified'] as $terminal) ensure(!\Domains\Sales\Domain\Policy\LeadLifecyclePolicy::allows($terminal,'new'),'Terminal reopened.');
// Matching email and phone may not silently merge two people. The owning
// person resolver has to detect the conflict before any persistent refresh.
$repository->peopleByEmail=['known@example.test'=>601];
$repository->peopleByPhone=['+380501234567'=>602];
$writes=count($repository->writes);
try {
    \Domains\Sales\Application\Support\ClientCasePeople::findOrCreate($repository,$organizationId,[
        'full_name'=>'Conflicting identifiers','email'=>'known@example.test','phone'=>'+380501234567',
        'telegram'=>null,'notes'=>null,
    ]);
    throw new RuntimeException('Mixed customer identities were accepted.');
} catch (DomainException) {}
ensure(count($repository->writes)===$writes,'Conflicting identity changed person state.');
ensure(!$inbound->updateRequest(42,['full_name'=>'Wrong customer name'],$user)->ok,'Linked lead identity rewrote the customer.');
ensure(count($repository->writes)===$writes,'Linked identity denial wrote data.');
echo "Sales lead conversion, transactional qualification, contact identity and replay PASS.\n";
