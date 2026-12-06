<?php
declare(strict_types=1);

namespace App\Web\Federation;

use App\Persistence\Federation\FederationExperiencePreferenceStore;
use App\Persistence\Federation\FederationGoalStore;
use App\Persistence\Federation\FederationCanonicalReceiptInspector;
use App\Persistence\Federation\FederationSmallGoalPlanProposalService;
use App\Persistence\Federation\FederationDiscoveryPlanProposalService;
use App\Persistence\Federation\FederationPlanApprovalCoordinator;
use App\Persistence\Federation\FederationCanonicalWorkflowBridge;
use Platform\Orchestration\Goal\FederationSmallTaskPlanFactory;
use App\Security\SessionCsrfValidator;
use App\Web\Experience\Adaptive\ExperienceMode;
use App\Web\Experience\Extension\Model\WebExtensionContext;
use App\Web\Experience\Shell\ShellBreadcrumb;
use App\Web\Experience\Shell\ShellConnectionState;
use App\Web\Experience\Shell\WorkspaceShellFactory;
use App\Persistence\Federation\FederationTrustedOutcomeEvidenceResolver;
use App\Persistence\Federation\FederationCapabilityBindingResolver;
use App\Application\Sales\Query\GetSalesDealsCollectionQuery;
use Kernel\Application\Bus\QueryBusInterface;
use Domains\Growth\Application\Contract\GrowthMarketDiscoveryBoundary;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Kernel\Tenant\Model\TenantContext;
use Kernel\Tenant\Model\TenantPermissions;
use Platform\Orchestration\Goal\GoalSpecification;
use Platform\Orchestration\Goal\FederationGolden50GoalProfile;
use Platform\Orchestration\Goal\FederationCommercialGoalProfile;
use App\Persistence\Federation\FederationCommercialPlanProposalService;
use App\Persistence\Capability\CanonicalAutomationIntentStore;
use Platform\Orchestration\Goal\FederationCommercialPlanIntent;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Twig\Environment;

/**
 * Tenant-scoped Goals workspace. All execution delegates to canonical Platform Workflow.
 */
