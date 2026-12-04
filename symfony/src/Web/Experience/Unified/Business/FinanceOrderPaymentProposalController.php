<?php
declare(strict_types=1);

namespace App\Web\Experience\Unified\Business;

use App\Persistence\Finance\FinanceOrderPaymentGoalProposalService;
use App\Security\SessionCsrfValidator;
use App\Web\Experience\Extension\Model\WebExtensionContext;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Kernel\Tenant\Model\TenantPermissions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use DomainException;

/** Human proposal, never payment registration or settlement execution. */
#[AsController]
final readonly class FinanceOrderPaymentProposalController
{
    public function __construct(
        private TenantContextProviderInterface $tenants,
        private SessionCsrfValidator $csrf,
        private WorkspaceCapabilityRead $read,
        private FinanceOrderPaymentGoalProposalService $proposals,
    ) {}

    public function propose(Request $request):Response
    {
        $actor=$this->tenants->current();
        if ($actor===null) return new RedirectResponse('/auth/login');
        if (!$actor->isManager()||!$actor->allows(TenantPermissions::ACCESS)||!$actor->allows(TenantPermissions::MANAGE)
            ||!$this->csrf->isValid($request)) return new Response('Forbidden',403);
        $id=(string)$request->request->get('order_id','');
        $op=(string)$request->request->get('operation','');
        $key=(string)$request->request->get('idempotency_key','');
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)||!in_array($op,['register','reconcile'],true)
            ||!preg_match('/^cuw-[a-f0-9]{32}$/D',$key)||$request->request->get('confirm')!=='yes')
            return new Response('Invalid Finance proposal.',422);
        $context=new WebExtensionContext($actor->organizationId()->value(),$actor->role()->value(),'workspace','workspaces','unified');
        $cap='finance.order.payment.'.$op;
        try {
            if (!$this->read->offersWorkflowAction($context,$cap)||!$this->read->workflowEnabled($context)) return new Response('Forbidden',403);
            $order=$this->read->query($context,'sales.order.read',['order_id'=>$id])['order']??null;
            if (($order['order_id']??null)!==$id||($order['channel']??null)!=='native'
                ||!in_array($order['currency']??null,['EUR','USD','UAH'],true)) throw new DomainException('Native order unavailable.');
            $ops=$this->read->query($context,'finance.order.payment.operations.read',['order_id'=>$id,'offset'=>0,'limit'=>100]);
            if (($ops['order_id']??null)!==$id||!is_int($ops['revision']??null)) throw new DomainException('Finance order unavailable.');
        } catch (\Throwable) { return new Response('Order or Finance proposal unavailable.',404); }
        $params=['order_id'=>$id,'currency'=>$order['currency']];
        if ($op==='register') {
            $kind=(string)$request->request->get('kind','');
            $amount=trim((string)$request->request->get('amount',''));
            $account=trim((string)$request->request->get('source_account',''));
            $ref=trim((string)$request->request->get('source_reference',''));
            if (!in_array($kind,['capture','refund'],true)||!preg_match('/^(0|[1-9][0-9]{0,11})\.[0-9]{2}$/D',$amount)||$amount==='0.00'
                ||!self::reference($account,120)||!self::reference($ref,191)) return new Response('Invalid documentary payment.',422);
            $params+=[ 'kind'=>$kind,'amount'=>$amount,'source_account'=>$account,'source_reference'=>$ref ];
            if ($kind==='refund') {
                $parent=trim((string)$request->request->get('parent_id',''));
                $match=null;
                foreach ($ops['operations']??[] as $row) if (($row['operation_id']??null)===$parent) {$match=$row;break;}
                if (!preg_match('/^[a-f0-9]{32}$/D',$parent)||($match['kind']??null)!=='capture'
                    ||($match['state']??null)!=='reconciled'||($match['source_account']??null)!==$account)
                    return new Response('Refund requires a reconciled capture from the same source account.',422);
                $params['parent_id']=$parent;
            }
        } else {
            $operation=trim((string)$request->request->get('operation_id',''));
            $statement=trim((string)$request->request->get('statement_reference',''));
            if (!preg_match('/^[a-f0-9]{32}$/D',$operation)||!self::reference($statement,191)) return new Response('Invalid reconciliation.',422);
            $match=null;
            foreach ($ops['operations']??[] as $row) if (($row['operation_id']??null)===$operation) {$match=$row;break;}
            if (($match['state']??null)!=='pending_registration') return new Response('Pending documentary registration unavailable.',422);
            // Financial terms come from independently read native operation, not from form.
            foreach (['kind','amount','source_account','source_reference'] as $field) $params[$field]=$match[$field];
            $params+=['operation_id'=>$operation,'statement_reference'=>$statement,'expected_revision'=>$ops['revision']];
        }
        try {
            $proposal=$this->proposals->propose($actor,$cap,['target_type'=>'sales_order','target_id'=>$id,'parameters'=>$params],$key);
            return new RedirectResponse('/workspace/goals?'.http_build_query(['goal'=>$proposal['goal_id'],'plan'=>$proposal['plan_id']]),303);
        } catch (DomainException) {
            return new Response('Finance proposal blocked. No payment was executed.',422);
        } catch (\Throwable $e) {
            error_log('cos.cuw.finance.order_proposal_unverified '.$e::class);
            return new Response('Proposal outcome unverified. Inspect Goals before retrying. No payment was executed by this form.',503);
        }
    }

    private static function reference(string $value,int $max):bool
    {
        return strlen($value)<=$max&&preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]*$#D',$value)===1;
    }
}
