<?php
declare(strict_types=1);

namespace App\Persistence\Federation;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use Kernel\Tenant\Model\TenantContext;
use Kernel\Tenant\Model\TenantPermissions;
use LogicException;
use Platform\Orchestration\Goal\ExecutionRunPolicy;
use Platform\Orchestration\Goal\FederationCommercialGoalProfile;
use Platform\Orchestration\Goal\FederationStepCursor;
use Platform\Orchestration\Goal\GoalOutcomeEvaluator;
use Platform\Orchestration\Goal\GoalPlanValidator;
use Platform\Orchestration\Goal\GoalSpecification;

/**
 * Durable projection around existing Workflow/Action/Approval engines, NOT a dispatcher.
 * Every query and mutation uses the authenticated TenantContext as organization authority.
 */
final readonly class FederationGoalStore
{
    public function __construct(
        private Connection $db,
        private FederationCapabilityBindingResolver $bindings,
        private GoalPlanValidator $validator,
        private GoalOutcomeEvaluator $evaluator,
        private FederationTrustedOutcomeEvidenceResolver $outcomes,
        private FederationPlanApprovalEvidenceReader $approvalEvidence,
    ) {
    }

    public function createGoal(TenantContext $actor, GoalSpecification $goal): void
    {
        $this->writer($actor);
        if ($goal->organizationId !== $actor->organizationId()->value()
            || $goal->ownerId !== $actor->userId()->value()) {
            throw new LogicException('Goal specification must belong to the authenticated author and tenant.');
        }
        $this->identifier($goal->goalId);
        if ($goal->version !== 1) {
            throw new InvalidArgumentException('New goals must start at specification version 1.');
        }
        $this->db->transactional(function () use ($goal): void {
            $this->db->insert('cos_federation_goals', [
                'organization_id' => $goal->organizationId,
                'goal_id' => $goal->goalId,
                'owner_id' => $goal->ownerId,
                'current_spec_version' => $goal->version,
                'state' => 'draft',
                'revision' => 1,
                'created_at' => self::now(),
                'updated_at' => self::now(),
            ]);
            $this->db->insert('cos_federation_goal_specs', [
                'organization_id' => $goal->organizationId,
                'goal_id' => $goal->goalId,
                'spec_version' => $goal->version,
                'specification' => self::json($goal->toArray()),
                'created_at' => self::now(),
            ]);
        });
    }

    public function specification(TenantContext $viewer, string $goalId): ?GoalSpecification
    {
        $this->identifier($goalId);
        $row = $this->db->fetchAssociative(
            'SELECT s.specification FROM cos_federation_goal_specs s
             INNER JOIN cos_federation_goals g ON g.organization_id = s.organization_id AND g.goal_id = s.goal_id
             WHERE g.organization_id = :org AND g.goal_id = :goal AND s.spec_version = g.current_spec_version',
            ['org' => $viewer->organizationId()->value(), 'goal' => $goalId],
        );
        if (!$row) {
            return null;
        }
        $goal = GoalSpecification::fromArray(self::decode($row['specification']));
        if ($goal->organizationId !== $viewer->organizationId()->value()) {
            throw new LogicException('Persisted Goal crossed tenant boundary.');
        }
        return $goal;
    }

    /**
     * Safe read model for the Goals workspace. Reads only authenticated tenant rows;
     * manager policy is applied here, not inferred from ExperienceMode.
     *
     * @return list<array<string,mixed>>
     */
    public function listGoals(TenantContext $viewer, int $limit = 50, ?string $goalId = null): array
    {
        $this->writer($viewer);
        $limit = max(1, min(50, $limit));
        if ($goalId !== null) $this->identifier($goalId);
        $rows = $this->db->fetchAllAssociative(
            'SELECT g.goal_id, g.owner_id, g.state, g.current_spec_version, g.created_at, s.specification
             FROM cos_federation_goals g
             INNER JOIN cos_federation_goal_specs s
               ON s.organization_id = g.organization_id AND s.goal_id = g.goal_id
              AND s.spec_version = g.current_spec_version
             WHERE g.organization_id = :org' . ($goalId !== null ? ' AND g.goal_id=:goal' : '')
             . ' ORDER BY g.created_at DESC LIMIT ' . $limit,
            ['org' => $viewer->organizationId()->value()] + ($goalId !== null ? ['goal'=>$goalId] : []),
        );
        $goals = [];
        foreach ($rows as $row) {
            $spec = GoalSpecification::fromArray(self::decode((string) $row['specification']));
            $goals[] = [
                'id' => $row['goal_id'],
                'owner' => $row['owner_id'],
                'state' => $row['state'],
                'version' => (int) $row['current_spec_version'],
                'created_at' => $row['created_at'],
                'desired_result' => $spec->desiredResult,
                'deadline' => $spec->deadline,
                'criteria' => $spec->criteria,
                'allowed_capabilities' => $spec->allowedCapabilities,
            ];
        }
        return $goals;
    }

    /**
     * Upgrade an older, inert sales Goal only on explicit operator planning.
     * In-flight or already proposed Plans forbid changes to their signed spec.
     * Must be invoked under a tenant Goal FOR UPDATE transaction lock.
     */
    public function enableSalesTaskPlanning(TenantContext $actor, string $goalId): GoalSpecification
    {
        $this->writer($actor);
        $this->identifier($goalId);
        $org = $actor->organizationId()->value();
        $row = $this->db->fetchAssociative(
            'SELECT g.owner_id,g.current_spec_version,s.specification
             FROM cos_federation_goals g
             INNER JOIN cos_federation_goal_specs s
               ON s.organization_id=g.organization_id AND s.goal_id=g.goal_id
              AND s.spec_version=g.current_spec_version
             WHERE g.organization_id=:org AND g.goal_id=:goal FOR UPDATE',
            ['org'=>$org,'goal'=>$goalId],
        );
        if (!$row || $row['owner_id'] !== $actor->userId()->value()) {
            throw new DomainException('Only the Goal owner can configure its planning capability.');
        }
        $spec = GoalSpecification::fromArray(self::decode((string) $row['specification']));
        if (!\Platform\Orchestration\Goal\FederationSmallTaskPlanFactory::supports($spec)) {
            throw new DomainException('Small Sales tasks support Sales deal or task outcomes only.');
        }
        if (in_array('sales.create_task', $spec->allowedCapabilities, true)) return $spec;
        if ($spec->allowedCapabilities !== []) {
            throw new DomainException('Goal has a different immutable capability allowlist.');
        }
        $plans = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM cos_federation_plans
             WHERE organization_id=:org AND goal_id=:goal',
            ['org'=>$org,'goal'=>$goalId],
        );
        if ($plans > 0) {
            throw new DomainException('This Goal already has Plans; an existing specification cannot be amended.');
        }
        $updated = $spec->toArray();
        $updated['version'] = $spec->version + 1;
        $updated['allowed_capabilities'] = ['sales.create_task'];
        $next = GoalSpecification::fromArray($updated);
        $this->db->insert('cos_federation_goal_specs', [
            'organization_id'=>$org,'goal_id'=>$goalId,'spec_version'=>$next->version,
            'specification'=>self::json($next->toArray()),'created_at'=>self::now(),
        ]);
        $changed = $this->db->executeStatement(
            'UPDATE cos_federation_goals
             SET current_spec_version=:next,revision=revision+1,updated_at=:now
             WHERE organization_id=:org AND goal_id=:goal AND current_spec_version=:previous',
            ['next'=>$next->version,'previous'=>$spec->version,'now'=>self::now(),
             'org'=>$org,'goal'=>$goalId],
        );
        if ($changed !== 1) throw new LogicException('Concurrent Goal specification update rejected.');
        return $next;
    }

    /** Bounded, tenant-scoped persisted Plan state for the Goals UI. */
    public function listGoalPlans(TenantContext $actor, int $limit = 50, ?string $planId = null, ?string $goalId = null): array
    {
        $this->writer($actor);
        $limit = max(1,min(100,$limit));
        if ($planId !== null) $this->identifier($planId);
        if ($goalId !== null) $this->identifier($goalId);
        $org = $actor->organizationId()->value();
        $rows = $this->db->fetchAllAssociative(
            'SELECT p.plan_id,p.goal_id,p.state,p.plan_version,p.created_at,p.plan_json
             FROM cos_federation_plans p
             WHERE p.organization_id=:org' . ($planId !== null ? ' AND p.plan_id=:plan' : '')
             . ($goalId !== null ? ' AND p.goal_id=:goal' : '')
             . ' ORDER BY p.created_at DESC,p.plan_id DESC LIMIT '.$limit,
            ['org'=>$org] + ($planId !== null ? ['plan'=>$planId] : []) + ($goalId !== null ? ['goal'=>$goalId] : []),
        );
        $plans=[];
        foreach($rows as $p) {
            $json=self::decode((string)$p['plan_json']);
            $p['steps']=array_map(static fn(array $step):array => [
                'id'=>(string)($step['id']??''),
                'capability'=>(string)($step['capability_id']??''),
                'target'=>(string)($step['input']['target_id']??''),
                'title'=>(string)($step['input']['parameters']['title']??''),
                'due_in_minutes'=>($step['capability_id']??null)==='sales.create_task' ? (int)($step['input']['parameters']['due_in_minutes']??0) : null,
                'discovery_limit'=>($step['capability_id']??null)==='growth.market.discovery' ? (int)($step['input']['parameters']['limit']??0) : null,
                'depends_on'=>(array)($step['depends_on']??[]),
                'side_effect'=>(string)($step['side_effect_level']??'unknown'),
                'version'=>(string)($step['capability_version']??''),
            ], is_array($json['steps']??null) ? $json['steps'] : []);
            unset($p['plan_json']);
            $p['approval'] = $this->planApprovalAction($actor,(string)$p['plan_id']);
            $p['run_id'] = $this->db->fetchOne(
                'SELECT run_id FROM cos_workflow_runs
                 WHERE organization_id=:org AND source_plan_id=:plan
                   AND definition_id=:definition LIMIT 1',
                ['org'=>$org,'plan'=>$p['plan_id'],'definition'=>'federation.approved-plan'],
            ) ?: null;
            $p['legacy_run_id']=$this->db->fetchOne(
                'SELECT run_id FROM cos_federation_runs
                 WHERE organization_id=:org AND plan_id=:plan LIMIT 1',
                ['org'=>$org,'plan'=>$p['plan_id']],
            ) ?: null;
            $plans[]=$p;
        }
        return $plans;
    }

    /** Read-only hint; canonical Plan approval evidence is reverified on start. */
    public function planApprovalAction(TenantContext $actor, string $planId): ?array
    {
        $this->writer($actor);
        $this->identifier($planId);
        $row=$this->db->fetchAssociative(
            'SELECT a.id,a.status FROM cos_actions a
             INNER JOIN cos_federation_plans p
               ON p.organization_id=a.organization_id AND p.plan_id=a.target_id
             WHERE a.organization_id=:org AND a.target_type=:type
               AND a.type=:action_type AND a.target_id=:plan
             ORDER BY a.created_at DESC,a.id DESC LIMIT 1',
            ['org'=>$actor->organizationId()->value(),'type'=>'cos_federation_plan',
             'action_type'=>'cos.federation.plan.approval','plan'=>$planId],
        );
        return $row ? ['id'=>(string)$row['id'],'status'=>(string)$row['status']] : null;
    }

    /**
     * Tenant-scoped read model for a bounded operator Run list.
     * The list never reveals the canonical Action idempotency keys.
     *
     * @return list<array<string,mixed>>
     */
    public function listRuns(TenantContext $viewer, int $limit = 8, ?string $runId = null, ?string $goalId = null, ?string $planId = null): array
    {
        $this->writer($viewer);
        $limit = max(1, min(20, $limit));
        $filters=[];$params=[];
        foreach (['run_id'=>$runId,'goal_id'=>$goalId,'plan_id'=>$planId] as $column=>$value) {
            if ($value===null) continue;
            $this->identifier($value);
            $filters[]=$column.'=:selected_'.$column;
            $params['selected_'.$column]=$value;
        }
        return $this->db->fetchAllAssociative(
            'SELECT run_id,goal_id,plan_id,state,revision,created_at FROM (
                SELECT r.run_id,r.goal_id,r.plan_id,r.state,r.revision,r.created_at
                FROM cos_federation_runs r WHERE r.organization_id=:legacy_org
                  AND NOT EXISTS (
                      SELECT 1 FROM cos_federation_execution_migrations m
                      WHERE m.organization_id=r.organization_id
                        AND m.legacy_run_id=r.run_id AND m.migration_state=\'promoted\'
                  )
                UNION ALL
                SELECT w.run_id,p.goal_id,p.plan_id,w.state,w.revision,w.created_at
                FROM cos_workflow_runs w
                INNER JOIN cos_federation_plans p
                  ON p.organization_id=w.organization_id AND p.plan_id=w.source_plan_id
                WHERE w.organization_id=:canonical_org AND w.definition_id=:definition
             ) AS executions' . ($filters!==[] ? ' WHERE '.implode(' AND ',$filters) : '')
             . ' ORDER BY created_at DESC,run_id DESC LIMIT ' . $limit,
            ['legacy_org'=>$viewer->organizationId()->value(),
             'canonical_org'=>$viewer->organizationId()->value(),
             'definition'=>'federation.approved-plan'] + $params,
        );
    }

    /**
     * Stores a proposal only. It does not approve a plan or execute any step.
     * Capability availability checks do not substitute runtime permission/approval enforcement.
     *
     * @param list<array{id:string,capability_id:string,capability_version:string}> $steps
     * @return array<string,mixed>
     */
    public function proposePlan(
        TenantContext $actor,
        string $planId,
        string $goalId,
        array $steps,
        int $planVersion = 1,
        array $lineage = [],
    ): array {
        $this->writer($actor);
        $this->identifier($planId);
        $this->identifier($goalId);
        if ($planVersion < 1) {
            throw new InvalidArgumentException('Plan version must be positive.');
        }
        $goal = $this->specification($actor, $goalId);
        if ($goal === null) {
            throw new DomainException('Goal not found in tenant.');
        }
        // Declared identity is not enough: require a live canonical owning
        // Action handler, tenant-enabled module and authenticated permission.
        $available = $this->bindings->available($actor);
        $validated = $this->validator->validate($goal, $steps, $available);
        if (!$validated['valid']) {
            throw new DomainException('Goal plan is not valid: ' . implode(',', $validated['errors']));
        }

        // Auditable immutable provenance for approved, candidate-specific
        // fan-out plans. This metadata grants NO additional execution rights.
        if ($lineage !== []) {
            $expectedKeys = ['account_id', 'candidate_id', 'evidence_hash',
                'native_discovery_run', 'schema_version', 'source_federation_run',
                'source_federation_step', 'source_hash'];
            $keys = array_keys($lineage);
            sort($keys);
            if ($keys !== $expectedKeys
                || $lineage['schema_version'] !== 1
                || !is_string($lineage['evidence_hash'])
                || !preg_match('/^[a-f0-9]{64}$/', $lineage['evidence_hash'])
                || !is_string($lineage['source_hash'])
                || !preg_match('/^[a-f0-9]{64}$/', $lineage['source_hash'])
                || strlen(self::json($lineage)) > 2048) {
                throw new DomainException('Malformed Federation Plan lineage.');
            }
            foreach (['source_federation_run', 'source_federation_step',
                'native_discovery_run', 'candidate_id', 'account_id'] as $field) {
                if (!is_string($lineage[$field]) || trim($lineage[$field]) === '') {
                    throw new DomainException('Invalid Federation Plan lineage source.');
                }
            }
            $proof = $lineage;
            unset($proof['evidence_hash']);
            if (!hash_equals(hash('sha256', self::json($proof)), $lineage['evidence_hash'])) {
                throw new DomainException('Federation lineage evidence fingerprint mismatch.');
            }
            // A signed source snapshot cannot be attached to an unrelated
            // Candidate or smuggle another business Action into the same
            // child Plan. All approved inputs must reference one subject.
            $candidate = $lineage['candidate_id'];
            $expectedPlan = 'plan-' . substr(hash('sha256',
                $actor->organizationId()->value() . "\0" . $goalId . "\0" . $candidate
            ), 0, 24);
            if ($planId !== $expectedPlan || count($validated['steps']) !== 4) {
                throw new DomainException('Fan-out Plan identity/shape differs from approved Candidate.');
            }
            $requiredActions = [
                'growth.candidate.qualify',
                'growth.handoff.prepare',
                'growth.handoff.target.sales',
                'documents.proposal.prepare',
            ];
            $requiredSteps = ['qualify','prepare','handoff','proposal'];
            foreach ($validated['steps'] as $index => $step) {
                $input = $step['input'] ?? null;
                $dependsOn = $index === 0 ? [] : [$requiredSteps[$index - 1]];
                if (($step['id'] ?? null) !== $requiredSteps[$index]
                    || ($step['depends_on'] ?? null) !== $dependsOn
                    || ($step['capability_version'] ?? null) !== '1.0.0'
                    || ($step['side_effect_level'] ?? null) !== 'external'
                    || ($step['capability_id'] ?? null) !== $requiredActions[$index]
                    || !is_array($input)
                    || ($input['target_type'] ?? null) !== 'growth_candidate'
                    || ($input['target_id'] ?? null) !== $candidate) {
                    throw new DomainException('Lineage-bearing Plan has a mismatched Candidate Action.');
                }
            }
            $vars = $validated['steps'][3]['input']['parameters']['variables'] ?? null;
            if (!is_array($vars) || ($vars['candidate_id'] ?? null) !== $candidate
                || ($vars['account_id'] ?? null) !== $lineage['account_id']) {
                throw new DomainException('Proposal template identity differs from immutable source lineage.');
            }
        }

        // The Run identity must be fixed BEFORE Plan Approval for independent
        // Domain-only evidence. No random Run ID after signing the Plan.
        $runId = null;
        $normalizedSteps = $validated['steps'];
        foreach($normalizedSteps as &$step) {
            if (($step['side_effect_level'] ?? null) !== 'none') continue;
            $runId ??= 'run-' . substr(hash('sha256',
                $actor->organizationId()->value()."\0".$planId),0,24);
            $digest=hash('sha256',$actor->organizationId()->value()."\0".$runId."\0".$planId);
            $original=$step['evidence']??null;
            if (!is_array($original)
                || (isset($original['run_id']) && $original['run_id']!==$runId)
                || (isset($original['input_digest']) && $original['input_digest']!==$digest)) {
                throw new DomainException('Non-Action evidence Run/input binding does not match pinned Plan identity.');
            }
            $step['evidence']['run_id']=$runId;
            $step['evidence']['input_digest']=$digest;
        }
        unset($step);
        $validated['steps']=$normalizedSteps;
        $this->db->insert('cos_federation_plans', [
            'organization_id' => $actor->organizationId()->value(),
            'plan_id' => $planId,
            'goal_id' => $goalId,
            'spec_version' => $goal->version,
            'plan_version' => $planVersion,
            'state' => 'proposed',
            'plan_json' => self::json(['steps' => $validated['steps'], 'created_by' => $actor->userId()->value()]
                + ($runId === null ? [] : ['run_id' => $runId])
                + ($lineage === [] ? [] : ['lineage' => $lineage])),
            'created_at' => self::now(),
        ]);
        return ['plan_id' => $planId, 'status' => 'proposed', 'steps' => $validated['steps']];
    }

    /**
     * Called only after existing Policy/Approval runtime changes a plan to approved.
     * Until that integration, plans remain proposed and cannot run.
     */
    public function startApprovedRun(TenantContext $actor, string $runId, string $planId, string $approvalActionId): void
    {
        $this->writer($actor);
        $this->identifier($runId);
        $this->identifier($planId);
        $org = $actor->organizationId()->value();
        $this->db->transactional(function () use ($actor, $org, $runId, $planId, $approvalActionId): void {
        throw new DomainException('Legacy Federation technical execution retired; use Platform Workflow.');
            $plan = $this->db->fetchAssociative(
                'SELECT goal_id, spec_version, state, plan_json FROM cos_federation_plans
                 WHERE organization_id = :org AND plan_id = :plan FOR UPDATE',
                ['org' => $org, 'plan' => $planId],
            );
            if (!$plan || $plan['state'] !== 'approved') {
                throw new DomainException('Only an approved tenant-owned plan can start an execution.');
            }
            $specification = $this->specification($actor, (string) $plan['goal_id']);
            if ($specification === null || $specification->version !== (int) $plan['spec_version']) {
                throw new DomainException('Plan belongs to a stale or unavailable Goal specification.');
            }
            $this->approvalEvidence->requireApproval(
                $actor, $approvalActionId, $specification->goalId, $planId,
                $specification->version, (string) $plan['plan_json'], $specification->ownerId,
            );
            // Plan row is locked by BOTH writers. A canonical technical Run
            // must prohibit a second legacy Run and another Action key space.
            $canonicalRun = $this->db->fetchOne(
                'SELECT run_id FROM cos_workflow_runs
                 WHERE organization_id = :org AND source_plan_id = :plan',
                ['org' => $org, 'plan' => $planId],
            );
            if ($canonicalRun !== false) {
                throw new DomainException('Canonical Workflow already owns this Plan; legacy execution is forbidden.');
            }
            $existing = $this->db->fetchOne(
                'SELECT run_id FROM cos_federation_runs
                 WHERE organization_id = :org AND plan_id = :plan LIMIT 1 FOR UPDATE',
                ['org' => $org, 'plan' => $planId],
            );
            if ($existing !== false) {
                throw new DomainException('Plan already has an execution run; replay is blocked.');
            }
            $steps = self::decode($plan['plan_json'])['steps'] ?? [];
            if (!is_array($steps) || $steps === []) {
                throw new DomainException('Approved plan has no executable steps.');
            }
            $this->db->insert('cos_federation_runs', [
                'organization_id' => $org, 'run_id' => $runId,
                'goal_id' => $plan['goal_id'], 'plan_id' => $planId,
                'state' => 'pending', 'revision' => 1,
                'created_at' => self::now(), 'updated_at' => self::now(),
            ]);
            foreach ($steps as $step) {
                $this->identifier((string) $step['id']);
                $this->db->insert('cos_federation_steps', [
                    'organization_id' => $org, 'run_id' => $runId, 'step_id' => $step['id'],
                    'capability_id' => $step['capability_id'],
                    'capability_version' => $step['capability_version'],
                    'side_effect_level' => $step['side_effect_level'],
                    'state' => 'pending', 'attempts' => 0,
                    'idempotency_key' => hash('sha256', $org . "\0" . $runId . "\0" . $step['id']),
                    'updated_at' => self::now(),
                ]);
            }
        });
    }

    /**
     * Atomically records one inert DecisionStep executed by canonical WorkflowEngine.
     * Never use for Tool/Agent/System side effects. A claimed run cannot auto-replay.
     *
     * @param array<string,mixed> $projection Trusted WorkflowEngine projection
     */
    public function completeReadOnlyWorkflowRun(
        TenantContext $actor,
        string $runId,
        string $stepId,
        array $projection,
    ): void {
        throw new DomainException('Legacy Federation technical execution retired; use Platform Workflow.');
        $this->writer($actor);
        $this->identifier($runId);
        $this->identifier($stepId);
        $workflowId = $projection['workflow_id'] ?? null;
        if (!is_string($workflowId) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $workflowId)
            || ($projection['run_state'] ?? null) !== 'completed'
            || !is_array($projection['steps'] ?? null)
            || count($projection['steps']) !== 1
            || ($projection['steps'][0]['step_id'] ?? null) !== $stepId
            || ($projection['steps'][0]['state'] ?? null) !== 'completed') {
            throw new DomainException('Unverifiable read-only Workflow completion projection.');
        }
        $org = $actor->organizationId()->value();
        $this->db->transactional(function () use ($org, $runId, $stepId, $workflowId, $projection): void {
            $run = $this->db->fetchAssociative(
                'SELECT state, revision FROM cos_federation_runs
                 WHERE organization_id = :org AND run_id = :run FOR UPDATE',
                ['org' => $org, 'run' => $runId],
            );
            if (!$run || $run['state'] !== 'running' || (int) $run['revision'] !== 2) {
                throw new LogicException('Read-only Workflow run was modified or already finished.');
            }
            $step = $this->db->fetchAssociative(
                'SELECT state, side_effect_level FROM cos_federation_steps
                 WHERE organization_id = :org AND run_id = :run AND step_id = :step FOR UPDATE',
                ['org' => $org, 'run' => $runId, 'step' => $stepId],
            );
            if (!$step || $step['state'] !== 'claimed' || $step['side_effect_level'] !== 'none') {
                throw new DomainException('Completion requires an exclusively claimed inert step.');
            }
            $changed = $this->db->executeStatement(
                'UPDATE cos_federation_steps
                 SET state = :completed, result_reference = :receipt, checkpoint_json = :checkpoint, updated_at = :now
                 WHERE organization_id = :org AND run_id = :run AND step_id = :step AND state = :claimed',
                [
                    'completed' => 'completed', 'receipt' => 'workflow:' . $workflowId . ':' . $stepId,
                    'checkpoint' => self::json($projection), 'now' => self::now(),
                    'org' => $org, 'run' => $runId, 'step' => $stepId, 'claimed' => 'claimed',
                ],
            );
            $updated = $this->db->executeStatement(
                'UPDATE cos_federation_runs
                 SET state = :completed, revision = revision + 1, checkpoint_id = :workflow, updated_at = :now
                 WHERE organization_id = :org AND run_id = :run AND state = :running AND revision = 2',
                [
                    'completed' => 'completed', 'workflow' => $workflowId, 'now' => self::now(),
                    'org' => $org, 'run' => $runId, 'running' => 'running',
                ],
            );
            if ($changed !== 1 || $updated !== 1) {
                throw new LogicException('Concurrent read-only Workflow completion rejected.');
            }
        });
    }

    /** Optimistic lock: no stale worker may overwrite a concurrent run transition. */
    public function transitionRun(
        TenantContext $actor,
        string $runId,
        string $expectedState,
        string $nextState,
        int $expectedRevision,
    ): void {
        throw new DomainException('Legacy Federation technical execution retired; use Platform Workflow.');
        $this->writer($actor);
        $this->identifier($runId);
        ExecutionRunPolicy::assertTransition($expectedState, $nextState);
        $count = $this->db->executeStatement(
            'UPDATE cos_federation_runs SET state = :next, revision = revision + 1, updated_at = :now
             WHERE organization_id = :org AND run_id = :run AND state = :previous AND revision = :revision',
            ['next' => $nextState, 'now' => self::now(), 'org' => $actor->organizationId()->value(),
                'run' => $runId, 'previous' => $expectedState, 'revision' => $expectedRevision],
        );
        if ($count !== 1) {
            throw new LogicException('Run transition rejected: missing tenant record or stale revision/state.');
        }
    }

    /** Claims one pending step once. Uncertain external outcomes stay reserved for manual reconciliation. */
    public function claimStep(TenantContext $actor, string $runId, string $stepId): string
    {
        $this->writer($actor);
        $this->identifier($runId);
        $this->identifier($stepId);
        $org = $actor->organizationId()->value();
        return $this->db->transactional(function () use ($org, $runId, $stepId): string {
        throw new DomainException('Legacy Federation technical execution retired; use Platform Workflow.');
            // The owning Run row is the serialization lock for every claim,
            // even when concurrent callers selected different independent roots.
            // Resolve topology only AFTER acquiring the lock, inside this
            // transaction; read-only preflight is not authority to claim.
            $run = $this->db->fetchAssociative(
                'SELECT r.state AS run_state, p.state AS plan_state, p.plan_json
                 FROM cos_federation_runs r
                 INNER JOIN cos_federation_plans p
                   ON p.organization_id = r.organization_id AND p.plan_id = r.plan_id
                 WHERE r.organization_id = :org AND r.run_id = :run
                   AND NOT EXISTS (
                     SELECT 1 FROM cos_federation_execution_migrations m
                     WHERE m.organization_id=r.organization_id AND m.legacy_run_id=r.run_id
                       AND m.migration_state=\'promoted\'
                   ) FOR UPDATE',
                ['org' => $org, 'run' => $runId],
            );
            if (!$run || $run['run_state'] !== 'running' || $run['plan_state'] !== 'approved') {
                throw new DomainException('Step can only be claimed in an approved, running execution.');
            }
            $approved = self::decode((string) $run['plan_json']);
            if (!is_array($approved['steps'] ?? null)) {
                throw new DomainException('Approved Federation Plan has invalid steps.');
            }
            $stored = $this->db->fetchAllAssociative(
                'SELECT step_id, state, idempotency_key, capability_id, capability_version,
                        side_effect_level
                 FROM cos_federation_steps
                 WHERE organization_id = :org AND run_id = :run
                 ORDER BY step_id FOR UPDATE',
                ['org' => $org, 'run' => $runId],
            );
            $selection = (new FederationStepCursor())->select($approved['steps'], $stored, true);
            if ($selection['state'] !== 'pending' || $selection['step_id'] !== $stepId) {
                throw new DomainException('Step claim denied: another Action is active or DAG prerequisites are incomplete.');
            }
            $key = null;
            foreach ($stored as $row) {
                if ($row['step_id'] === $stepId) {
                    $key = (string) $row['idempotency_key'];
                    break;
                }
            }
            if ($key === null || !preg_match('/^[a-f0-9]{64}$/', $key)) {
                throw new DomainException('Federation Step has no canonical idempotency key.');
            }
            $changed = $this->db->executeStatement(
                'UPDATE cos_federation_steps SET state = :claimed, attempts = attempts + 1, updated_at = :now
                 WHERE organization_id = :org AND run_id = :run AND step_id = :step AND state = :pending',
                ['claimed' => 'claimed', 'now' => self::now(), 'org' => $org, 'run' => $runId,
                    'step' => $stepId, 'pending' => 'pending'],
            );
            if ($changed !== 1) {
                throw new LogicException('Concurrent Federation Step claim was rejected.');
            }
            return $key;
        });
    }

    /**
     * Record receipts only; use canonical Domain Action/Tool runtime for the actual work.
     * 'ambiguous' is deliberately terminal for automatic replay.
     */
    public function finishStep(
        TenantContext $actor,
        string $runId,
        string $stepId,
        string $outcome,
        ?string $receiptReference,
    ): void {
        $this->writer($actor);
        $this->identifier($runId);
        $this->identifier($stepId);
        if (!in_array($outcome, ['completed', 'failed', 'ambiguous'], true)) {
            throw new InvalidArgumentException('Invalid step outcome.');
        }
        if ($outcome === 'completed' && ($receiptReference === null || trim($receiptReference) === '')) {
            throw new InvalidArgumentException('Completed step requires a durable result receipt.');
        }
        $org = $actor->organizationId()->value();
        $this->db->transactional(function () use ($org, $runId, $stepId, $outcome, $receiptReference): void {
            // Serialize against terminal transitions and reject delayed workers.
            $runState = $this->db->fetchOne(
                'SELECT state FROM cos_federation_runs
                 WHERE organization_id = :org AND run_id = :run FOR UPDATE',
                ['org' => $org, 'run' => $runId],
            );
            if ($runState !== 'running') {
                throw new DomainException('Cannot finish a Federation Step outside a running Run.');
            }
            // A promoted legacy Run is immutable shadow evidence. Its Action
            // receipts can only be inspected, never written by old recovery.
            $migration = $this->db->fetchOne(
                'SELECT migration_state FROM cos_federation_execution_migrations
                 WHERE organization_id=:org AND legacy_run_id=:run',
                ['org'=>$org,'run'=>$runId],
            );
            if ($migration !== false) {
                throw new DomainException('Migrated Federation Run is immutable; use canonical Workflow reconciliation.');
            }
            $step = $this->db->fetchAssociative(
                'SELECT state, side_effect_level FROM cos_federation_steps
                 WHERE organization_id = :org AND run_id = :run AND step_id = :step FOR UPDATE',
                ['org' => $org, 'run' => $runId, 'step' => $stepId],
            );
            if (!$step) {
                throw new DomainException('Step does not exist in tenant.');
            }
            ExecutionRunPolicy::assertTransition((string) $step['state'], $outcome, true);
            if ($outcome === 'failed' && $step['side_effect_level'] !== 'none') {
                throw new DomainException('Side effect might have executed: mark ambiguous and reconcile.');
            }
            $this->db->executeStatement(
                'UPDATE cos_federation_steps SET state = :state, result_reference = :receipt, updated_at = :now
                 WHERE organization_id = :org AND run_id = :run AND step_id = :step AND state = :claimed',
                ['state' => $outcome, 'receipt' => $receiptReference, 'now' => self::now(),
                    'org' => $org, 'run' => $runId, 'step' => $stepId, 'claimed' => 'claimed'],
            );
        });
    }

    /**
     * A persisted outcome can ONLY be derived from an already finalized Run
     * and independently read Domain-owned data. No caller-provided observation,
     * numeric value or evidence reference crosses this trust boundary.
     *
     * @return array<string,mixed>
     */
    public function recordEvaluation(
        TenantContext $actor,
        string $evaluationId,
        string $runId,
    ): array {
        $this->writer($actor);
        $this->identifier($evaluationId);
        $this->identifier($runId);
        $org = $actor->organizationId()->value();
        return $this->db->transactional(function () use ($actor, $org, $evaluationId, $runId): array {
            $row = $this->db->fetchAssociative(
                'SELECT r.goal_id, r.created_at, r.state AS run_state,
                        p.spec_version, p.state AS plan_state
                 FROM cos_federation_runs r
                 INNER JOIN cos_federation_plans p
                   ON p.organization_id = r.organization_id AND p.plan_id = r.plan_id
                 WHERE r.organization_id = :org AND r.run_id = :run FOR UPDATE',
                ['org' => $org, 'run' => $runId],
            );
            if (!$row) {
                // Canonical technical Run is the sole authority for new Plans.
                // No fallback to legacy flags when a canonical Run exists.
                $row = $this->db->fetchAssociative(
                    'SELECT p.goal_id, w.created_at, w.state AS run_state,
                            p.spec_version, p.state AS plan_state
                     FROM cos_workflow_runs w
                     INNER JOIN cos_federation_plans p
                       ON p.organization_id=w.organization_id AND p.plan_id=w.source_plan_id
                     WHERE w.organization_id=:org AND w.run_id=:run
                       AND w.definition_id=:definition FOR UPDATE',
                    ['org'=>$org,'run'=>$runId,'definition'=>'federation.approved-plan'],
                );
            }
            if (!$row || $row['run_state'] !== 'completed' || $row['plan_state'] !== 'approved') {
                throw new DomainException('Goal outcomes require a finalized, approved tenant Run.');
            }
            $spec = $this->specification($actor, (string) $row['goal_id']);
            if ($spec === null || $spec->version !== (int) $row['spec_version']) {
                throw new DomainException('Goal specification has changed since approved execution.');
            }
            $from = new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC'));
            $to = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            // A commercial period KPI explicitly measures the Goal window,
            // not just the duration of the last technical Run.
            if (FederationCommercialGoalProfile::supports($spec)) {
                $created = $this->db->fetchOne(
                    'SELECT created_at FROM cos_federation_goals WHERE organization_id=:org AND goal_id=:goal',
                    ['org'=>$org,'goal'=>$spec->goalId],
                );
                if (!is_string($created)) throw new DomainException('Commercial Goal creation time unavailable.');
                [$from,$to] = FederationCommercialGoalProfile::window(
                    new DateTimeImmutable($created, new DateTimeZone('UTC')), $spec->deadline, $to,
                );
            }
            $observations = $this->outcomes->collect($spec, $from, $to, $actor, $runId);
            $evaluation = $this->evaluator->evaluate($spec, $observations);
            $evaluation['run_id'] = $runId;
            $evaluation['evidence_policy'] = 'domain_read_model_v1';
            $evaluation['evidence_window'] = [
                'from' => $from->format('Y-m-d\TH:i:s.uP'),
                'to' => $to->format('Y-m-d\TH:i:s.uP'),
            ];
            $this->db->insert('cos_federation_evaluations', [
                'organization_id' => $org,
                'evaluation_id' => $evaluationId, 'goal_id' => $spec->goalId,
                'spec_version' => $spec->version, 'result' => $evaluation['result'],
                'evaluation_json' => self::json($evaluation), 'evaluated_at' => self::now(),
            ]);
            return $evaluation;
        });
    }

    /**
     * Read-only, tenant-owned latest trusted result. Old ad-hoc evaluations
     * created before the Domain evidence policy are intentionally excluded.
     * This query never runs a Domain handler or recalculates business facts.
     *
     * @return array<string,mixed>|null
     */
    public function latestTrustedEvaluation(TenantContext $viewer, string $runId): ?array
    {
        $this->writer($viewer);
        $this->identifier($runId);
        $row = $this->db->fetchAssociative(
            "SELECT e.evaluation_id, e.evaluated_at, e.evaluation_json
             FROM cos_federation_evaluations e
             INNER JOIN cos_federation_runs r
               ON r.organization_id = e.organization_id AND r.goal_id = e.goal_id
             INNER JOIN cos_federation_plans p
               ON p.organization_id = r.organization_id AND p.plan_id = r.plan_id
              AND p.spec_version = e.spec_version
             WHERE r.organization_id = :org AND r.run_id = :run
               AND r.state = 'completed' AND p.state = 'approved'
               AND NOT EXISTS (
                 SELECT 1 FROM cos_federation_execution_migrations m
                 WHERE m.organization_id=r.organization_id AND m.legacy_run_id=r.run_id
                   AND m.migration_state='promoted'
               )
               AND JSON_UNQUOTE(JSON_EXTRACT(e.evaluation_json, '$.run_id')) = :evaluation_run
               AND JSON_UNQUOTE(JSON_EXTRACT(e.evaluation_json, '$.evidence_policy')) = 'domain_read_model_v1'
             ORDER BY e.evaluated_at DESC, e.evaluation_id DESC LIMIT 1",
            ['org' => $viewer->organizationId()->value(), 'run' => $runId, 'evaluation_run' => $runId],
        );
        if (!$row) {
            $row = $this->db->fetchAssociative(
                "SELECT e.evaluation_id,e.evaluated_at,e.evaluation_json
                 FROM cos_federation_evaluations e
                 INNER JOIN cos_workflow_runs w
                   ON w.organization_id=e.organization_id
                 INNER JOIN cos_federation_plans p
                   ON p.organization_id=w.organization_id AND p.plan_id=w.source_plan_id
                  AND p.goal_id=e.goal_id AND p.spec_version=e.spec_version
                 WHERE w.organization_id=:org AND w.run_id=:run
                   AND w.definition_id=:definition AND w.state='completed'
                   AND p.state='approved'
                   AND JSON_UNQUOTE(JSON_EXTRACT(e.evaluation_json, '$.run_id'))=:evaluation_run
                   AND JSON_UNQUOTE(JSON_EXTRACT(e.evaluation_json, '$.evidence_policy'))='domain_read_model_v1'
                 ORDER BY e.evaluated_at DESC,e.evaluation_id DESC LIMIT 1",
                ['org'=>$viewer->organizationId()->value(),'run'=>$runId,
                 'definition'=>'federation.approved-plan','evaluation_run'=>$runId],
            );
        }
        if (!$row) return null;
        $result = self::decode((string) $row['evaluation_json']);
        if (($result['run_id'] ?? null) !== $runId
            || ($result['evidence_policy'] ?? null) !== 'domain_read_model_v1'
            || !in_array(($result['result'] ?? null),
                ['satisfied', 'partial', 'unsatisfied', 'unverifiable'], true)
            || !is_array($result['criteria'] ?? null)) {
            throw new DomainException('Stored Goal evaluation has invalid trusted evidence structure.');
        }
        $result['evaluation_id'] = (string) $row['evaluation_id'];
        $result['recorded_at'] = (string) $row['evaluated_at'];
        return $result;
    }

    /** @return array<string,mixed>|null */
    public function run(TenantContext $viewer, string $runId): ?array
    {
        $this->identifier($runId);
        $org = $viewer->organizationId()->value();
        $run = $this->db->fetchAssociative(
            'SELECT * FROM cos_federation_runs WHERE organization_id = :org AND run_id = :run',
            ['org' => $org, 'run' => $runId],
        );
        if (!$run) return null;
        $run['steps'] = $this->db->fetchAllAssociative(
            'SELECT step_id, capability_id, capability_version, side_effect_level, state, attempts, idempotency_key, result_reference
             FROM cos_federation_steps WHERE organization_id = :org AND run_id = :run ORDER BY step_id',
            ['org' => $org, 'run' => $runId],
        );
        return $run;
    }

    private function writer(TenantContext $actor): void
    {
        if (!$actor->isManager() || !$actor->allows(TenantPermissions::MANAGE)) {
            throw new DomainException('Federation write requires authenticated manager permission.');
        }
    }

    private function identifier(string $value): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_:-]{0,63}$/', $value)) {
            throw new InvalidArgumentException('Invalid federation resource id.');
        }
    }

    /** @param array<string,mixed> $payload */
    private static function json(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string,mixed> */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data)) {
            throw new LogicException('Invalid stored federation JSON object.');
        }
        return $data;
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