final readonly class GoalsWorkspaceController
{
    public function __construct(
        private Environment $twig,
        private TenantContextProviderInterface $tenants,
        private FederationGoalStore $goals,
        private FederationExperiencePreferenceStore $experience,
        private SessionCsrfValidator $csrf,
        private \App\Persistence\Federation\FederationRunRecoveryService $recovery,
        private FederationSmallGoalPlanProposalService $smallPlans,
        private FederationDiscoveryPlanProposalService $discoveryPlans,
        private FederationPlanApprovalCoordinator $planApprovals,
        private FederationCanonicalWorkflowBridge $canonical,
        private WorkspaceShellFactory $shells,
        private FederationTrustedOutcomeEvidenceResolver $outcomes,
        private FederationCapabilityBindingResolver $bindings,
        private QueryBusInterface $queries,
        private GrowthMarketDiscoveryBoundary $growth,
        private FederationCanonicalReceiptInspector $receiptInspector,
        private FederationCommercialPlanProposalService $commercialPlans,
        private CanonicalAutomationIntentStore $automationIntents,
    ) {
    }

    public function index(Request $request): Response
    {
        $tenant = $this->manager();
        if ($tenant === null) return self::denied();

        try { $state = $this->experience->workspace($tenant, 'cos.goals'); }
        catch (Throwable) { $state = ['mode' => ExperienceMode::Result, 'expanded_sections' => []]; }
        $focusedRun = (string)$request->query->get('run', '');
        $focusedGoal = (string)$request->query->get('goal','');
        $focusedPlan = (string)$request->query->get('plan','');
        if (($focusedGoal!==''&&!self::validRunReference($focusedGoal))||
            ($focusedPlan!==''&&($focusedGoal===''||!self::validRunReference($focusedPlan)))) return new Response('Goal/Plan not found.',404);
        if ($focusedRun !== '' && !self::validRunReference($focusedRun)) return new Response('Run not found.', 404);
        $runs = $this->goals->listRuns($tenant,20,$focusedRun!==''?$focusedRun:null,
            $focusedRun===''&&$focusedGoal!==''?$focusedGoal:null,
            $focusedRun===''&&$focusedPlan!==''?$focusedPlan:null);
        if ($focusedRun !== '' && count($runs) !== 1) return new Response('Run not found.', 404);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $metrics = GoalMetricPresentation::catalog($tenant, $this->outcomes, $this->bindings, $now);
        $goalFilter=$focusedRun!==''?(string)$runs[0]['goal_id']:($focusedGoal!==''?$focusedGoal:null);
        $goals = $this->goals->listGoals($tenant, 50, $goalFilter);
        if ($goalFilter!==null && count($goals)!==1) return new Response('Goal not found.',404);
        // Historical KPI preview is bounded to a focused Goal; do not issue a
        // full cross-Domain aggregate for every row in the list.
        if ($goalFilter!==null) {
            $goals[0]['commercial_progress']=GoalMetricPresentation::commercialProgress($tenant,$this->outcomes,$goals[0],$now);
        }
        $goalTitles = array_column($goals, 'desired_result', 'id');
        $goalOwners = array_column($goals, 'owner', 'id');
        $context = new WebExtensionContext(
            organizationId: $tenant->organizationId()->value(),
            role: $tenant->role()->value(),
            surface: 'workspace', activeSection: 'goals', activeItem: 'goals',
        );
        $shell = $this->shells->create($tenant, $context, 'Бізнес-цілі',
            [new ShellBreadcrumb('Робочі простори', '/workspace/unified'), new ShellBreadcrumb('Цілі')],
            aiAvailable: false, connectionState: ShellConnectionState::Stale,
        );
        $targets = $this->planningTargets($tenant, $metrics);
        if ($goalFilter!==null && ($goals[0]['criteria'][0]['id']??null)===FederationCommercialGoalProfile::METRIC
            && $goals[0]['owner']===$tenant->userId()->value()) {
            // Do not advertise operations outside the immutable Goal allowlist.
            if (!in_array(FederationCommercialGoalProfile::DISCOVERY,$goals[0]['allowed_capabilities'],true)) $targets['universes']=[];
            if (!in_array(FederationCommercialGoalProfile::SALES_TASK,$goals[0]['allowed_capabilities'],true)) $targets['deals']=[];
            $goals[0]['ai_intake_enabled']=$this->automationIntents->commercialIntakeEnabled($tenant);
            $goals[0]['ai_proposals']=[];
            try { $goals[0]['ai_proposals']=$this->automationIntents->pendingCommercial($tenant,$goals[0]['id']); }
            catch (Throwable) { $goals[0]['ai_proposals_unavailable']=true; }
            // The user may share this explicitly with the configured agent.
            // No customer names, contact information, secrets or automatic transmission.
            $goals[0]['ai_context']=[
                'kind'=>FederationCommercialPlanIntent::KIND,'goal_id'=>$goals[0]['id'],'goal_version'=>$goals[0]['version'],
                'criterion'=>$goals[0]['criteria'][0],'deadline'=>$goals[0]['deadline'],
                'available_operations'=>array_values(array_filter([
                    $targets['universes']!==[]?FederationCommercialGoalProfile::DISCOVERY:null,
                    $targets['deals']!==[]?FederationCommercialGoalProfile::SALES_TASK:null,
                ])),
                'universe_ids'=>array_slice(array_keys($targets['universes']),0,20),
                'deal_ids'=>array_map('strval',array_slice(array_keys($targets['deals']),0,20)),
                'limits'=>['discovery_limit'=>200,'due_in_minutes'=>43200,'max_operations'=>2],
                'execution_authority'=>'none',
            ];
        }
        $capabilityLabels = [];
        $plansByGoal = [];
        $planVersions = [];
        $planFilter=$focusedRun!==''?(string)$runs[0]['plan_id']:($focusedPlan!==''?$focusedPlan:null);
        $visiblePlans=$this->goals->listGoalPlans($tenant,50,$planFilter,$goalFilter);
        if ($planFilter!==null&&(count($visiblePlans)!==1||$visiblePlans[0]['goal_id']!==$goalFilter)) return new Response('Plan not found.',404);
        foreach ($visiblePlans as $plan) {
            $planVersions[(string)$plan['plan_id']] = $plan['plan_version'];
            foreach ($plan['steps'] as $step) {
                $capabilityLabels[$step['capability']] = GoalMetricPresentation::capabilityLabel($step['capability']);
            }
            $plansByGoal[(string)$plan['goal_id']][] = $plan;
        }
        $runsByGoal = [];
        foreach ($runs as &$run) {
            // Storage timestamps are UTC. Convert only presentation values:
            // the database and Domain metrics remain timezone-independent.
            $run['created_at_kyiv'] = FederationKyivTime::displayUtc((string) $run['created_at']);
            $run['canonical'] = false;
            $run['steps'] = [];
            $run['progress_error'] = false;
            $run['receipt_state'] = 'unknown';
            $run['plan_version'] = $planVersions[(string)$run['plan_id']] ?? null;
            $run['owner_can_advance'] = ($goalOwners[(string)$run['goal_id']] ?? null) === $tenant->userId()->value();
            try {
                if ($this->canonical->owns($tenant, (string)$run['run_id'])) {
                    $run['canonical'] = true;
                    $status = $this->canonical->status($tenant, (string)$run['run_id']);
                    $run['steps'] = $status['steps'];
                    $run['state'] = $status['state'];
                    $run['revision'] = $status['revision'];
                    if ($run['state'] === 'completed') {
                        try {
                            $run['receipt_state'] = $this->receiptInspector->inspect($tenant->organizationId()->value(), (string)$run['run_id'])['status'];
                        } catch (Throwable) { $run['receipt_state'] = 'unavailable'; }
                    }
                    $run['recovery'] = null; // legacy recovery may never touch canonical Steps
                } else {
                    $legacy = $this->goals->run($tenant, (string)$run['run_id']);
                    $run['steps'] = array_map(static fn(array $step):array => [
                        'step_id'=>$step['step_id'], 'capability_id'=>$step['capability_id'],
                        'state'=>$step['state'],'receipt'=>$step['result_reference'],
                    ], $legacy['steps'] ?? []);
                    $run['recovery'] = $this->recovery->inspect($tenant, (string)$run['run_id']);
                }
            } catch (Throwable) {
                $run['recovery'] = null;
                $run['progress_error'] = true;
            }
            foreach ($run['steps'] as $step) {
                $capabilityLabels[$step['capability_id']] = GoalMetricPresentation::capabilityLabel($step['capability_id']);
            }
            $run['total_steps'] = $run['progress_error'] ? null : count($run['steps']);
            $run['completed_steps'] = count(array_filter($run['steps'],
                static fn(array $step):bool => ($step['state']??null)==='completed'));
            $run['approval'] = $this->goals->planApprovalAction($tenant, (string)$run['plan_id']);
            try {
                $run['outcome'] = $this->goals->latestTrustedEvaluation($tenant, (string) $run['run_id']);
                if ($run['outcome'] !== null) {
                    $run['outcome']['recorded_at_kyiv'] = FederationKyivTime::displayUtc(
                        (string) $run['outcome']['recorded_at'],
                    );
                    foreach ($run['outcome']['criteria'] as &$criterion) {
                        foreach (['window_start', 'window_end'] as $field) {
                            if (is_string($criterion[$field] ?? null) && $criterion[$field] !== '') {
                                $criterion[$field . '_kyiv'] = FederationKyivTime::displayUtc($criterion[$field]);
                            }
                        }
                    }
                    unset($criterion);
                }
            } catch (Throwable) {
                // A broken evaluation is never silently treated as success.
                $run['outcome'] = null;
                $run['outcome_unavailable'] = true;
            }
            $runsByGoal[(string)$run['goal_id']][] = $run;
        }
        unset($run);
        return new Response(
            $this->twig->render('experience/federation/goals.html.twig', [
                'shell' => $shell,
                'goals' => $goals,
                'focusedRun' => $focusedRun,
                'focusedGoal' => $focusedGoal,
                'focusedPlan' => $focusedPlan,
                'metrics' => $metrics,
                'goalTitles' => $goalTitles,
                'capabilityLabels' => $capabilityLabels,
                'actorId' => $tenant->userId()->value(),
                'draftKey' => bin2hex(random_bytes(16)),
                'today' => $now->setTimezone(new DateTimeZone('Europe/Kyiv'))->format('Y-m-d'),
                'planningTargets' => $targets,
                'runs' => $runs,
                'plansByGoal' => $plansByGoal,
                'runsByGoal' => $runsByGoal,
                'canonicalRolloutEnabled' => $this->canonical->newRunsEnabled($tenant),
                'notice' => (string)$request->query->get('notice', ''),
                'blocker' => (string)$request->query->get('blocker', ''),
                'reconciled' => $request->query->getBoolean('reconciled'),
                'evaluated' => $request->query->getBoolean('evaluated'),
                'outcomeError' => $request->query->get('outcome_error') === 'unavailable',
                'mode' => $state['mode']->value,
                'csrfToken' => $this->csrf->token($request),
                'created' => $request->query->getBoolean('created'),
                'error' => $request->query->get('error', '') === 'invalid_input',
            ]),
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
                'X-Robots-Tag' => 'noindex, nofollow',
            ],
        );
    }

    /**
     * Operator-triggered receipt-only recovery from the Goals workspace.
     * The POST never submits an Action or advances an unapproved Step.
     */
    public function reconcileRun(Request $request, string $runId): Response
    {
        $actor = $this->manager();
        if ($actor === null) return self::denied();
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.', 400);

        try {
            $this->recovery->reconcileVerified($actor, $runId);
            return new RedirectResponse('/workspace/goals?reconciled=1', 303);
        } catch (DomainException|\LogicException) {
            return new Response('Federation Run recovery unavailable.', 422);
        } catch (Throwable) {
            return new Response('Federation Run recovery failed.', 500);
        }
    }

    /**
     * Explicit manager operation only. Calls the trusted Domain read model,
     * does not submit/replay an Action and never accepts supplied metrics.
     */
    public function evaluateRun(Request $request, string $runId): Response
    {
        $actor = $this->manager();
        if ($actor === null) return self::denied();
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.', 400);

        $focus=[];
        try {
            if (count($this->goals->listRuns($actor,1,$runId))!==1) {
                return self::back('blocker','not_found');
            }
            $focus=['run'=>$runId];
            if ($this->canonical->owns($actor,$runId)
                && $this->receiptInspector->inspect($actor->organizationId()->value(),$runId)['status']!=='verified') {
                return self::back('outcome_error','unavailable',$focus);
            }
            $this->goals->recordEvaluation($actor, 'eval-' . bin2hex(random_bytes(12)), $runId);
            return self::back('evaluated','1',$focus);
        } catch (DomainException|\LogicException|\InvalidArgumentException) {
            return self::back('outcome_error','unavailable',$focus);
        } catch (Throwable) {
            return new Response('Trusted Goal evaluation unavailable.', 500);
        }
    }

    public function selectMode(Request $request): Response
    {
        $tenant = $this->manager();
        if ($tenant === null) return self::denied();
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.', 400);

        $mode = ExperienceMode::tryFrom((string) $request->request->get('mode', ''));
        if ($mode === null) return new Response('Unsupported Experience mode.', 422);
        $run = (string)$request->request->get('run','');
        $goal = (string)$request->request->get('goal','');
        $plan = (string)$request->request->get('plan','');
        $focus=[];
        if ($run!=='') {
            if (!self::validRunReference($run)||count($this->goals->listRuns($tenant,1,$run))!==1) {
                return new Response('Run not found.',404);
            }
            $focus=['run'=>$run];
        } elseif ($goal!=='' || $plan!=='') {
            if (!self::validRunReference($goal)||count($this->goals->listGoals($tenant,1,$goal))!==1
                || ($plan!==''&&(!self::validRunReference($plan)
                    || count($this->goals->listGoalPlans($tenant,1,$plan,$goal))!==1))) {
                return new Response('Goal/Plan not found.',404);
            }
            $focus=['goal'=>$goal]+($plan!==''?['plan'=>$plan]:[]);
        }
        try {
            $state = $this->experience->workspace($tenant, 'cos.goals');
            $this->experience->saveWorkspace($tenant, 'cos.goals', '', $mode, $state['expanded_sections']);
        } catch (Throwable) { return new Response('Experience preferences unavailable.', 503); }
        return new RedirectResponse('/workspace/goals'.($focus!==[]?'?'.http_build_query($focus):''),303);
    }

    public function create(Request $request): Response
    {
        $tenant = $this->manager();
        if ($tenant === null) return self::denied();
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.', 400);

        $desired = trim((string) $request->request->get('desired_result', ''));
        $criterion = trim((string) $request->request->get('criterion', ''));
        $deadline = (string) $request->request->get('deadline', '');
        $draftKey = (string) $request->request->get('draft_key', '');
        $rawTarget = $request->request->get('target', '');
        $target = is_string($rawTarget) && ctype_digit($rawTarget) ? (int) $rawTarget : 0;
        if ($desired === '' || mb_strlen($desired) > 1200
            || !preg_match('/^[a-f0-9]{32}$/D', $draftKey)
            || !GoalMetricPresentation::supports($criterion)
            || !GoalMetricPresentation::validDeadline($deadline, new DateTimeImmutable('now'))
            || $target < 1 || $target > 1000000) {
            return new RedirectResponse('/workspace/goals?error=invalid_input', 303);
        }

        try {
            $allowedCapabilities = FederationGolden50GoalProfile::capabilities($criterion,$target);
            if (in_array($criterion, FederationSmallTaskPlanFactory::CRITERIA, true)) {
                $allowedCapabilities = [FederationSmallTaskPlanFactory::CAPABILITY];
            } elseif ($criterion === FederationCommercialGoalProfile::METRIC) {
                $allowedCapabilities = FederationCommercialGoalProfile::CAPABILITIES;
            }
        } catch (DomainException) {
            return new RedirectResponse('/workspace/goals?error=invalid_input',303);
        }

        try {
            $goal = new GoalSpecification(
                goalId: 'goal-' . substr(hash('sha256', implode("\0", [
                    $tenant->organizationId()->value(), $tenant->userId()->value(), $draftKey,
                ])), 0, 24),
                organizationId: $tenant->organizationId()->value(),
                ownerId: $tenant->userId()->value(),
                desiredResult: $desired,
                criteria: [['id' => $criterion, 'operator' => 'at_least', 'expected' => $target]],
                allowedCapabilities: $allowedCapabilities,
                deadline: $deadline,
            );
            try {
                $this->goals->createGoal($tenant, $goal);
            } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
                // Duplicate form submit is a read-back, never a second draft.
                $existing = $this->goals->specification($tenant, $goal->goalId);
                if ($existing === null || $existing->ownerId !== $goal->ownerId
                    || $existing->desiredResult !== $goal->desiredResult
                    || count($existing->criteria) !== 1
                    || ($existing->criteria[0]['id'] ?? null) !== $criterion
                    || ($existing->criteria[0]['operator'] ?? null) !== 'at_least'
                    || ($existing->criteria[0]['expected'] ?? null) !== $target
                    || $existing->deadline !== $goal->deadline) {
                    return new RedirectResponse('/workspace/goals?error=invalid_input', 303);
                }
            }
            return new RedirectResponse('/workspace/goals?created=1'.($criterion===FederationCommercialGoalProfile::METRIC
                ? '&goal='.rawurlencode($goal->goalId) : ''), 303);
        } catch (DomainException) {
            return self::denied();
        } catch (Throwable) {
            return new Response('Unable to create Goal.', 500);
        }
    }

    /**
     * Explicitly build an immutable typed Plan for a SAVED Goal. Golden 50
     * retains its verified discovery route; Sales goals allow 1..3 tasks.
     */
    public function buildPlan(Request $request, string $goalId): Response
    {
        $actor=$this->manager();
        if ($actor===null) return self::denied();
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.',400);
        try {
            $goal=$this->goals->specification($actor,$goalId);
            if ($goal===null || $goal->ownerId!==$actor->userId()->value()) {
                throw new DomainException('Only the Goal owner can propose its plan.');
            }
            $kind=(string)$request->request->get('scenario','');
            if ($kind==='golden-discovery') {
                if (($goal->criteria[0]['id']??null)!==FederationGolden50GoalProfile::METRIC
                    || ($goal->criteria[0]['expected']??null)!==50) {
                    throw new DomainException('This Goal is not the Golden 50 reference scenario.');
                }
                $universe=trim((string)$request->request->get('universe_id',''));
                $slot=(string)$request->request->get('slot','');
                $limit=(string)$request->request->get('limit','');
                if (!ctype_digit($slot) || !ctype_digit($limit)) {
                    throw new DomainException('Discovery slot and limit must be positive integers.');
                }
                $this->discoveryPlans->propose($actor,$goalId,$universe,(int)$slot,(int)$limit);
            } elseif ($kind==='commercial-ai-adopt') {
                if (!FederationCommercialGoalProfile::supports($goal)) throw new DomainException('Commercial Goal is required.');
                $plan=$this->automationIntents->adoptCommercial($actor,$goalId,
                    (string)$request->request->get('intent_id',''),(string)$request->request->get('reviewed_digest',''));
                return new RedirectResponse('/workspace/goals?'.http_build_query([
                    'goal'=>$goalId,'plan'=>$plan['plan_id'],'notice'=>'plan_proposed',
                ]),303);
            } elseif ($kind==='commercial') {
                if (!FederationCommercialGoalProfile::supports($goal)) throw new DomainException('Commercial Goal is required.');
                $universe=trim((string)$request->request->get('universe_id',''));
                $deal=trim((string)$request->request->get('deal_id',''));
                $limit=(string)$request->request->get('discovery_limit','');
                $minutes=(string)$request->request->get('due_in_minutes','');
                if (($universe!==''&&!ctype_digit($limit)) || ($deal!==''&&!ctype_digit($minutes))) {
                    throw new DomainException('Commercial operation input is invalid.');
                }
                if ($deal!==''&&!isset($this->salesTargets($actor)[$deal])) throw new DomainException('Task deal unavailable in tenant.');
                $plan=$this->commercialPlans->propose($actor,$goalId,
                    $universe!==''?['universe_id'=>$universe,'limit'=>(int)$limit]:null,
                    $deal!==''?['deal_id'=>$deal,'title'=>trim((string)$request->request->get('title','')),'due_in_minutes'=>(int)$minutes]:null);
                return new RedirectResponse('/workspace/goals?'.http_build_query([
                    'goal'=>$goalId,'plan'=>$plan['plan_id'],'notice'=>'plan_proposed',
                ]),303);
            } elseif ($kind==='small-tasks') {
                $count=(string)$request->request->get('task_count','');
                if (!in_array($count,['1','2','3'],true)) {
                    throw new DomainException('Choose one, two or three operations.');
                }
                $tasks=[];
                $targets = $this->salesTargets($actor);
                for ($i=1;$i<=(int)$count;$i++) {
                    $minutes=(string)$request->request->get('minutes_'.$i,'');
                    if (!ctype_digit($minutes)) throw new DomainException('A task deadline is invalid.');
                    $deal = trim((string)$request->request->get('deal_'.$i,''));
                    if (!isset($targets[$deal])) throw new DomainException('Task deal is unavailable in tenant.');
                    $tasks[]=[
                        'deal_id'=>$deal,
                        'title'=>trim((string)$request->request->get('title_'.$i,'')),
                        'due_in_minutes'=>(int)$minutes,
                    ];
                }
                $proposal=$this->smallPlans->propose($actor,$goalId,$tasks);
                return new RedirectResponse('/workspace/goals?'.http_build_query([
                    'goal'=>$goalId,'plan'=>$proposal['plan_id'],'notice'=>'plan_proposed',
                ]),303);
            } else {
                throw new DomainException('No executable scenario was selected.');
            }
            return self::back('notice','plan_proposed');
        } catch (DomainException|\InvalidArgumentException|\LogicException $e) {
            return self::back('blocker',self::reason($e));
        } catch (Throwable) {
            return self::back('blocker','storage_unavailable');
        }
    }

    /** Starts existing Plan approval process; never self-approves. */
    public function requestApproval(Request $request,string $planId): Response
    {
        $actor=$this->manager();
        if ($actor===null) return self::denied();
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.',400);
        $focus=[];
        try {
            $focus=$this->planFocus($actor,$planId);
            $this->planApprovals->requestApproval(
                $actor,$planId,'fed-ui-'.bin2hex(random_bytes(12)),
            );
            return self::back('notice','approval_requested',$focus);
        } catch (DomainException|\InvalidArgumentException|\LogicException $e) {
            return self::back('blocker',self::reason($e),$focus);
        } catch (Throwable) {
            return self::back('blocker','approval_unavailable',$focus);
        }
    }

    /** Starts ONE canonical technical Run after independent human Plan approval. */
    public function startPlan(Request $request,string $planId): Response
    {
        $actor=$this->manager();
        if ($actor===null) return self::denied();
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.',400);
        $focus=[];
        try {
            $focus=$this->planFocus($actor,$planId);
            if (!$this->canonical->newRunsEnabled($actor)) {
                throw new DomainException('Canonical Federation new-run rollout is not enabled for this tenant.');
            }
            $approval=$this->goals->planApprovalAction($actor,$planId);
            if (($approval['status']??null)!=='COMPLETED') {
                throw new DomainException('Plan is waiting for an independent human approval and Action receipt.');
            }
            $runId=$this->canonical->plannedRunId($actor,$planId) ?? 'run-'.bin2hex(random_bytes(12));
            $this->canonical->start($actor,$runId,$planId,(string)$approval['id']);
            return self::back('notice','run_started',['run'=>$runId]);
        } catch (DomainException|\InvalidArgumentException|\LogicException $e) {
            return self::back('blocker',self::reason($e),$focus);
        } catch (Throwable) {
            return self::back('blocker','start_unavailable',$focus);
        }
    }

    /** Operator advances the authoritative Workflow, not a Federation executor. */
    public function advanceRun(Request $request,string $runId): Response
    {
        $actor=$this->manager();
        if ($actor===null) return self::denied();
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.',400);
        $focus=[];
        try {
            $run=$this->canonical->status($actor,$runId);
            $focus=['run'=>$runId];
            $approval=$this->goals->planApprovalAction($actor,(string)$run['plan_id']);
            if (($approval['status']??null)!=='COMPLETED') {
                throw new DomainException('The original Plan approval Action is not complete.');
            }
            $result=$this->canonical->advance($actor,$runId,(string)$approval['id']);
            $state=(string)($result['state']??'');
            if ($state === 'manual_reconciliation_required') {
                return self::back('blocker','reconcile_required',$focus);
            }
            if ($state === 'awaiting_human_approval') {
                return self::back('blocker','step_approval_waiting',$focus);
            }
            if ($state === 'awaiting_action') {
                return self::back('notice','action_queued',$focus);
            }
            if ($state === 'awaiting_domain_evidence') {
                return self::back('notice','evidence_pending',$focus);
            }
            return self::back('notice','run_advanced',$focus);
        } catch (DomainException|\InvalidArgumentException|\LogicException $e) {
            return self::back('blocker',self::reason($e),$focus);
        } catch (Throwable) {
            return self::back('blocker','advance_unavailable',$focus);
        }
    }

    /** Read only through the existing scoped Sales collection query. */
    private function salesTargets(TenantContext $actor): array
    {
        $this->bindings->requireExecutable($actor, FederationSmallTaskPlanFactory::CAPABILITY);
        $data = $this->queries->ask(new GetSalesDealsCollectionQuery(
            $actor->organizationId(), '', [], 1, 200,
        ));
        $result = [];
        foreach ($data['items'] ?? [] as $deal) {
            $id = (string) ($deal['id'] ?? '');
            if (ctype_digit($id) && (int)$id > 0 && (string) ($deal['title'] ?? '') !== '') {
                $result[$id] = (string) $deal['title'];
            }
        }
        return $result;
    }

    private function planningTargets(TenantContext $actor, array $metrics): array
    {
        $targets = ['deals' => [], 'universes' => []];
        if ($metrics['sales.local_tasks_created']['plan_ready']) {
            try {
                $targets['deals'] = $this->salesTargets($actor);
            } catch (Throwable) {
                // Missing read source: no arbitrary target input.
            }
        }
        if ($metrics[FederationGolden50GoalProfile::METRIC]['plan_ready'] || $metrics[FederationCommercialGoalProfile::METRIC]['plan_ready']) {
            try { $this->bindings->requireExecutable($actor,FederationCommercialGoalProfile::DISCOVERY); }
            catch (Throwable) { return $targets; }
            try {
                foreach ($this->growth->universes($actor->organizationId()->value()) as $item) {
                    if (($item['enabled'] ?? false) && ($item['organization_id'] ?? '') === $actor->organizationId()->value()
                        && ($item['target_domain'] ?? '') === 'sales'
                        && is_string($item['universe_id'] ?? null) && is_string($item['name'] ?? null)) {
                        $targets['universes'][$item['universe_id']] = $item['name'];
                    }
                }
            } catch (Throwable) {
                // A failed read cannot enable discovery execution.
            }
        }
        return $targets;
    }

    /** Only tenant-read native identities may survive a mutation redirect. */
    private function planFocus(TenantContext $actor,string $planId):array
    {
        $plans=$this->goals->listGoalPlans($actor,1,$planId);
        if (count($plans)!==1) throw new DomainException('Plan not found.');
        return ['goal'=>(string)$plans[0]['goal_id'],'plan'=>$planId];
    }

    private static function back(string $kind,string $code,array $focus=[]): RedirectResponse
    {
        return new RedirectResponse('/workspace/goals?'.http_build_query([$kind=>$code]+$focus),303);
    }

    /** Fixed UI messages, not exception text, SQL, or untrusted JSON. */
    private static function reason(\Throwable $e): string
    {
        $s=strtolower($e->getMessage());
        return match(true) {
            str_contains($s,'rollout') => 'rollout_disabled',
            str_contains($s,'already has an execution') ||
              str_contains($s,'duplicate dispatch') => 'already_started',
            str_contains($s,'already has plans') => 'spec_frozen',
            str_contains($s,'not found') || str_contains($s,'not present')
              || str_contains($s,'unavailable in tenant') => 'not_found',
            str_contains($s,'approval_required') || str_contains($s,'policy') => 'approval_policy',
            str_contains($s,'human approval') || str_contains($s,'approval action')
              || str_contains($s,'approval reference') => 'waiting_approval',
            str_contains($s,'universe') => 'universe_unavailable',
            str_contains($s,'capability') || str_contains($s,'module')
              || str_contains($s,'handler') => 'capability_unavailable',
            str_contains($s,'task') || str_contains($s,'small scenario')
              || str_contains($s,'operation') || str_contains($s,'slot')
              || str_contains($s,'limit') => 'invalid_steps',
            str_contains($s,'owner') => 'owner_required',
            str_contains($s,'stale') => 'stale_execution',
            default => 'plan_blocked',
        };
    }

    private static function validRunReference(string $id): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_:-]{0,63}$/D', $id) === 1;
    }

    private function manager(): ?TenantContext
    {
        $tenant = $this->tenants->current();
        return $tenant !== null && $tenant->isManager() && $tenant->allows(TenantPermissions::ACCESS) && $tenant->allows(TenantPermissions::MANAGE)
            ? $tenant : null;
    }

    private static function denied(): Response
    {
        return new Response('Manager authorization required.', 403);
    }
}
