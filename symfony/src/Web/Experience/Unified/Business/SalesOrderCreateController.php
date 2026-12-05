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

/** Native commercial intake: immutable terms, no inventory or monetary execution. */
#[AsController]
final readonly class SalesOrderCreateController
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

    public function create(Request $request):Response
    {
        $actor=$this->tenants->current();
        if ($actor===null) return new RedirectResponse('/auth/login');
        if (!$actor->isManager()||!$actor->allows(TenantPermissions::ACCESS)||!$actor->allows(TenantPermissions::MANAGE)
            ||($request->isMethod('POST')&&!$this->csrf->isValid($request))) return new Response('Forbidden',403);
        $context=new WebExtensionContext($actor->organizationId()->value(),$actor->role()->value(),'workspace','workspaces','sales-order-create');
        try {
            $action=$this->actions->resolveOne('sales.order.create',$actor,$context,null,UIActionPlacement::WORKSPACE_PRIMARY);
            if (!$action->enabled||$action->command!=='sales.order.create') return new Response('Forbidden',403);
        } catch (\Throwable) {
            return new Response('Order creation unavailable.',404);
        }
        $back=WorkspaceCapabilityRead::workspacePath('sales.order');
        $shell=$this->shells->create($actor,$context,'Orders',[
            new ShellBreadcrumb('Workspaces','/workspace/unified'),
            new ShellBreadcrumb('Orders',$back),
        ],aiAvailable:false);
        $q=trim((string)$request->query->get('q',''));
        $deal=trim((string)$request->query->get('deal_id',''));
        $form=['deal_id'=>$deal,'variant'=>'','quantity'=>'1','unit_price'=>'','currency'=>'UAH'];
        $extra=array_fill(0,9,['variant'=>'','quantity'=>'','unit_price'=>'']);
        $key='cuw-'.bin2hex(random_bytes(16));
        $error=null;$status=200;$receipt=null;$products=[];
        if ($request->isMethod('POST')) {
            foreach (array_keys($form) as $field) $form[$field]=trim((string)$request->request->get($field,''));
            $key=(string)$request->request->get('idempotency_key','');
            if (!preg_match('/^cuw-[a-f0-9]{32}$/D',$key)) return new Response('Invalid order submission.',422);
            $dealId=filter_var($form['deal_id'],FILTER_VALIDATE_INT);
            $rawExtra=$request->request->all('extra');
            $validExtra=count($rawExtra)<=count($extra);
            foreach ($rawExtra as $index=>$row) {
                if (!is_int($index)||!isset($extra[$index])||!is_array($row)
                    ||array_diff(array_keys($row),['variant','quantity','unit_price'])!==[]) {$validExtra=false;break;}
                foreach ($row as $field=>$value) {
                    if (!is_string($value)) {$validExtra=false;break 2;}
                    $extra[$index][$field]=trim($value);
                }
            }
            if (!$validExtra||$dealId===false||$dealId<1||!in_array($form['currency'],['UAH','USD','EUR'],true)
                ||$request->request->get('confirm')!=='yes') {
                $error='sales.p1.order.invalid';$status=422;
            } else {
                $lines=[];$minor=0;
                $rows=[array_intersect_key($form,['variant'=>true,'quantity'=>true,'unit_price'=>true]),...$extra];
                foreach ($rows as $index=>$row) {
                    if ($index>0 && $row===['variant'=>'','quantity'=>'','unit_price'=>'']) continue;
                    $quantity=filter_var($row['quantity'],FILTER_VALIDATE_INT);
                    if ($quantity===false||$quantity<1||$quantity>100000
                        ||!preg_match('/^([a-f0-9]{32}):([a-f0-9]{32})$/D',$row['variant'],$choice)
                        ||!preg_match('/^(0|[1-9][0-9]{0,8})\.([0-9]{2})$/D',$row['unit_price'],$price)) {
                        $error='sales.p1.order.invalid';$status=422;break;
                    }
                    // All arithmetic is exact and bounded, for each line and the total.
                    $priceMinor=(int)$price[1]*100+(int)$price[2];
                    if ($priceMinor>intdiv(99_999_999_999_999-$minor,$quantity)) {
                        $error='sales.p1.order.invalid';$status=422;break;
                    }
                    $minor+=$priceMinor*$quantity;
                    try {
                        $data=$this->read->query($context,'product_management.product.get',['product_id'=>$choice[1]]);
                        $product=$data['product']??null;
                        if (($data['found']??false)!==true||($product['product_id']??null)!==$choice[1]
                            ||($product['status']??null)!=='active') throw new DomainException('Product unavailable.');
                        $variant=null;
                        foreach ($product['variants']??[] as $candidate) {
                            if (($candidate['variant_id']??null)===$choice[2]&&($candidate['status']??null)==='active') {$variant=$candidate;break;}
                        }
                        if ($variant===null||!is_string($variant['sku']??null)||!is_string($product['name']??null)) throw new DomainException('Variant unavailable.');
                        $lines[]=['product_id'=>$choice[1],'variant_id'=>$choice[2],'sku'=>$variant['sku'],
                            'title'=>mb_substr(trim($product['name']),0,180),'quantity'=>$quantity,'unit_price'=>$row['unit_price']];
                    } catch (\Throwable) {
                        $error='sales.p1.order.variant_unavailable';$status=422;break;
                    }
                }
                if ($minor<1||$lines===[]) {$error=$error??'sales.p1.order.invalid';$status=422;}
                $total=intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT);
                if ($error===null) {
                    $trace=CorrelationId::generate()->value();
                    try {
                        $input=['deal_id'=>$dealId,'currency'=>$form['currency'],'lines'=>$lines,'total'=>$total];
                        $result=$this->gateway->invoke($actor,$action->command,$input,'human_ui',$key,$trace);
                        $id=$result['order']['order_id']??null;
                        if (!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new DomainException('Order receipt unavailable.');
                        $after=$this->read->query($context,'sales.order.read',['order_id'=>$id])['order']??null;
                         if (($after['order_id']??null)!==$id||($after['channel']??null)!=='native'
                            ||($after['deal_id']??null)!==$dealId||!is_int($after['customer_id']??null)||$after['customer_id']<1
                            ||($after['currency']??null)!==$input['currency']||($after['total']??null)!==$total
                            ||count($after['lines']??[])!==count($lines)) throw new DomainException('Order readback mismatch.');
                        foreach ($lines as $index=>$line) {
                            $actual=$after['lines'][$index]??null;
                            if (!is_array($actual)||($actual['line_no']??null)!==$index+1) throw new DomainException('Order line readback mismatch.');
                            foreach ($line as $field=>$value) {
                                if (($actual[$field]??null)!==$value) throw new DomainException('Order line readback mismatch.');
                            }
                        }
                        $receipt=['id'=>$id,'trace'=>$trace,'path'=>WorkspaceCapabilityRead::workspacePath('sales.order',new EntityRef('sales.order',$id))];
                    } catch (\Throwable $e) {
                        error_log('cos.cuw.sales.order_create_unverified '.$e::class.' trace='.$trace);
                        return new Response($this->twig->render('experience/unified/business/command_unverified.html.twig',[
                            'shell'=>$shell,'trace'=>$trace,'back'=>$back,
                        ]),503,['Cache-Control'=>'no-store, private','X-Robots-Tag'=>'noindex, nofollow']);
                    }
                }
            }
        }
        if ($receipt===null) {
            try {
                if (mb_strlen($q)>120) throw new DomainException('Invalid search.');
                $data=$this->read->query($context,'product_management.product.search',['q'=>$q,'limit'=>100,'offset'=>0]);
                foreach ($data['items']??[] as $row) {
                    if (($row['status']??null)!=='active'||!preg_match('/^[a-f0-9]{32}$/D',(string)($row['product_id']??''))
                        ||!preg_match('/^[a-f0-9]{32}$/D',(string)($row['variant_id']??''))) continue;
                    $products[]=['value'=>$row['product_id'].':'.$row['variant_id'],'name'=>$row['name'],'sku'=>$row['sku']];
                }
            } catch (\Throwable) {
                $error='sales.p1.order.catalog_unavailable';$status=503;
            }
        }
        return new Response($this->twig->render('experience/unified/business/sales_order_create.html.twig',[
            'shell'=>$shell,'back'=>$back,'q'=>$q,'form'=>$form,'extra'=>$extra,'products'=>$products,'csrfToken'=>$this->csrf->token($request),
            'idempotencyKey'=>$key,'error'=>$error,'receipt'=>$receipt,'retryAllowed'=>$status!==503,
        ]),$status,['Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store, private','X-Robots-Tag'=>'noindex, nofollow']);
    }
}
