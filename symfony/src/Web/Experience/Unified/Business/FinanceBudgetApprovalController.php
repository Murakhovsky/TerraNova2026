<?php
declare(strict_types=1);

namespace App\Web\Experience\Unified\Business;

use App\Persistence\Federation\FederationCapabilityBindingResolver;
use App\Security\SessionCsrfValidator;
use App\Web\Experience\Extension\Model\WebExtensionContext;
use App\Web\Experience\Model\EntityRef;
use App\Web\Experience\Shell\ShellBreadcrumb;
use App\Web\Experience\Shell\WorkspaceShellFactory;
use DomainException;
use Kernel\Action\ActionProposal;
use Kernel\Action\ActionStatus;
use Kernel\Observability\CorrelationId;
use Kernel\Policy\Service\ActionPolicyService;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Kernel\Tenant\Model\TenantPermissions;
use Platform\Orchestration\Goal\CapabilityJsonInputValidator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Twig\Environment;

/** Human proposal into the canonical Action/Policy/Approval runtime.
 * Finance owns the revision/cap/ledger; this endpoint never changes a budget. */
#[AsController]
final readonly class FinanceBudgetApprovalController
{
    public function __construct(
        private TenantContextProviderInterface $tenants,
        private SessionCsrfValidator $csrf,
        private WorkspaceCapabilityRead $read,
        private FederationCapabilityBindingResolver $bindings,
        private ActionPolicyService $policies,
        private WorkspaceShellFactory $shells,
        private Environment $twig,
    ) {}

    public function propose(Request $request):Response
    {
        $actor=$this->tenants->current();
        if ($actor===null) return new RedirectResponse('/auth/login');
        if (!$actor->isManager()||!$actor->allows(TenantPermissions::ACCESS)||!$actor->allows(TenantPermissions::MANAGE)
            ||!$this->csrf->isValid($request)||!ctype_digit($actor->userId()->value())) return new Response('Forbidden',403);
        $id=(string)$request->request->get('envelope_id','');
        $op=(string)$request->request->get('operation','');
        $key=(string)$request->request->get('idempotency_key','');
        $revision=filter_var($request->request->get('expected_revision'),FILTER_VALIDATE_INT);
        if (!preg_match('/^finb-[a-f0-9]{24}$/D',$id)||!in_array($op,['activate','reserve'],true)
            ||!preg_match('/^cuw-[a-f0-9]{32}$/D',$key)||$request->request->get('confirm')!=='yes'
            ||$revision===false||$revision<1) return new Response('Invalid budget proposal.',422);
        $context=new WebExtensionContext($actor->organizationId()->value(),$actor->role()->value(),'workspace','workspaces','finance-budget');
        $cap=$op==='activate'?'finance.budget.envelope.activate':'finance.budget.reservation.reserve';
        try {
            $contract=$this->bindings->requireExecutable($actor,$cap);
            if ($contract->approvalPolicy!=='required'||$contract->sideEffectLevel!=='financial'||$contract->executionBinding!=='action:'.$cap)
                return new Response('Forbidden',403);
            $row=$this->read->query($context,'finance.budget.envelope.get',['id'=>$id])['envelope']??null;
            if (($row['id']??null)!==$id||($row['source_domain']??null)!=='marketing') return new Response('Budget unavailable.',404);
            $source=$this->read->query($context,'marketing.campaign.get',['id'=>$row['source_ref']]);
            if (($source['campaign']['id']??null)!==$row['source_ref']) return new Response('Campaign unavailable.',404);
        } catch (\Throwable) { return new Response('Budget proposal unavailable.',403); }
        if (($row['revision']??null)!==$revision) return new Response('Stale budget revision. Reload native budget.',409);
        $input=['id'=>$id,'expected_revision'=>$revision];
        $parameters=['expected_revision'=>$revision];
        if ($op==='activate') {
            if (($row['state']??null)!=='DRAFT') return new Response('Only a draft budget can be activated.',409);
        } else {
            $amount=filter_var($request->request->get('amount_minor'),FILTER_VALIDATE_INT);
            $reason=trim((string)$request->request->get('reason',''));
            if (($row['state']??null)!=='ACTIVE'||$amount===false||$amount<1||$amount>1_000_000_000_000
                ||$reason===''||mb_strlen($reason)>250) return new Response('Invalid budget reservation.',422);
            // This is a preview guard, not the financial authority. The worker
            // rechecks revision, state and cap atomically before reserving.
            if (!is_int($row['available_minor']??null)||$amount>$row['available_minor'])
                return new Response('Budget limit exceeded. No proposal was created.',422);
            $parameters+=['amount_minor'=>$amount,'source_domain'=>'marketing',
                'source_operation_key'=>'cuw-reserve:'.$id.':'.$key,'reason'=>$reason];
            $input=['envelope_id'=>$id]+$parameters;
        }
        try {
            (new CapabilityJsonInputValidator())->validate($contract,$input);
            $org=$actor->organizationId()->value();
            $actorId=$actor->userId()->value();
            $actionKey='cuw-budget:'.hash('sha256',json_encode([$org,$actorId,$key],JSON_THROW_ON_ERROR));
            $proposal=new ActionProposal($cap,'finance_budget',$id,$parameters,'USER',$actorId,'APPROVAL_REQUIRED','HIGH',$actionKey,
                ['actor'=>['role'=>'USER','user_id'=>$actorId]]);
            $action=$this->policies->submit($org,$proposal,CorrelationId::generate()->value(),true);
            // A repeated request is the same proposal, never a new financial
            // instruction. Detect key reuse with different immutable terms.
            if ($action->type!==$cap||$action->targetType!=='finance_budget'||$action->targetId!==$id
                ||$action->sourceType!=='USER'||$action->sourceId!==$actorId||$action->parameters!=$parameters
                ||$action->executionMode!=='APPROVAL_REQUIRED') return new Response('Proposal key conflict.',409);
            if ($action->status!==ActionStatus::PendingApproval) return new Response('Proposal already processed or blocked. Inspect My Work.',409);
            $back=WorkspaceCapabilityRead::workspacePath('finance.budget',new EntityRef('finance.budget',$id));
            $shell=$this->shells->create($actor,$context,'Budget approval proposal',[new ShellBreadcrumb('Budgets',$back)],aiAvailable:false);
            return new Response($this->twig->render('experience/unified/business/finance_budget_approval_receipt.html.twig',[
                'shell'=>$shell,'back'=>$back,'actionId'=>$action->id,'status'=>$action->status->value,
            ]),200,['Cache-Control'=>'no-store, private','X-Robots-Tag'=>'noindex, nofollow']);
        } catch (DomainException) {
            return new Response('Independent budget approval unavailable. No budget mutation was requested.',422);
        } catch (\Throwable $e) {
            error_log('cos.cuw.finance.budget_proposal_unverified '.$e::class);
            return new Response('Proposal outcome unverified. Inspect My Work before retrying.',503);
        }
    }
}
