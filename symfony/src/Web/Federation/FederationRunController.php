<?php
declare(strict_types=1);

namespace App\Web\Federation;

use App\Persistence\Federation\FederationGoalStore;
use App\Security\SessionCsrfValidator;
use DomainException;
use LogicException;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Kernel\Tenant\Model\TenantContext;
use Kernel\Tenant\Model\TenantPermissions;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Authenticated, CSRF-guarded, explicitly triggered Federation Run operations.
 * Does not allow free-form step arguments, silent approvals or automatic replay.
 */
final readonly class FederationRunController
{
    public function __construct(
        private TenantContextProviderInterface $tenants,
        private SessionCsrfValidator $csrf,
        private FederationGoalStore $goals,
        private \App\Persistence\Federation\FederationCanonicalWorkflowBridge $canonical,
        private \App\Persistence\Federation\FederationRunRecoveryService $recovery,
        private \App\Persistence\Federation\FederationCanonicalReceiptInspector $receiptInspector,
    ) {}

    public function status(string $runId): JsonResponse
    {
        $actor = $this->manager();
        if ($actor === null) return self::reply(['error' => 'forbidden'], 403);
        try {
            if ($this->canonical->owns($actor, $runId)) {
                return self::reply($this->canonical->status($actor, $runId));
            }
            $run = $this->goals->run($actor, $runId);
            if ($run === null) return self::reply(['error' => 'not_found'], 404);
            return self::reply([
                'run_id' => $runId, 'goal_id' => $run['goal_id'],
                'plan_id' => $run['plan_id'], 'state' => $run['state'],
                'revision' => (int) $run['revision'],
                'steps' => array_map(static fn (array $step): array => [
                    'step_id' => $step['step_id'],
                    'capability_id' => $step['capability_id'],
                    'state' => $step['state'], 'attempts' => (int) $step['attempts'],
                    'receipt' => $step['result_reference'],
                ], $run['steps']),
            ]);
        } catch (\InvalidArgumentException) {
            return self::reply(['error' => 'invalid_run'], 422);
        }
    }

    public function start(Request $request): JsonResponse
    {
        $actor = $this->manager();
        if ($actor === null) return self::reply(['error' => 'forbidden'], 403);
        if (!$this->csrf->isValid($request)) return self::reply(['error' => 'csrf'], 400);
        try {
            $planId = (string) $request->request->get('plan_id', '');
            $runId = $this->canonical->newRunsEnabled($actor)
                ? ($this->canonical->plannedRunId($actor,$planId) ?? 'run-' . bin2hex(random_bytes(12)))
                : 'run-' . bin2hex(random_bytes(12));
            $approvalId = (string) $request->request->get('approval_action_id', '');
            // NO legacy fallback. Disabled rollout denies new work rather than
            // creating a second technical authority.
            return self::reply($this->canonical->start($actor,$runId,$planId,$approvalId),201);
        } catch (DomainException|\InvalidArgumentException) {
            return self::reply(['error' => 'plan_not_executable'], 422);
        } catch (Throwable) {
            return self::reply(['error' => 'unable_to_start_run'], 500);
        }
    }

    public function advance(Request $request, string $runId): JsonResponse
    {
        $actor = $this->manager();
        if ($actor === null) return self::reply(['error' => 'forbidden'], 403);
        if (!$this->csrf->isValid($request)) return self::reply(['error' => 'csrf'], 400);
        try {
            $approvalId = (string) $request->request->get('approval_action_id', '');
            if (!$this->canonical->owns($actor,$runId)) {
                // Historical Runs remain readable and explicitly reconcilable,
                // but the old executor can no longer submit another Action.
                return self::reply(['error'=>'legacy_run_execution_retired',
                    'migration'=>'cos:federation:history:cutover'],409);
            }
            return self::reply($this->canonical->advance($actor,$runId,$approvalId));
        } catch (DomainException|\InvalidArgumentException|\LogicException) {
            return self::reply(['error' => 'run_not_executable_or_stale'], 422);
        } catch (Throwable) {
            return self::reply(['error' => 'unable_to_advance_run'], 500);
        }
    }

    /**
     * An operator can request a fresh Domain-derived outcome after Run
     * finalization. The request accepts no outcome value or evidence reference.
     */
    public function evaluate(Request $request, string $runId): JsonResponse
    {
        $actor = $this->manager();
        if ($actor === null) return self::reply(['error' => 'forbidden'], 403);
        if (!$this->csrf->isValid($request)) return self::reply(['error' => 'csrf'], 400);
        try {
            if ($this->canonical->owns($actor,$runId)
                && $this->receiptInspector->inspect($actor->organizationId()->value(),$runId)['status']!=='verified') {
                throw new DomainException('Canonical Run receipts are not verified.');
            }
            return self::reply($this->goals->recordEvaluation(
                $actor, 'eval-' . bin2hex(random_bytes(12)), $runId,
            ), 201);
        } catch (DomainException|\InvalidArgumentException|LogicException) {
            return self::reply(['error' => 'outcome_not_evaluable'], 422);
        } catch (Throwable) {
            return self::reply(['error' => 'unable_to_evaluate_outcome'], 500);
        }
    }

    /** Safe read-only operator diagnostics; never queues or retries an Action. */
    public function recovery(string $runId): JsonResponse
    {
        $actor = $this->manager();
        if ($actor === null) return self::reply(['error' => 'forbidden'], 403);
        try {
            if ($this->canonical->owns($actor, $runId)) {
                return self::reply(['error'=>'canonical_run_requires_workflow_recovery'], 422);
            }
            return self::reply($this->recovery->inspect($actor, $runId));
        } catch (DomainException|LogicException) {
            return self::reply(['error' => 'recovery_unavailable'], 422);
        } catch (Throwable) {
            return self::reply(['error' => 'unable_to_inspect_run'], 500);
        }
    }

    /** Reconciles completed receipts only; no submission, worker or retry. */
    public function reconcileRecovery(Request $request, string $runId): JsonResponse
    {
        $actor = $this->manager();
        if ($actor === null) return self::reply(['error' => 'forbidden'], 403);
        if (!$this->csrf->isValid($request)) return self::reply(['error' => 'csrf'], 400);
        try {
            if ($this->canonical->owns($actor, $runId)) {
                return self::reply(['error'=>'canonical_run_requires_workflow_recovery'], 422);
            }
            return self::reply($this->recovery->reconcileVerified($actor, $runId));
        } catch (DomainException|LogicException) {
            return self::reply(['error' => 'reconciliation_unavailable'], 422);
        } catch (Throwable) {
            return self::reply(['error' => 'unable_to_reconcile_run'], 500);
        }
    }

    private function manager(): ?TenantContext
    {
        $tenant = $this->tenants->current();
        return $tenant !== null && $tenant->isManager() && $tenant->allows(TenantPermissions::MANAGE)
            ? $tenant : null;
    }

    /** @param array<string,mixed> $payload */
    private static function reply(array $payload, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        return $response;
    }
}
