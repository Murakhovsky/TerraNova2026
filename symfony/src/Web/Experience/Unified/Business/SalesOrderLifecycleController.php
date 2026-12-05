<?php
declare(strict_types=1);

namespace App\Web\Experience\Unified\Business;

use App\Application\Capability\CanonicalCapabilityGateway;
use App\Security\SessionCsrfValidator;
use App\Web\Experience\Action\UIActionResolver;
use App\Web\Experience\Action\UIActionPlacement;
use App\Web\Experience\Extension\Model\WebExtensionContext;
use App\Web\Experience\Model\EntityRef;
use App\Web\Experience\Shell\ShellBreadcrumb;
use App\Web\Experience\Shell\WorkspaceShellFactory;
use DomainException;
use Kernel\Observability\CorrelationId;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Kernel\Tenant\Model\TenantPermissions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Twig\Environment;

/** Sales owns the inventory lifecycle; no direct Product reservation or Finance dispatch. */
#[AsController]
final readonly class SalesOrderLifecycleController
{
    public function __construct(
        private TenantContextProviderInterface $tenants,
        private SessionCsrfValidator $csrf,
        private UIActionResolver $actions,
        private CanonicalCapabilityGateway $gateway,
        private WorkspaceCapabilityRead $read,
        private WorkspaceShellFactory $shells,
        private Environment $twig,
    ) {}

    public function execute(Request $request):Response
    {
        $actor=$this->tenants->current();
        if ($actor===null) return new RedirectResponse('/auth/login');
        if (!$actor->isManager()||!$actor->allows(TenantPermissions::ACCESS)||!$actor->allows(TenantPermissions::MANAGE)
            ||!$this->csrf->isValid($request)) return new Response('Forbidden',403);
        $id=(string)$request->request->get('order_id','');
        $op=(string)$request->request->get('operation','');
        $revision=filter_var($request->request->get('expected_revision'),FILTER_VALIDATE_INT);
        $key=(string)$request->request->get('idempotency_key','');
        if (!in_array($op,['allocate','cancel'],true)||!preg_match('/^[a-f0-9]{32}$/D',$id)||$revision===false||$revision<1
            ||!preg_match('/^cuw-[a-f0-9]{32}$/D',$key)||$request->request->get('confirm')!=='yes') return new Response('Invalid order operation.',422);
        $input=['order_id'=>$id,'expected_revision'=>$revision,'reference'=>$key];
        if ($op==='allocate') {
            $line=filter_var($request->request->get('line_no'),FILTER_VALIDATE_INT);
            $quantity=filter_var($request->request->get('quantity'),FILTER_VALIDATE_INT);
            $location=trim((string)$request->request->get('location_id',''));
            if ($line===false||$line<1||$line>1000||$quantity===false||$quantity<1||$quantity>100000
                ||($location!==''&&!preg_match('/^[a-f0-9]{32}$/D',$location))) return new Response('Invalid allocation.',422);
            $input['items']=[['line_no'=>$line,'quantity'=>$quantity,'location_id'=>$location===''?null:$location]];
        }
        $context=new WebExtensionContext($actor->organizationId()->value(),$actor->role()->value(),'workspace','workspaces','unified');
        $entity=new EntityRef('sales.order',$id);
        $back=WorkspaceCapabilityRead::workspacePath('sales.order',$entity);
        try {
            $before=$this->read->query($context,'sales.order.read',['order_id'=>$id]);
            $life=$this->read->query($context,'sales.order.lifecycle.read',['order_id'=>$id]);
            if (($before['order']['order_id']??null)!==$id||($life['order_id']??null)!==$id||($life['inventory_authority']??null)!=='local')
                throw new DomainException('Native order unavailable.');
            $action=$this->actions->resolveOne('sales.order.'.$op,$actor,$context,$entity,UIActionPlacement::WORKSPACE_PRIMARY);
            if (!$action->enabled||$action->command!=='sales.order.lifecycle.'.$op) return new Response('Forbidden',403);
        } catch (\Throwable) {
            return new Response('Order or operation unavailable.',404);
        }
        $trace=CorrelationId::generate()->value();
        try {
            $result=$this->gateway->invoke($actor,$action->command,$input,'human_ui',$key,$trace);
            $after=$this->read->query($context,'sales.order.lifecycle.read',['order_id'=>$id]);
            if (($result['order_id']??null)!==$id||($after['order_id']??null)!==$id||!is_int($after['revision']??null)
                ||$after['revision']!==$revision+1||($after['revision']??null)!==($result['revision']??null)
                ||($after['inventory_authority']??null)!=='local'||($result['allocations']??null)!==($after['allocations']??null)
                ||($result['allocated_pending_quantity']??null)!==($after['allocated_pending_quantity']??null))
                throw new DomainException('Lifecycle readback mismatch.');
            if ($op==='cancel'&&(($after['status']??null)!=='cancelled'||($after['allocated_pending_quantity']??null)!==0)) {
                throw new DomainException('Cancellation not verified.');
            }
            if ($op==='allocate') {
                // The revision/receipt belongs to this operation; on a fresh write
                // the independently observed pending quantity must increase by the requested amount.
                if (($after['status']??null)!=='confirmed'||(!($result['replayed']??false)
                    &&($after['allocated_pending_quantity']??null)!==($life['allocated_pending_quantity']??0)+$quantity))
                    throw new DomainException('Allocation not verified.');
                $matching=false;
                foreach ($after['allocations']??[] as $allocation) {
                    if (($allocation['line_no']??null)===$line&&($allocation['quantity']??null)===$quantity
                        &&($allocation['location_id']??null)===($location===''?null:$location)
                        &&($allocation['cancelled']??null)===0&&($allocation['fulfilled']??null)===0) {$matching=true;break;}
                }
                if (!$matching) throw new DomainException('Allocation evidence unavailable.');
            }
            $receipt=['status'=>$after['status'],'revision'=>$after['revision'],'pending'=>$after['allocated_pending_quantity'],'trace'=>$trace];
        } catch (\Throwable $e) {
            error_log('cos.cuw.sales.lifecycle_unverified '.$e::class.' trace='.$trace);
            $receipt=null;
        }
        $shell=$this->shells->create($actor,$context,'Orders',[
            new ShellBreadcrumb('Orders',WorkspaceCapabilityRead::workspacePath('sales.order')),
        ],aiAvailable:false);
        return new Response($this->twig->render($receipt===null?'experience/unified/business/command_unverified.html.twig':'experience/unified/business/sales_order_lifecycle_receipt.html.twig',[
            'shell'=>$shell,'trace'=>$trace,'back'=>$back,'receipt'=>$receipt,'operation'=>$op,
        ]),$receipt===null?503:200,['Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store, private','X-Robots-Tag'=>'noindex, nofollow']);
    }
}
