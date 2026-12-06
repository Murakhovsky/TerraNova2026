<?php
declare(strict_types=1);

use App\Application\Capability\CanonicalCapabilityGateway;
use App\Infrastructure\Capability\SalesWorkspaceSummaryAdapter;
use App\Persistence\Federation\FederationCapabilityBindingResolver;
use Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesWorkspaceScope;
use Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesAccessControl;
use Domains\Sales\Infrastructure\ReadModel\MySql\MysqlSalesWorkspaceReadModel;
use Domains\Sales\Infrastructure\ReadModel\MySql\MysqlSalesWorkspaceOperationalReadModel;
use Kernel\Identity\Model\OrganizationRole;
use Kernel\Module\{ActiveModuleResolver,CanonicalCapabilityCatalog,DomainModuleRegistry,ModuleCatalog,ModuleDefinition};
use Kernel\Module\Contract\ModuleStateRepositoryInterface;
use Kernel\Shared\Domain\{OrganizationId,UserId};
use Kernel\Tenant\Model\{Permission,TenantContext,TenantPermissions};

$root=dirname(__DIR__,2);
require getenv('COS_TEST_AUTOLOAD')?:$root.'/symfony/vendor/autoload.php';
$check=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$reject=static function(callable $fn):void{try{$fn();}catch(DomainException){return;}throw new RuntimeException('Unauthorized scope accepted.');};
$db=new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',getenv('DB_HOST')?:'127.0.0.1',(int)(getenv('DB_PORT')?:3306),getenv('DB_DATABASE')?:'cos'),getenv('DB_USERNAME')?:'cos',getenv('DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pipeline=$db->query('SELECT p.organization_id,p.id,p.initial_stage_id FROM sales_pipelines p JOIN sales_pipeline_stages s ON s.id=p.initial_stage_id AND s.organization_id=p.organization_id AND s.pipeline_id=p.id WHERE p.status="ACTIVE" AND s.status="ACTIVE" ORDER BY p.organization_id LIMIT 1')->fetch();
$check(is_array($pipeline),'Sales pipeline fixture missing.');$org=$pipeline['organization_id'];$pid=$pipeline['id'];$stage=$pipeline['initial_stage_id'];$token=bin2hex(random_bytes(6));
$db->beginTransaction();
try{
    $makeUser=static function(string $suffix)use($db,$org,$token):int{
        $db->prepare('INSERT INTO tn_users(organization_id,email,password_hash,full_name,role,status) VALUES (?,?,?,?, "manager","active")')->execute([$org,$token.'-'.$suffix.'@example.test',password_hash($token,PASSWORD_DEFAULT),'Summary fixture']);
        $id=(int)$db->lastInsertId();
        $db->prepare('INSERT INTO cos_organization_memberships(organization_id,user_id,role,status) VALUES (?,?,"manager","ACTIVE")')->execute([$org,$id]);return $id;
    };
    $owner=$makeUser('owner');$other=$makeUser('other');
    $db->prepare('INSERT INTO tn_people(organization_id,public_id,full_name) VALUES (?,?,?)')->execute([$org,'P-'.$token,'Private fixture person']);$person=(int)$db->lastInsertId();
    $q=$db->prepare('INSERT INTO tn_client_cases(organization_id,public_id,person_id,type,title,status,stage,pipeline_id,stage_id,probability,priority,assigned_user_id,deal_value,currency,budget_max) VALUES (?,?,?,"buy","Private title",?,"new",?,?,50,"normal",?,?,?,99999)');
    $insert=static function(int $i,int $who,?string $money,string $currency,string $status='active')use($q,$org,$token,$person,$pid,$stage):void{$q->execute([$org,'D-'.$token.'-'.$i,$person,$status,$pid,$stage,$who,$money,$currency]);};
    for($i=0;$i<251;$i++)$insert($i,$owner,'10.01','USD');
    $insert(251,$owner,'20.02','EUR');$insert(252,$owner,null,'UAH');$insert(253,$owner,'100.00','USD','closed');$insert(254,$other,'333.00','UAH');
    $read=new MysqlSalesWorkspaceReadModel($db);$scope=new MysqlSalesWorkspaceScope($db,new MysqlSalesAccessControl($db));
    $modules=new ModuleCatalog([ModuleDefinition::fromArray(require $root.'/app/Domains/Sales/module.php'),ModuleDefinition::fromArray(require $root.'/app/Domains/ProductManagement/module.php')]);$catalog=new CanonicalCapabilityCatalog($modules);
    $active=new ActiveModuleResolver($modules,new class implements ModuleStateRepositoryInterface{
        public bool $enabled=true;
        public function enabledOverride(string $organizationId,string $moduleId):?bool{return $this->enabled;}
        public function setEnabled(string $organizationId,string $moduleId,bool $enabled):void{$this->enabled=$enabled;}
    });
    $scoped=new \Domains\Sales\Application\Service\SalesWorkspaceScopedReadService($scope,$read);
    $analytics=new \Domains\Sales\Infrastructure\ReadModel\MySql\MysqlSalesCommercialAnalyticsReadModel($db);
    $analyticsService=new \Domains\Sales\Application\Service\SalesCommercialAnalyticsService($scope,$analytics);
    $entityScope=new \Domains\Sales\Application\Service\SalesEntityScopeService($scope,$read);
    $authority=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesMutationAuthority($db,$scope,new MysqlSalesAccessControl($db));
    $guard=new \Domains\Sales\Application\Service\SalesMutationGuard(new \Infrastructure\Platform\Persistence\MySql\Transaction\TransactionManager($db),$authority);
    $policy=new \App\Application\Sales\SalesDirectInvocationPolicy($entityScope,new MysqlSalesAccessControl($db),new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesOfferRepository($db),$guard);
    $teamSummary=new \Domains\Sales\Application\Service\SalesTeamSummaryService(
        new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesTeamScope($db,$scope,new MysqlSalesAccessControl($db)),$read);
    $orderRepo=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesOrderRepository($db);
    $productStore=new \Domains\ProductManagement\Infrastructure\Persistence\MySqlProductManagementStore($db,new \Infrastructure\Platform\Persistence\MySql\Event\MysqlEventStore($db));
    $productReferences=new \Domains\ProductManagement\Application\Service\ProductCommercialReference($productStore);
    $references=new class($productReferences) implements \Domains\Sales\Application\Contract\SalesOfferReferencePort {
        public function __construct(private \Domains\ProductManagement\Application\Contract\ProductCommercialReferencePort $products){}

        public function resolve(string $org,array $line):?array{
            return ($line['product_id']??null)===str_repeat('a',32)&&in_array($line['variant_id']??null,[str_repeat('b',32),str_repeat('c',32)],true)&&($line['sku']??null)==='LAMP-1'
                ?['product_id'=>str_repeat('a',32),'variant_id'=>$line['variant_id'],'sku'=>'LAMP-1','name'=>'Lamp']:$this->products->quoteReference($org,(string)($line['product_id']??''),(string)($line['variant_id']??''));
        }
    };
    $receipts=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesMutationReceiptRepository($db);
    $orderService=new \Domains\Sales\Application\Service\SalesOrderService($orderRepo,$receipts,$guard,$entityScope,$references,null,new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesTeamScope($db,$scope,new MysqlSalesAccessControl($db)));
    // Actual Shopify source + HMAC inbox + PDO, with a provider-only mock transport.
    $shop='order-'.$token.'.myshopify.com';
    putenv('SHOPIFY_SHOP_DOMAIN='.$shop);putenv('SHOPIFY_CLIENT_ID=order-fixture');putenv('SHOPIFY_CLIENT_SECRET=order-fixture-secret');
    $shopStore=new \Domains\ProductManagement\Infrastructure\Shopify\ShopifyObservationStore($db);
    $conn=$shopStore->provision($org,$shop,'shopify_env_primary');
    $shopStore->map($org,$conn,'product','gid://shopify/Product/41',str_repeat('a',32));
    $shopStore->map($org,$conn,'variant','gid://shopify/ProductVariant/42',str_repeat('b',32));
    $http=new class implements \Domains\ProductManagement\Infrastructure\Shopify\ShopifyHttpTransportInterface {
        public bool $returnScope=true;public bool $badReturn=false;public bool $fulfilledLifecycle=false;public bool $lifecycleCountMismatch=false;public bool $fulfillmentScope=true;public bool $fulfillmentTruncated=false;public bool $journeyReady=false;public bool $historyDenied=false;public bool $historyPaged=false;public bool $historyDuplicate=false;public bool $historyUnstable=false;public int $historyPages=0;public bool $journeyDenied=false;public string $journeyCampaign='mkt-aaaaaaaaaaaaaaaaaaaaaaaa';
        public int $reads=0;public string $updated='2026-11-24T10:00:00Z';public string $financial='PAID';
        public string $current='120.00';public bool $edited=false;public bool $fail=false;public bool $unmapped=false;public bool $truncated=false;public bool $multi=false;public bool $revisionShift=false;public bool $pageMode=false;public bool $temporaryFailure=false;
        public function post(string $url,array $headers,string $body):array
        {
            if(str_ends_with($url,'/oauth/access_token'))return ['status'=>200,'body'=>'{"access_token":"fake-order-token"}'];
            if(!str_ends_with($url,'/admin/api/2026-10/graphql.json')||($headers['X-Shopify-Access-Token']??null)!=='fake-order-token')throw new RuntimeException('Wrong provider boundary.');
            $request=json_decode($body,true,512,JSON_THROW_ON_ERROR);
            if(!str_starts_with($request['query'],'query ')||str_contains($request['query'],'mutation'))throw new RuntimeException('Unexpected Shopify write.');
            ++$this->reads;
            if($this->temporaryFailure)return ['status'=>503,'body'=>'{}'];
            if($this->fail)return ['status'=>403,'body'=>'{}'];
            $money=static fn(string $amount)=>['shopMoney'=>['amount'=>$amount,'currencyCode'=>'EUR']];
            $data=['currentAppInstallation'=>['accessScopes'=>[['handle'=>'read_orders']]]];
            if(($this->historyDenied&&str_contains($request['query'],'COSCommerceOrderHistory'))
                ||($this->journeyDenied&&str_contains($request['query'],'COSCommerceOrderJourney'))){
                return ['status'=>200,'body'=>'{"errors":[{"message":"Protected data unavailable","extensions":{"code":"ACCESS_DENIED"}}]}'];
            }
            if($this->historyPaged&&str_contains($request['query'],'COSCommerceOrderHistory')){
                ++$this->historyPages;$after=$request['variables']['after']??null;
                if($after!==null&&$after!=='history-2')throw new RuntimeException('Unexpected history cursor.');
                $first=['id'=>'gid://shopify/CustomerVisit/301','occurredAt'=>'2026-11-23T08:00:00Z','utmParameters'=>null];
                $last=['id'=>'gid://shopify/CustomerVisit/302','occurredAt'=>'2026-11-24T08:00:00Z','utmParameters'=>['source'=>'meta','medium'=>'paid_social','campaign'=>$this->journeyCampaign]];
                $nodes=[$first];
                for($n=0;$n<99;$n++)$nodes[]=['id'=>'gid://shopify/CustomerVisit/'.(1000+$n),'occurredAt'=>'2026-11-23T09:00:00Z','utmParameters'=>null];
                if($after!==null)$nodes=[$this->historyDuplicate?$first:$last];
                if($this->historyUnstable&&$after===null&&$this->historyPages>2)$nodes[1]['utmParameters']=$last['utmParameters'];
                $data['order']=['id'=>$request['variables']['id'],'createdAt'=>'2026-11-24T09:00:00Z','customerJourneySummary'=>[
                    'ready'=>true,'firstVisit'=>$first,'lastVisit'=>$last,'momentsCount'=>['count'=>101,'precision'=>'EXACT'],
                    'moments'=>['nodes'=>$nodes,'pageInfo'=>['hasNextPage'=>$after===null,'hasPreviousPage'=>$after!==null,'endCursor'=>$after===null?'history-2':'history-final']]]];
            }elseif(str_contains($request['query'],'COSCommerceFulfillmentEvidence')){
                if($this->fulfillmentScope)foreach(['merchant_managed','third_party','assigned'] as $scope)$data['currentAppInstallation']['accessScopes'][]=['handle'=>'read_'.$scope.'_fulfillment_orders'];
                $data['order']=['id'=>$request['variables']['id'],'updatedAt'=>$this->updated,'test'=>false,'cancelledAt'=>null,'displayFulfillmentStatus'=>$this->fulfilledLifecycle?'FULFILLED':'UNFULFILLED',
                    'fulfillmentOrders'=>['nodes'=>[['id'=>'gid://shopify/FulfillmentOrder/900','status'=>'OPEN','requestStatus'=>'UNSUBMITTED','assignedLocation'=>['location'=>['id'=>'gid://shopify/Location/88']],
                        'lineItems'=>['nodes'=>[['id'=>'gid://shopify/FulfillmentOrderLineItem/901','totalQuantity'=>1,'remainingQuantity'=>1,'lineItem'=>['id'=>'gid://shopify/LineItem/77']]],'pageInfo'=>['hasNextPage'=>false]]]],
                        'pageInfo'=>['hasNextPage'=>$this->fulfillmentTruncated]]];
                if(str_contains($request['query'],'COSCommerceFulfillmentEvidenceLifecycle')){
                    if($this->returnScope)$data['currentAppInstallation']['accessScopes'][]=['handle'=>'read_returns'];
                    $o=&$data['order'];$o['edited']=false;
                    $o['lineItems']=['nodes'=>[['id'=>'gid://shopify/LineItem/77','quantity'=>1,'product'=>['id'=>'gid://shopify/Product/41'],'variant'=>['id'=>'gid://shopify/ProductVariant/42']]],'pageInfo'=>['hasNextPage'=>false]];
                    $o['fulfillmentsCount']=['count'=>$this->lifecycleCountMismatch?2:($this->fulfilledLifecycle?1:0),'precision'=>'EXACT'];
                    $o['fulfillments']=[];$o['returns']=['nodes'=>[],'pageInfo'=>['hasNextPage'=>false]];
                    if($this->fulfilledLifecycle){
                        $o['fulfillmentOrders']['nodes'][0]['status']='CLOSED';
                        $o['fulfillmentOrders']['nodes'][0]['lineItems']['nodes'][0]['remainingQuantity']=0;
                        $o['fulfillments']=[['id'=>'gid://shopify/Fulfillment/701','status'=>'SUCCESS','location'=>['id'=>'gid://shopify/Location/88'],
                            'fulfillmentLineItems'=>['nodes'=>[['id'=>'gid://shopify/FulfillmentLineItem/702','quantity'=>1,'lineItem'=>['id'=>'gid://shopify/LineItem/77']]],'pageInfo'=>['hasNextPage'=>false]]]];
                        $o['returns']['nodes']=[['id'=>'gid://shopify/Return/703','status'=>'CLOSED','returnLineItems'=>['nodes'=>[
                            ['__typename'=>'ReturnLineItem','id'=>'gid://shopify/ReturnLineItem/704','quantity'=>1,'processedQuantity'=>$this->badReturn?2:1,'fulfillmentLineItem'=>['id'=>'gid://shopify/FulfillmentLineItem/702']]],
                            'pageInfo'=>['hasNextPage'=>false]]]];
                    }
                    unset($o);
                }
            }elseif(str_contains($request['query'],'COSCommerceOrderPage')){
                $cursor=$request['variables']['after']??null;
                if($this->pageMode){
                    if(!str_starts_with($request['variables']['filter']??'','created_at:<='))throw new RuntimeException('Backfill cutoff missing.');
                    $data['orders']=['nodes'=>[['id'=>'gid://shopify/Order/'.($cursor===null?'12348':'12349')]],'pageInfo'=>['hasNextPage'=>$cursor===null,'endCursor'=>$cursor===null?'page-2':null]];
                }else $data['orders']=['nodes'=>[['id'=>'gid://shopify/Order/12345']],'pageInfo'=>['hasNextPage'=>false,'endCursor'=>null]];
            }elseif(str_contains($request['query'],'COSCommerceOrderLines')){
                if(($request['variables']['after']??null)!=='line-2')throw new RuntimeException('Wrong order line cursor.');
                $data['order']=['id'=>$request['variables']['id'],'updatedAt'=>$this->revisionShift?'2026-11-24T12:01:00Z':$this->updated,
                    'lineItems'=>['nodes'=>[['id'=>'gid://shopify/LineItem/78','quantity'=>1,'sku'=>'LAMP-1','product'=>['id'=>'gid://shopify/Product/41'],
                        'variant'=>['id'=>'gid://shopify/ProductVariant/42'],'originalUnitPriceSet'=>$money('60.00')]],'pageInfo'=>['hasNextPage'=>false,'endCursor'=>null]]];
            }else{
                $data['order']=['id'=>$request['variables']['id'],'createdAt'=>'2026-11-24T09:00:00Z','updatedAt'=>$this->updated,'cancelledAt'=>null,'test'=>false,
                    'customerJourneySummary'=>['ready'=>$this->journeyReady,
                        'firstVisit'=>['id'=>'gid://shopify/CustomerVisit/301','occurredAt'=>'2026-11-23T08:00:00Z','utmParameters'=>null],
                        'lastVisit'=>['id'=>'gid://shopify/CustomerVisit/302','occurredAt'=>'2026-11-24T08:00:00Z','utmParameters'=>['source'=>'meta','medium'=>'paid_social','campaign'=>$this->journeyCampaign]],
                        'momentsCount'=>['count'=>2,'precision'=>'EXACT'],'moments'=>['nodes'=>[
                            ['id'=>'gid://shopify/CustomerVisit/301','occurredAt'=>'2026-11-23T08:00:00Z','utmParameters'=>null],
                            ['id'=>'gid://shopify/CustomerVisit/302','occurredAt'=>'2026-11-24T08:00:00Z','utmParameters'=>['source'=>'meta','medium'=>'paid_social','campaign'=>$this->journeyCampaign]]],
                            'pageInfo'=>['hasNextPage'=>false,'hasPreviousPage'=>false]]],
                    'edited'=>$this->edited,'taxesIncluded'=>true,'displayFinancialStatus'=>$this->financial,'displayFulfillmentStatus'=>$this->fulfilledLifecycle?'FULFILLED':'UNFULFILLED',
                    'originalTotalPriceSet'=>$money('120.00'),'totalPriceSet'=>$money('120.00'),'currentTotalPriceSet'=>$money($this->current),
                    'totalDiscountsSet'=>$money('0.00'),'totalTaxSet'=>$money('20.00'),'totalShippingPriceSet'=>$money('0.00'),
                    'lineItems'=>['nodes'=>[['id'=>'gid://shopify/LineItem/77','quantity'=>1,'sku'=>'LAMP-1','product'=>['id'=>'gid://shopify/Product/41'],
                        'variant'=>['id'=>'gid://shopify/ProductVariant/'.($this->unmapped?'99':'42')],'originalUnitPriceSet'=>$money($this->multi?'60.00':'120.00')]],
                        'pageInfo'=>['hasNextPage'=>$this->truncated||$this->multi,'endCursor'=>$this->multi?'line-2':null]]];
            }
            return ['status'=>200,'body'=>json_encode(['data'=>$data],JSON_THROW_ON_ERROR)];
        }
    };
    $productRefs=new class implements \Domains\ProductManagement\Application\Contract\ProductCommercialReferencePort {
        public function quoteReference(string $org,string $productId,string $variantId):?array{
            return $productId===str_repeat('a',32)&&in_array($variantId,[str_repeat('b',32),str_repeat('c',32)],true)?['product_id'=>$productId,'variant_id'=>$variantId,'sku'=>'LAMP-1','name'=>'Lamp']:null;
        }
    };
    $source=new \Domains\ProductManagement\Infrastructure\Shopify\ShopifyCommerceOrderSource($shopStore,
        new \Domains\ProductManagement\Infrastructure\Shopify\ShopifyReadClient($http),
        new \Domains\ProductManagement\Infrastructure\Shopify\ShopifyClientCredentials($http),$active,$productRefs);
    $reconcile=new \Domains\Sales\Application\Service\SalesOrderReconciliationService($source,
        new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesOrderSourceRepository($db),$orderRepo,$receipts,$guard,$orderService,$references,$orderRepo);
    $syncTx=new \Infrastructure\Platform\Persistence\MySql\Transaction\TransactionManager($db);
    $syncEvents=new \Kernel\Event\EventBus(new class implements \Kernel\Event\Contract\EventStoreInterface {
        public function append(\Kernel\Event\DomainEvent $event):void{}
        public function find(string $eventId):?\Kernel\Event\DomainEvent{return null;}
        public function findByAggregate(string $organizationId,string $aggregateType,string $aggregateId,int $limit=100):array{return [];}
    },$syncTx);
    $syncQueue=new \Infrastructure\Platform\Persistence\MySql\Queue\MysqlJobQueue($db,$syncTx,$syncEvents);
    $syncRepo=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesOrderSyncRepository($db);
    $sync=new \Domains\Sales\Application\Service\SalesOrderSyncService($syncRepo,$source,$reconcile,$guard,$syncQueue,
        new \Infrastructure\Platform\ReadModel\MySql\MysqlAsyncOperationReadModel($db),$active);
    $syncHandler=new \Domains\Sales\Automation\Job\SalesOrderSyncJobHandler($sync);
    // Contract-level Finance test double; real Finance writes/approval are covered in finance_order_payments_mysql.php.
    $financeEvidence=new class implements \Domains\Finance\Application\Contract\CommerceOrderFinancialEvidenceReadPort{
        public array $facts=[];
        public function financialEvidence(string $organizationId,string $orderId):?array
        {return $this->facts[$orderId]??null;}
    };
    $lifecycle=new \Domains\Sales\Application\Service\SalesOrderLifecycleService($orderRepo,$orderRepo,$receipts,$guard,$authority,$entityScope,$productStore,$active,new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesOrderSourceRepository($db),$financeEvidence);
    $reports=new \Domains\Sales\Application\Service\SalesReportService($analyticsService,
        new \Domains\Sales\Application\Service\SalesOrderReportService($orderRepo,$scope,$guard,$authority,$financeEvidence));
    $gateway=new CanonicalCapabilityGateway($catalog,$active,new FederationCapabilityBindingResolver($catalog,new DomainModuleRegistry([]),$active),[
        new SalesWorkspaceSummaryAdapter($scope,$read),
        new \App\Infrastructure\Capability\SalesWorkspaceLeadsListAdapter($scoped),
        new \App\Infrastructure\Capability\SalesWorkspaceDealsListAdapter($scoped),
        new \App\Infrastructure\Capability\SalesWorkspaceTimelineAdapter($scoped),
        new \App\Infrastructure\Capability\SalesAnalyticsOutcomesAdapter($analyticsService),
        new \App\Infrastructure\Capability\SalesAnalyticsForecastAdapter($analyticsService),
        new \App\Infrastructure\Capability\SalesAnalyticsConversionAdapter($analyticsService),
        new \App\Infrastructure\Capability\SalesAnalyticsStagesAdapter($analyticsService),
        new \App\Infrastructure\Capability\SalesReportDataAdapter($reports),
        new \App\Infrastructure\Capability\SalesWorkspaceTeamSummaryAdapter($teamSummary),
        new \App\Infrastructure\Capability\SalesOrderCreateAdapter($orderService),
        new \App\Infrastructure\Capability\SalesOrderReadAdapter($orderService),
        new \App\Infrastructure\Capability\SalesOrderListAdapter($orderService),
        new \App\Infrastructure\Capability\SalesOrderSourceReconcileAdapter($reconcile),
        new \App\Infrastructure\Capability\SalesOrderSourcePageAdapter($reconcile),
        new \App\Infrastructure\Capability\SalesOrderSourcePendingAdapter($reconcile),
        new \App\Infrastructure\Capability\SalesOrderSyncStartAdapter($sync),
        new \App\Infrastructure\Capability\SalesOrderSyncStatusAdapter($sync),
        new \App\Infrastructure\Capability\SalesOrderLifecycleConfirmAdapter($lifecycle),
        new \App\Infrastructure\Capability\SalesOrderLifecycleAllocateAdapter($lifecycle),
        new \App\Infrastructure\Capability\SalesOrderLifecycleReleaseAdapter($lifecycle),
        new \App\Infrastructure\Capability\SalesOrderLifecycleFulfillAdapter($lifecycle),
        new \App\Infrastructure\Capability\SalesOrderLifecycleCancelAdapter($lifecycle),
        new \App\Infrastructure\Capability\SalesOrderLifecycleReturnAdapter($lifecycle),
        new \App\Infrastructure\Capability\SalesOrderLifecycleReadAdapter($lifecycle),
        new \App\Infrastructure\Capability\SalesDealStateReadAdapter(new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlDealRepository($db)),
        new \App\Infrastructure\Capability\SalesInboundRequestReadAdapter($read)
    ],[$policy]);
    $actor=static fn(string $tenant,int $user)=>new TenantContext(UserId::fromString((string)$user),OrganizationId::fromString($tenant),OrganizationRole::fromString('manager'),[Permission::fromString(TenantPermissions::ACCESS),Permission::fromString(TenantPermissions::MANAGE)]);
    $manager=$actor($org,$owner);
    $invoke=static fn(array $in)=>$gateway->invoke($manager,'sales.workspace.summary.read',$in,'trusted_read','','summary-test');
    $summary=$invoke(['pipeline_id'=>$pid]);
    $check($summary['scope']['owner_id']===$owner&&$summary['counts']['active_deals']===253&&$summary['counts']['monetary_deals']===252,'Open scope/coverage mismatch.');
    $by=array_column($summary['money_by_currency'],null,'currency');
    $check(count($by)===2&&$by['USD']['deal_count']===251&&$by['USD']['pipeline_value']==='2512.51'&&$by['USD']['weighted_value']==='1256.26'&&$by['EUR']['pipeline_value']==='20.02','Currency/decimal or page truncation defect.');
    $check(!str_contains(json_encode($summary,JSON_THROW_ON_ERROR),'Private'),'PII exposed by aggregate contract.');
    $check($summary['stages'][0]['deal_count']===253,'Stage population truncated.');
    $reject(fn()=>$invoke(['scope'=>'tenant']));
    $reject(fn()=>$invoke(['scope'=>'owner','owner_id'=>$other]));
    $reject(fn()=>$invoke(['scope'=>'self','owner_id'=>$other]));
    $reject(fn()=>$gateway->invoke($actor('foreign-'.$token,$owner),'sales.workspace.summary.read',[],'trusted_read','','foreign'));
    $db->prepare('INSERT INTO sales_user_capabilities(organization_id,user_id,capability,status,granted_by,created_at,updated_at) VALUES (?,?,"sales.director.view","ACTIVE",?,NOW(6),NOW(6))')->execute([$org,$owner,(string)$owner]);
    $check($invoke(['scope'=>'owner','owner_id'=>$other])['money_by_currency'][0]['pipeline_value']==='333.00','Director owner filter failed.');
    $all=$invoke(['scope'=>'tenant','pipeline_id'=>$pid]);$check($all['scope']['owner_id']===null&&$all['counts']['active_deals']>=254,'Director tenant scope failed.');
    $db->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=? AND capability="sales.director.view"')->execute([$org,$owner]);
    $reject(fn()=>$invoke(['scope'=>'tenant']));
    $teams=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesTeamAdministration($db);
    $team=$teams->createTeam($org,['name'=>'Summary team','code'=>'S5_'.strtoupper($token)],(string)$owner);
    $teamId=$team['id'];
    $teams->setMember($org,$teamId,$owner,['role'=>'LEAD','status'=>'ACTIVE','assignment_enabled'=>true],(string)$owner);
    $teams->setMember($org,$teamId,$other,['role'=>'MEMBER','status'=>'ACTIVE','assignment_enabled'=>true],(string)$owner);
    $check($invoke(['scope'=>'owner','owner_id'=>$other])['counts']['active_deals']===1,'Active team lead scope failed.');
    $teamCall=static fn($who)=>$gateway->invoke($who,'sales.workspace.team.summary.read',['team_id'=>$teamId,'pipeline_id'=>$pid],'trusted_read','','team-summary');
    $teamData=$teamCall($manager);
    $check($teamData['scope']['member_count']===2&&$teamData['counts']['active_deals']===254,'Team population incorrect.');
    $teamMoney=array_column($teamData['money_by_currency'],null,'currency');
    $check($teamMoney['USD']['pipeline_value']==='2512.51'&&$teamMoney['UAH']['pipeline_value']==='333.00','Team exact currency totals incorrect.');
    $check($read->summaryForOwners($org,[],$pid)['counts']['active_deals']===0,'Empty team widened to tenant.');
    $reject(fn()=>$teamCall($actor($org,$other)));
    $db->prepare('UPDATE sales_teams SET status="DISABLED" WHERE organization_id=? AND id=?')->execute([$org,$teamId]);
    $reject(fn()=>$invoke(['scope'=>'owner','owner_id'=>$other]));
    $reject(fn()=>$teamCall($manager));
    // P3: forecast is a complete current projection, not a historical snapshot.
    $analytics=new \Domains\Sales\Infrastructure\ReadModel\MySql\MysqlSalesCommercialAnalyticsReadModel($db);
    $db->prepare('UPDATE tn_client_cases SET expected_close_at=? WHERE organization_id=? AND assigned_user_id=? AND currency="USD" AND status="active"')->execute(['2026-12-10',$org,$owner]);
    $db->prepare('UPDATE tn_client_cases SET expected_close_at=? WHERE organization_id=? AND assigned_user_id=? AND currency="EUR"')->execute(['2026-12-01',$org,$owner]);
    $forecast=$analytics->forecast($org,$owner,$pid,'2026-12-01','2027-01-01');
    $buckets=array_column($forecast['buckets'],null,'bucket');
    $money=array_column($buckets['in_period']['money_by_currency'],null,'currency');
    $check($buckets['in_period']['deal_count']===252&&$money['USD']['pipeline_value']==='2512.51'&&$money['USD']['weighted_value']==='1256.26'&&$money['EUR']['pipeline_value']==='20.02','Forecast amounts or scoped population invalid.');
    $check($buckets['unscheduled']['deal_count']===1&&$buckets['unscheduled']['unknown_value_count']===1,'Forecast missing-value coverage invalid.');
    $db->prepare('UPDATE tn_client_cases SET expected_close_at=? WHERE organization_id=? AND assigned_user_id=? AND currency="EUR"')->execute(['2027-01-01',$org,$owner]);
    $next=array_column($analytics->forecast($org,$owner,$pid,'2026-12-01','2027-01-01')['buckets'],null,'bucket');
    $check($next['after_period']['deal_count']===1&&$next['in_period']['deal_count']===251,'Forecast exclusive end boundary invalid.');
    $otherForecast=array_column($analytics->forecast($org,$other,$pid,'2026-12-01','2027-01-01')['buckets'],null,'bucket');
    $check($otherForecast['unscheduled']['deal_count']===1,'Forecast other owner scope invalid.');
    $reject(fn()=>$analytics->forecast($org,$owner,$pid,'2026-02-30','2026-03-02'));
    $reject(fn()=>$analytics->forecast($org,$owner,$pid,'2026-12-01','2026-12-01'));
    $analyticsService=new \Domains\Sales\Application\Service\SalesCommercialAnalyticsService($scope,$analytics);
    $analyticsInput=['pipeline_id'=>$pid,'from'=>'2026-12-01','to'=>'2027-01-01'];
    $check($analyticsService->read($org,$owner,'forecast',$analyticsInput)===$analytics->forecast($org,$owner,$pid,'2026-12-01','2027-01-01'),'Scoped analytics application parity failed.');
    $reject(fn()=>$analyticsService->read($org,$owner,'forecast',$analyticsInput+['scope'=>'tenant']));
    $reject(fn()=>$analyticsService->read($org,$owner,'outcomes',$analyticsInput+['scope'=>'owner','owner_id'=>$other]));
    $reject(fn()=>$analyticsService->read('foreign-'.$token,$owner,'forecast',$analyticsInput));
    $db->prepare('INSERT INTO sales_user_capabilities(organization_id,user_id,capability,status,granted_by,created_at,updated_at) VALUES (?,?, "sales.director.view","ACTIVE",?,NOW(6),NOW(6))')->execute([$org,$owner,(string)$owner]);
    $check($analyticsService->read($org,$owner,'forecast',$analyticsInput+['scope'=>'tenant'])['owner_id']===null,'Director analytics scope failed.');
    $db->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=? AND capability="sales.director.view"')->execute([$org,$owner]);
    $reject(fn()=>$analyticsService->read($org,$owner,'forecast',$analyticsInput+['scope'=>'tenant']));
    $dash=$read->dashboard($org,$owner);$check($dash['kpis']['pipeline_value']===null&&$dash['kpis']['money_by_currency']===$summary['money_by_currency']&&$dash['metrics']===[],'Dashboard parity/tenant leakage.');
    $operational=new MysqlSalesWorkspaceOperationalReadModel($db,$read);
    $pipelines=$operational->pipelines($org);$p=array_values(array_filter($pipelines,fn($x)=>$x['id']===$pid))[0];
    $s=array_values(array_filter($p['stages'],fn($x)=>$x['id']===$stage))[0];$check($s['deal_count']>=254&&count($s['money_by_currency'])>=3&&$s['pipeline_value']===null,'UI pipeline aggregate incorrect.');
    $page=static fn(string $cap,array $in)=>$gateway->invoke($manager,$cap,$in,'trusted_read','','scope-list');
    $first=$page('sales.workspace.deals.list',['status'=>'active','limit'=>100,'pipeline_id'=>$pid]);
    $second=$page('sales.workspace.deals.list',['status'=>'active','limit'=>100,'offset'=>100,'pipeline_id'=>$pid]);
    $third=$page('sales.workspace.deals.list',['status'=>'active','limit'=>100,'offset'=>200,'pipeline_id'=>$pid]);
    $check(count($first['items'])===100&&$first['has_more']&&count($second['items'])===100&&$second['has_more']&&count($third['items'])===53&&!$third['has_more'],'Scoped list pagination incorrect.');
    $check(count(array_unique(array_column([...$first['items'],...$second['items'],...$third['items']],'id')))===253,'Stable ordering lost or duplicated rows.');
    $check(!str_contains(json_encode($first,JSON_THROW_ON_ERROR),'Private'),'Deal list leaked PII.');
    $reject(fn()=>$page('sales.workspace.deals.list',['scope'=>'owner','owner_id'=>$other]));
    $ownedId=$first['items'][0]['id'];
    $q=$db->prepare('SELECT id FROM tn_client_cases WHERE organization_id=? AND assigned_user_id=? LIMIT 1');$q->execute([$org,$other]);$otherId=(int)$q->fetchColumn();
    $db->prepare('INSERT INTO tn_client_case_activities(organization_id,client_case_id,activity_type,title,body,completed_at) VALUES (?,?,"note","Private note","Private message",NOW())')->execute([$org,$ownedId]);
    $timeline=$page('sales.workspace.deal.timeline.read',['deal_id'=>$ownedId]);
    $check($timeline['found']&&count($timeline['items'])===1&&$timeline['items'][0]['status']==='completed'&&!str_contains(json_encode($timeline,JSON_THROW_ON_ERROR),'Private'),'Timeline redaction/state incorrect.');
    $check(!$page('sales.workspace.deal.timeline.read',['deal_id'=>$otherId])['found'],'Foreign owner history leaked.');
    $leadRepo=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlInboundLeadRepository($db);
    foreach([$owner,$other] as $i=>$u){
        $lead=$leadRepo->create($org,['person_id'=>null,'client_case_id'=>null,'property_id'=>null,'full_name'=>'Private Lead','phone'=>null,'email'=>'lead-'.$i.'-'.$token.'@example.test','role'=>'buyer','deal_type'=>'consultation','message'=>'Private body','source_page'=>'/ci']);
        $db->prepare('UPDATE tn_leads SET assigned_user_id=? WHERE organization_id=? AND id=?')->execute([$u,$org,$lead]);
    }
    $leads=$page('sales.workspace.leads.list',['status'=>'new']);
    $check(count($leads['items'])===1&&$leads['items'][0]['owner_id']===$owner&&!str_contains(json_encode($leads,JSON_THROW_ON_ERROR),'Private'),'Scoped lead list mismatch.');
    $analyticsCall=static fn(string $view,array $input)=>$gateway->invoke($manager,'sales.analytics.'.$view.'.read',$input,'trusted_read','','analytics-test');
    $range=['from'=>'2026-12-01','to'=>'2027-01-01'];
    $check($analyticsCall('forecast',$range+['pipeline_id'=>$pid])===$analytics->forecast($org,$owner,$pid,$range['from'],$range['to']),'Forecast capability parity failed.');
    $check($analyticsCall('outcomes',$range)['win_rate_percent']===null,'Empty outcome period returned fabricated rate.');
    $reject(fn()=>$analyticsCall('forecast',$range+['scope'=>'tenant']));
    $reject(fn()=>$analyticsCall('stages',$range+['scope'=>'owner','owner_id'=>$other]));
    $reject(fn()=>$analyticsCall('conversion',$range+['pipeline_id'=>$pid]));
    $reject(fn()=>$analyticsCall('outcomes',['from'=>'2026-02-30','to'=>'2026-03-02']));
    $leadId=$leads['items'][0]['id'];
    // P0 My Work: use the existing native activity stores and active memberships.
    // Roll back just these fixtures to preserve the remaining commercial suite.
    $db->exec('SAVEPOINT p0_personal_work');
    $task=$db->prepare("INSERT INTO tn_lead_activities(lead_id,user_id,activity_type,title,due_at,completed_at,cancelled_at) VALUES (?,?,'task',?,DATE_ADD(NOW(),INTERVAL 1 DAY),?,?)");
    $task->execute([$leadId,null,'P0 own lead',null,null]);
    $task->execute([$leadId,$other,'P0 delegated lead',null,null]);
    $task->execute([$leadId,$owner,'P0 completed lead','2026-12-04 00:00:00',null]);
    $task->execute([$leadId,$owner,'P0 cancelled lead',null,'2026-12-04 00:00:00']);
    $dealTask=$db->prepare("INSERT INTO tn_client_case_activities(organization_id,client_case_id,user_id,activity_type,title,due_at) VALUES (?,?,?,'task',?,NOW())");
    $dealTask->execute([$org,$ownedId,null,'P0 own deal']);
    $dealTask->execute([$org,$otherId,$other,'P0 other deal']);
    $personal=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesScheduledActivityRepository($db);
    $mine=$personal->assignedOpen($org,$owner);
    $check(array_column($mine,'title')===['P0 own deal','P0 own lead'],'My Work owner or ordering incorrect; closed or delegated activities leaked.');
    $theirs=$personal->assignedOpen($org,$other);
    $check(array_column($theirs,'title')===['P0 other deal','P0 delegated lead'],'My Work delegated/other activity projection incorrect.');
    $reject(fn()=>$personal->assignedOpen('foreign-'.$token,$owner));
    $db->exec('ROLLBACK TO SAVEPOINT p0_personal_work');
    $db->exec('RELEASE SAVEPOINT p0_personal_work');
    echo "P0 My Work personal native activities and tenant isolation PASS.\n";
    $db->prepare('UPDATE tn_leads SET created_at=?,client_case_id=? WHERE organization_id=? AND id=?')->execute(['2026-12-05',$ownedId,$org,$leadId]);
    $cohort=$analyticsCall('conversion',$range);
    $check($cohort['lead_count']===1&&$cohort['linked_count']===1&&$cohort['link_without_event_count']===1&&$cohort['event_confirmed_count']===0&&$cohort['conversion_percent']==='100.00','Lead cohort/link evidence mismatch.');
    // Native projection fixtures: historical owner at entry and COMPLETE duration only.
    $db->prepare("INSERT INTO sales_deal_owner_history(id,organization_id,deal_id,owner_user_id,assigned_at,unassigned_at,history_quality) VALUES (?,?,?,?,?,?,'COMPLETE')")->execute(['fixture-owner-'.$token,$org,(string)$ownedId,$owner,'2026-12-02','2026-12-20']);
    $stageInsert=$db->prepare('INSERT INTO sales_deal_stage_history(id,organization_id,deal_id,pipeline_id,from_stage_id,to_stage_id,to_stage_code,entered_at,left_at,duration_seconds,history_quality) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $stageInsert->execute(['fixture-stage-a-'.$token,$org,(string)$ownedId,$pid,null,$stage,'FIXTURE','2026-12-03','2026-12-04',86400,'COMPLETE']);
    $stageInsert->execute(['fixture-stage-b-'.$token,$org,(string)$ownedId,$pid,null,$stage,'FIXTURE','2026-12-05','2026-12-06',86400,'PARTIAL']);
    $history=$analyticsCall('stages',$range+['pipeline_id'=>$pid]);
    $check(count($history['items'])===1&&$history['items'][0]['entry_count']===2&&$history['items'][0]['distinct_deal_count']===1&&$history['items'][0]['complete_count']===1&&$history['items'][0]['partial_count']===1&&$history['items'][0]['duration_count']===1&&$history['items'][0]['average_duration_seconds']==='86400.00','Stage history quality/duration mismatch.');
    $check(!str_contains(json_encode([$cohort,$history],JSON_THROW_ON_ERROR),'Private'),'Analytics leaked PII.');
    // P4: actual direct Gateway authorization, not only declared scope metadata.
    $check($page('sales.deal.state.read',['deal_id'=>$ownedId])['found'],'Own deal denied.');
    $reject(fn()=>$page('sales.deal.state.read',['deal_id'=>$otherId]));
    $check($page('sales.inbound.request.read',['lead_id'=>$leadId])['found'],'Own lead denied.');
    $reject(fn()=>$page('sales.inbound.request.read',['lead_id'=>$lead]));
    $db->prepare('UPDATE tn_leads SET client_case_id=? WHERE organization_id=? AND id=?')->execute([$otherId,$org,$leadId]);
    $reject(fn()=>$page('sales.inbound.request.read',['lead_id'=>$leadId]));
    $db->prepare('UPDATE tn_leads SET client_case_id=? WHERE organization_id=? AND id=?')->execute([$ownedId,$org,$leadId]);
    // Director read capability is live and revocable.
    $db->prepare('INSERT INTO sales_user_capabilities(organization_id,user_id,capability,status,granted_by,created_at,updated_at) VALUES (?,?, "sales.director.view","ACTIVE",?,NOW(6),NOW(6))')->execute([$org,$owner,(string)$owner]);
    $check($page('sales.deal.state.read',['deal_id'=>$otherId])['found'],'Director deal read denied.');
    $db->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=? AND capability="sales.director.view"')->execute([$org,$owner]);
    $reject(fn()=>$page('sales.deal.state.read',['deal_id'=>$otherId]));
    // P4: HTTP boundary checks execute before legacy controller methods.
    $tenantProvider=new class($manager) implements \Kernel\Tenant\Contract\TenantContextProviderInterface {
        public function __construct(private \Kernel\Tenant\Model\TenantContext $tenant){}
        public function current():?\Kernel\Tenant\Model\TenantContext{return $this->tenant;}
    };
    $subscriber=new \App\Security\SalesWorkspaceAccessSubscriber($tenantProvider,$active,$entityScope,new MysqlSalesAccessControl($db));
    $kernel=new class implements \Symfony\Component\HttpKernel\HttpKernelInterface {
        public function handle(\Symfony\Component\HttpFoundation\Request $request,int $type=self::MAIN_REQUEST,bool $catch=true):\Symfony\Component\HttpFoundation\Response {
            return new \Symfony\Component\HttpFoundation\Response();
        }
    };
    $readController=(new ReflectionClass(\App\Http\Api\V1\Controller\SalesReadController::class))->newInstanceWithoutConstructor();
    $request=\Symfony\Component\HttpFoundation\Request::create('/api/v1/sales/opportunities');
    $subscriber->authorize(new \Symfony\Component\HttpKernel\Event\ControllerEvent($kernel,[$readController,'opportunities'],$request,\Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST));
    $check((int)$request->query->get('owner_id')===$owner,'HTTP list missing authorized owner predicate.');
    $httpDenied=static function(callable $call,int $status):void {
        try{$call();}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){
            if($e->getStatusCode()===$status)return;
            throw new RuntimeException('Unexpected authorization status: '.$e->getStatusCode());
        }
        throw new RuntimeException('HTTP authorization bypass.');
    };
    $request=\Symfony\Component\HttpFoundation\Request::create('/api/v1/sales/opportunities/'.$otherId);
    $request->attributes->set('id',(string)$otherId);
    $httpDenied(fn()=>$subscriber->authorize(new \Symfony\Component\HttpKernel\Event\ControllerEvent($kernel,[$readController,'opportunity'],$request,\Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST)),404);
    $request=\Symfony\Component\HttpFoundation\Request::create('/api/v1/sales/opportunities?scope=tenant');
    $httpDenied(fn()=>$subscriber->authorize(new \Symfony\Component\HttpKernel\Event\ControllerEvent($kernel,[$readController,'opportunities'],$request,\Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST)),403);
    $directorController=(new ReflectionClass(\App\Web\Sales\SalesDirectorController::class))->newInstanceWithoutConstructor();
    $request=\Symfony\Component\HttpFoundation\Request::create('/sales/director');
    $httpDenied(fn()=>$subscriber->authorize(new \Symfony\Component\HttpKernel\Event\ControllerEvent($kernel,[$directorController,'index'],$request,\Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST)),403);
    // Current-stage aging uses the matching native history entry, not case creation time.
    $operational=new MysqlSalesWorkspaceOperationalReadModel($db,$read);
    $check($operational->deal($org,$ownedId)['days_in_stage']===null,'Unknown stage age was fabricated.');
    $entered=(string)$db->query('SELECT DATE_SUB(NOW(),INTERVAL 5 DAY)')->fetchColumn();
    $stageInsert->execute(['fixture-open-'.$token,$org,(string)$ownedId,$pid,null,$stage,'FIXTURE',$entered,null,null,'COMPLETE']);
    $age=$operational->deal($org,$ownedId);
    $check($age['days_in_stage']!==null&&$age['days_in_stage']>=4&&!$age['stage_age_estimated'],'Complete current stage age missing.');
    $cards=$operational->deals($org,['q'=>$age['public_id'],'owner_id'=>$owner,'limit'=>10]);
    $card=array_values(array_filter($cards,static fn(array $row):bool=>(int)$row['id']===$ownedId));
    $check(count($card)===1&&$card[0]['days_in_stage']!==null&&(int)$card[0]['days_in_stage']>=4,'Pipeline aging projection diverged.');
    $db->prepare('DELETE FROM sales_deal_stage_history WHERE organization_id=? AND id=?')->execute([$org,'fixture-open-'.$token]);
    // Director display consumes exact canonical facts, including values beyond float precision.
    $director=(new \App\Web\Sales\SalesDirectorPresenter())->present(['canonical'=>[
        'summary'=>['money_by_currency'=>[['currency'=>'USD','pipeline_value'=>'9007199254740993.01','weighted_value'=>'1256.26']]],
        'outcomes'=>['win_rate_percent'=>'50.00','booked_by_currency'=>[['currency'=>'USD','booked_value'=>'999.99']]],
        'forecast'=>['buckets'=>[['bucket'=>'in_period','money_by_currency'=>[['currency'=>'USD','pipeline_value'=>'2512.51','weighted_value'=>'1256.26']]]]],
        'conversion'=>$cohort,'stages'=>$history,
    ]],30,30,$pid);
    $moneyRow=$director->executiveGrid->page->rows[0];
    $check($moneyRow['pipeline']==='9 007 199 254 740 993.01 USD'&&$moneyRow['booked']==='999.99 USD'&&$moneyRow['forecast']==='2 512.51 USD','Director exact decimal presentation failed.');
    // Compound projections must scope the population before LIMIT and aggregation.
    $caseFactory=new \Domains\Sales\Infrastructure\ReadModel\MySql\MysqlClientCaseReadModelFactory(
        $db,new \Domains\Property\Infrastructure\ReadModel\MySql\MysqlPropertyReferencePort($db));
    $ownCases=$caseFactory->forOwner($org,$owner);
    $check($ownCases->stats()['all']===254,'Client Case stats widened or truncated.');
    $check($ownCases->case($otherId)===null&&$ownCases->case($ownedId)!==null,'Client Case detail scope failed.');
    $check(!in_array($otherId,array_map('intval',array_column($ownCases->openCaseOptions(),'id')),true),'Foreign link target leaked.');
    $db->prepare('UPDATE tn_leads SET client_case_id=? WHERE organization_id=? AND id=?')->execute([$otherId,$org,$leadId]);
    $check(!in_array($leadId,array_map('intval',array_column($ownCases->inboundInbox([]),'id')),true),'Cross-owner linked lead exposed.');
    $inboxStats=$ownCases->inboundInboxStats();
    $check(array_sum($inboxStats['status'])===$inboxStats['total']&&array_sum($inboxStats['intent'])===$inboxStats['total'],'Inbox statistics have different populations.');
    $db->prepare('UPDATE tn_leads SET client_case_id=? WHERE organization_id=? AND id=?')->execute([$ownedId,$org,$leadId]);
    $db->prepare('UPDATE tn_client_cases SET next_contact_at=NOW()-INTERVAL 2 DAY WHERE organization_id=? AND id=?')->execute([$org,$otherId]);
    $db->prepare('UPDATE tn_client_cases SET next_contact_at=NOW()-INTERVAL 1 DAY WHERE organization_id=? AND id=?')->execute([$org,$ownedId]);
    $teamScope=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesTeamScope($db,$scope,new MysqlSalesAccessControl($db));
    $check($teamScope->ledMembers($org,$owner)===[$owner],'Disabled team still authorized Today.');
    $db->prepare('UPDATE sales_teams SET status="ACTIVE" WHERE organization_id=? AND id=?')->execute([$org,$teamId]);
    $members=$teamScope->ledMembers($org,$owner);
    $check(in_array($other,$members,true),'Active team member missing.');
    $selfToday=$read->todayForOwners($org,[$owner]);$teamToday=$read->todayForOwners($org,$members);
    $check(!in_array($otherId,array_map('intval',array_column($selfToday['overdue'],'id')),true),'Foreign Today item leaked.');
    $check(in_array($otherId,array_map('intval',array_column($teamToday['overdue'],'id')),true),'Team Today missing authorized item.');
    foreach($read->todayForOwners($org,[]) as $section)$check($section===[],'Empty Today population widened.');
    $db->prepare('UPDATE sales_teams SET status="DISABLED" WHERE organization_id=? AND id=?')->execute([$org,$teamId]);
    // P4 atomic legacy facade: real native factory, same PDO and transaction.
    $nativeFactory=new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesWriteServiceFactory(
        $db,new \Domains\Property\Infrastructure\ReadModel\MySql\MysqlPropertyReferencePort($db),
        new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesAssignmentAuthority($db));
    $guardedFactory=new \Domains\Sales\Application\Service\GuardedSalesWriteServiceFactory($nativeFactory,$guard,$authority);
    $writes=$guardedFactory->forOrganization($org);
    $grant=$db->prepare('INSERT INTO sales_user_capabilities(organization_id,user_id,capability,status,granted_by,created_at,updated_at) VALUES (?,?,?,"ACTIVE",?,NOW(6),NOW(6))');
    $grant->execute([$org,$owner,'sales.workspace.use',(string)$owner]);
    // S5A O1/O2: manual channel, exact snapshots, native receipts and no financial assertion.
    $orderInput=['currency'=>'EUR','lines'=>[['sku'=>'LAMP-1','title'=>'Lamp','quantity'=>3,'unit_price'=>'301.01']],
        'discount'=>'3.03','tax'=>'10.00','shipping'=>'20.00','total'=>'930.00','attribution'=>['utm_campaign'=>'test-campaign']];
    $createOrder=static fn(array $input,string $key)=>$gateway->invoke($manager,'sales.order.create',$input,'human_api',$key,'order-test');
    $createdOrder=$createOrder($orderInput,'order-'.$token);
    $orderId=$createdOrder['order']['order_id'];
    $check(!$createdOrder['replayed']&&$createdOrder['order']['subtotal']==='903.03'&&$createdOrder['order']['total']==='930.00'&&$createdOrder['order']['status']==='placed'&&$createdOrder['order']['deal_id']===null,'Native order terms failed.');
    $check($createOrder($orderInput,'order-'.$token)['order']['order_id']===$orderId&&$createOrder($orderInput,'order-'.$token)['replayed'],'Order receipt replay duplicated order.');
    $reject(fn()=>$createOrder([...$orderInput,'total'=>'931.00'],'bad-total-'.$token));
    $reject(fn()=>$createOrder([...$orderInput,'attribution'=>['utm_campaign'=>'changed']],'order-'.$token));
    $reject(fn()=>$createOrder([...$orderInput,'owner_id'=>$other],'foreign-owner-'.$token));
    $reject(fn()=>$createOrder([...$orderInput,'deal_id'=>$otherId],'foreign-deal-'.$token));
    $reject(fn()=>$createOrder([...$orderInput,'lines'=>[[...$orderInput['lines'][0],'product_id'=>'missing','variant_id'=>'missing']]],'missing-product-'.$token));
    $readOrder=static fn($who)=>$gateway->invoke($who,'sales.order.read',['order_id'=>$orderId],'trusted_read','','order-test');
    $check($readOrder($manager)['order']===$createdOrder['order'],'Order readback differs.');
    $reject(fn()=>$readOrder($actor($org,$other)));
    $reject(fn()=>$readOrder($actor('foreign-'.$token,$owner)));
    $listOrders=static fn($who,array $input)=>$gateway->invoke($who,'sales.order.list',$input,'trusted_read','','order-list-test');
    $ownPage=$listOrders($manager,['scope'=>'auto','q'=>$orderId,'limit'=>1]);
    $check($ownPage['scope']==='self'&&array_column($ownPage['items'],'order_id')===[$orderId]&&!$ownPage['has_more']
        &&$ownPage['items'][0]['total']==='930.00','Native scoped order list missing.');
    $check($listOrders($manager,['scope'=>'self','q'=>$orderId,'offset'=>1])['items']===[],'Order offset ignored.');
    $check($listOrders($actor($org,$other),['scope'=>'auto','q'=>$orderId])['items']===[],'Order list disclosed another owner.');
    $reject(fn()=>$listOrders($manager,['scope'=>'tenant']));
    $reject(fn()=>$listOrders($manager,['scope'=>'owner','owner_id'=>$other]));
    $db->prepare('UPDATE sales_teams SET status="ACTIVE" WHERE organization_id=? AND id=?')->execute([$org,$teamId]);
    $check($listOrders($manager,['scope'=>'auto','q'=>$orderId])['scope']==='team','Active team population missing.');
    $db->prepare('UPDATE sales_teams SET status="DISABLED" WHERE organization_id=? AND id=?')->execute([$org,$teamId]);
    $check($listOrders($manager,['scope'=>'auto','q'=>$orderId])['scope']==='self','Revoked team scope persisted.');
    $reject(fn()=>$listOrders($actor('foreign-'.$token,$owner),['scope'=>'auto','q'=>$orderId]));
    $grant->execute([$org,$owner,'sales.director.view',(string)$owner]);
    $directorPage=$listOrders($manager,['scope'=>'auto','q'=>$orderId]);
    $check($directorPage['scope']==='tenant'&&array_column($directorPage['items'],'order_id')===[$orderId],'Director scope not honored.');
    $db->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=? AND capability="sales.director.view"')->execute([$org,$owner]);
    $reject(fn()=>$gateway->invoke($manager,'sales.order.create',$orderInput,'trusted_read','no-write-'.$token,'order-test'));
    $q=$db->prepare('SELECT payload FROM sales_order_evidence WHERE organization_id=? AND order_id=?');$q->execute([$org,$orderId]);$events=$q->fetchAll(PDO::FETCH_COLUMN);
    $fact=json_decode($events[0],true,512,JSON_THROW_ON_ERROR);
    $check(json_decode(json_encode($orderRepo->placement($org,$orderId),JSON_THROW_ON_ERROR),true)===$fact&&$orderRepo->placement('foreign-'.$token,$orderId)===null,'Cross-domain placement evidence scope failed.');
    $check(count($events)===1&&$fact['event_type']==='sales.commerce.order.placed'&&$fact['realized_revenue']===null&&$fact['financial_evidence_reference']===null&&$fact['attribution_status']==='unresolved'&&$fact['attribution_observations']['utm_campaign']==='test-campaign','Placement fabricated attribution or financial fact.');
    $sourceInput=['channel'=>'shopify','connection_id'=>$conn,'external_order_id'=>'gid://shopify/Order/12345'];
    $runSource=static fn(array $input,string $key)=>$gateway->invoke($manager,'sales.order.source.reconcile',$input,'human_api',$key,'source-test');
    $reject(fn()=>$runSource($sourceInput,'denied-'.$token));
    $check($http->reads===0,'Unauthorized source operator contacted provider.');
    $grant->execute([$org,$owner,'sales.admin.integrations.manage',(string)$owner]);
    $readSource=static fn(string $cap,array $input)=>$gateway->invoke($manager,$cap,$input,'trusted_read','','source-test');
    $page=$readSource('sales.order.source.page.read',['channel'=>'shopify','connection_id'=>$conn]);
    $check($page===['order_ids'=>['gid://shopify/Order/12345'],'next_cursor'=>null,'historical_access'=>'provider_limited'],'Shopify backfill page mismatch.');
    $delivery='delivery-'.$token;$raw='{"id":12345,"email":"must-not-store@example.test"}';
    $signature=base64_encode(hash_hmac('sha256',$raw,'order-fixture-secret',true));
    $gid=\Domains\ProductManagement\Infrastructure\Shopify\ShopifyOrderWebhookEvidence::extractVerified($raw,$signature,'order-fixture-secret','orders/paid');
    $check($shopStore->recordVerifiedDelivery($org,$conn,$delivery,'orders/paid',$raw,$gid),'Verified webhook missing.');
    $pendingInput=['channel'=>'shopify','connection_id'=>$conn];
    $check(count($readSource('sales.order.source.pending.read',$pendingInput)['deliveries'])===1,'Verified pointer not visible.');
    $import=$runSource([...$sourceInput,'delivery_id'=>$delivery],'import-'.$token);
    $externalOrderId=$import['order_id'];$externalOrder=$orderService->read($org,$owner,$externalOrderId)['order'];
    $check($import['outcome']==='imported'&&$externalOrder['channel']==='shopify'&&$externalOrder['total']==='120.00'&&$externalOrder['tax_included']===true&&$externalOrder['status']==='placed'&&$externalOrder['revision']===1,'Tax inclusive Shopify order failed.');
    $check($orderRepo->placement($org,$externalOrderId)['realized_revenue']===null&&$orderRepo->placement($org,$externalOrderId)['provenance']==='shopify_admin_read','External paid status treated as Finance evidence.');
    $check($readSource('sales.order.source.pending.read',$pendingInput)['deliveries']===[],'Successful pointer acknowledgement failed.');
    $reads=$http->reads;
    $replay=$runSource([...$sourceInput,'delivery_id'=>$delivery],'import-'.$token);
    $check($replay['replayed']&&$replay['order_id']===$externalOrderId&&$http->reads===$reads,'Provider request replay was not idempotent.');
    $reject(fn()=>$runSource([...$sourceInput,'external_order_id'=>'gid://shopify/Order/12346','delivery_id'=>$delivery],'import-'.$token));
    $same=$runSource($sourceInput,'same-'.$token);
    $check($same['outcome']==='unchanged'&&$same['order_id']===$externalOrderId,'Source identity duplicated across keys.');
    $check($orderRepo->journey($org,$externalOrderId)===null,'Unready journey accepted.');
    $http->journeyReady=true;$http->historyDenied=true;
    $partialJourney=$runSource($sourceInput,'journey-history-denied-'.$token);
    $check($partialJourney['outcome']==='unchanged'&&$orderRepo->journey($org,$externalOrderId)['state']==='observed'
        &&$orderRepo->touchHistory($org,$externalOrderId)===null,'Optional protected history blocked native order or last visit.');
    $http->historyDenied=false;
    $late=$runSource($sourceInput,'journey-ready-'.$token);
    $j=$orderRepo->journey($org,$externalOrderId);
    $check($late['outcome']==='unchanged'&&$j['state']==='observed'&&$j['utm_campaign']===$http->journeyCampaign
        &&$orderRepo->journey('foreign-'.$token,$externalOrderId)===null,'Delayed ready journey or tenant fence failed.');
    $history=$orderRepo->touchHistory($org,$externalOrderId);
    $check($history['state']==='observed'&&count($history['touches'])===2&&$history['touches'][0]['tags']===null&&$history['touches'][1]['tags']['utm_campaign']===$http->journeyCampaign,'Complete Shopify moments not recorded or unknown contact lost.');
    $runSource($sourceInput,'journey-repeat-'.$token);
    $check($orderRepo->touchHistory($org,$externalOrderId)===$history,'History replay changed evidence.');
    $check($orderRepo->journey($org,$externalOrderId)===$j,'Journey duplicate changed evidence.');
    // M4: complete 101-touch read with stable endpoints/count across two full traversals.
    $db->exec('SAVEPOINT m4_paged_history');
    try{
    $http->historyPaged=true;$http->historyPages=0;
    $pagedInput=[...$sourceInput,'external_order_id'=>'gid://shopify/Order/12340'];
    $paged=$runSource($pagedInput,'journey-paged-'.$token);
    $pagedHistory=$orderRepo->touchHistory($org,$paged['order_id']);
    $check($paged['outcome']==='imported'&&$pagedHistory['state']==='observed'&&count($pagedHistory['touches'])===101&&$http->historyPages===4,'Stable multi-page Shopify history not recorded.');
    $http->historyDuplicate=true;$http->historyPages=0;
    $duplicateHistory=$runSource([...$sourceInput,'external_order_id'=>'gid://shopify/Order/12341'],'journey-page-duplicate-'.$token);
    $check($duplicateHistory['outcome']==='imported'&&$orderRepo->journey($org,$duplicateHistory['order_id'])['state']==='observed'
        &&$orderRepo->touchHistory($org,$duplicateHistory['order_id'])===null,'Repeated history node admitted or blocked commercial import.');
    $http->historyDuplicate=false;$http->historyUnstable=true;$http->historyPages=0;
    $unstableHistory=$runSource([...$sourceInput,'external_order_id'=>'gid://shopify/Order/12342'],'journey-page-drift-'.$token);
    $check($unstableHistory['outcome']==='imported'&&$orderRepo->touchHistory($org,$unstableHistory['order_id'])===null,'Changed second-pass history treated as complete.');
    $http->historyPaged=false;$http->historyUnstable=false;
    echo "M4 stable 101-visit Shopify history, duplicate and two-pass drift fences PASS.\n";
    }finally{$db->exec('ROLLBACK TO SAVEPOINT m4_paged_history');$db->exec('RELEASE SAVEPOINT m4_paged_history');}
    $http->journeyCampaign='mkpl-bbbbbbbbbbbbbbbbbbbbbbbb';
    $runSource($sourceInput,'journey-conflict-'.$token);
    $check($orderRepo->journey($org,$externalOrderId)===['state'=>'conflict'],'Conflicting journey silently reassigned.');
    $check($orderRepo->touchHistory($org,$externalOrderId)===['state'=>'conflict'],'Conflicting complete history silently reassigned.');
    $http->journeyDenied=true;$http->historyDenied=true;
    $check($runSource($sourceInput,'journey-both-denied-'.$token)['outcome']==='unchanged','Optional protected customer data blocked native commercial reconciliation.');
    $http->journeyDenied=false;$http->historyDenied=false;$http->journeyReady=false;
    $check($orderRepo->placement($org,$externalOrderId)['realized_revenue']===null,'Journey implied financial revenue.');
    echo "Sales O5 Shopify delayed journey, independent order revision, tenant, replay and conflict PASS.\n";
    $http->financial='REFUNDED';$http->current='0.00';$http->updated='2026-11-24T11:00:00Z';
    $observed=$runSource($sourceInput,'newer-'.$token);
    $check($observed['outcome']==='observed'&&$orderService->read($org,$owner,$externalOrderId)['order']===$externalOrder,'Provider update overwrote canonical terms.');
    $http->updated='2026-11-24T10:00:00Z';$http->financial='PAID';$http->current='120.00';
    $check($runSource($sourceInput,'older-'.$token)['outcome']==='stale','Out-of-order provider revision not fenced.');
    $http->updated='2026-11-24T11:00:00Z';
    $check($runSource($sourceInput,'conflict-'.$token)['outcome']==='conflict','Same revision conflicting provider snapshot accepted.');
    $http->updated='2026-11-24T12:00:00Z';$http->unmapped=true;
    $newInput=[...$sourceInput,'external_order_id'=>'gid://shopify/Order/12346'];
    $blocked=$runSource($newInput,'blocked-'.$token);
    $check($blocked['outcome']==='blocked'&&$blocked['order_id']===null,'Unmapped order silently imported.');
    $shopStore->map($org,$conn,'variant','gid://shopify/ProductVariant/99',str_repeat('c',32));
    $check($runSource($newInput,'retry-'.$token)['outcome']==='imported','Mapping repair did not permit new supervised import.');
    $http->unmapped=false;
    $http->fail=true;
    $db->exec('SAVEPOINT order_provider_failure');
    try {$reject(fn()=>$runSource($sourceInput,'outage-'.$token));}
    finally {$db->exec('ROLLBACK TO SAVEPOINT order_provider_failure');$db->exec('RELEASE SAVEPOINT order_provider_failure');}
    $http->fail=false;
    $check($runSource($sourceInput,'outage-'.$token)['outcome']==='observed','Failed provider call consumed retry receipt.');
    $reject(fn()=>$runSource([...$sourceInput,'connection_id'=>str_repeat('e',32)],'foreign-shop-'.$token));
    $reject(fn()=>$gateway->invoke($manager,'sales.order.source.reconcile',$sourceInput,'trusted_read','automated-'.$token,'source-test'));
    echo "Sales O2 Shopify HMAC pointer, mock GraphQL, exact placement, replay and revision reconciliation PASS.\n";
    // Complete line pages and verify consistent provider revision before placement.
    $http->multi=true;
    $multiInput=[...$sourceInput,'external_order_id'=>'gid://shopify/Order/12347'];
    $http->revisionShift=true;$db->exec('SAVEPOINT order_line_revision');
    try{
        try{$runSource($multiInput,'multi-'.$token);throw new RuntimeException('Changed provider line revision accepted.');}
        catch(\Kernel\Execution\ExecutionFailureException $e){$check($e->failureKind()->retryable(),'Pagination change not retryable.');}
    }finally{$db->exec('ROLLBACK TO SAVEPOINT order_line_revision');$db->exec('RELEASE SAVEPOINT order_line_revision');}
    $http->revisionShift=false;
    $multi=$runSource($multiInput,'multi-'.$token);
    $check($multi['outcome']==='imported'&&count($orderService->read($org,$owner,$multi['order_id'])['order']['lines'])===2,'Complete Shopify line pagination failed.');
    $http->multi=false;

    // Use real queue persistence, admitted task records and registered handler.
    // The enclosing rollback fixture cannot use QueueWorker::claim (it opens a physical transaction);
    // explicitly claim each fixture row, then exercise the real handler and queue receipts.
    $http->pageMode=true;
    $startInput=['channel'=>'shopify','connection_id'=>$conn,'mode'=>'backfill'];
    $startSync=static fn($input,$key)=>$gateway->invoke($manager,'sales.order.source.sync.start',$input,'human_api',$key,'sync-'.$token);
    $start=$startSync($startInput,'sync-start-'.$token);
    $runId=$start['run_id'];
    $check($startSync($startInput,'sync-start-'.$token)['run_id']===$runId,'Sync start replay duplicated run.');
    $reject(fn()=>$startSync([...$startInput,'mode'=>'webhooks'],'sync-start-'.$token));
    $syncStatus=static fn($id)=>$gateway->invoke($manager,'sales.order.source.sync.status.read',['run_id'=>$id],'trusted_read','','sync-status');
    $claimTask=static function(string $runId,string $kind,int $attempt=1)use($db,$org,$check):\Kernel\Queue\Job{
        $q=$db->prepare("SELECT j.* FROM cos_jobs j JOIN sales_order_sync_tasks t ON t.organization_id=j.organization_id AND t.job_id=j.id WHERE t.organization_id=? AND t.run_id=? AND t.kind=? AND t.state='pending' AND j.status IN ('PENDING','FAILED') ORDER BY j.created_at,j.id LIMIT 1");
        $q->execute([$org,$runId,$kind]);$j=$q->fetch(PDO::FETCH_ASSOC);$check(is_array($j),'Missing admitted fixture job.');
        $db->prepare("UPDATE cos_jobs SET status='RUNNING',attempts=?,locked_by='order-fixture-worker',locked_at=NOW(6) WHERE organization_id=? AND id=?")->execute([$attempt,$org,$j['id']]);
        return new \Kernel\Queue\Job($j['id'],$org,$j['type'],json_decode($j['payload'],true,512,JSON_THROW_ON_ERROR),$attempt,(int)$j['max_attempts'],(int)$j['timeout_seconds'],$j['correlation_id'],$j['idempotency_key'],'order-fixture-worker');
    };
    $profile=['organization_id'=>$org,'actor_id'=>$owner,'connection_id'=>$conn,'mode'=>'webhooks','interval_minutes'=>15];
    $periodic=new \App\Application\Sales\Service\PeriodicSalesOrderSync($db,$guard,$sync,json_encode([$profile],JSON_THROW_ON_ERROR));
    $tick=new DateTimeImmutable('2026-11-26T12:00:00Z');
    $check($periodic->run('foreign-'.$token,$tick)===[],'Periodic profile leaked outside tenant filter.');
    $deferred=$periodic->run($org,$tick);
    $check($deferred[0]['state']==='deferred'&&$deferred[0]['run_id']===$runId,'Periodic sync overlapped pending batch.');
    $check($periodic::slotKey($profile,$tick)===$periodic::slotKey($profile,$tick->modify('+5 minutes'))&&$periodic::slotKey($profile,$tick)!==$periodic::slotKey($profile,$tick->modify('+15 minutes')),'Periodic slot identity incorrect.');
    $reject(fn()=>$periodic::parseProfiles(json_encode([$profile,$profile],JSON_THROW_ON_ERROR)));

    $firstPage=$claimTask($runId,'page');
    $syncHandler->handle($firstPage);
    $checkpoint=$syncStatus($runId);
    $check($checkpoint['pages']===1&&$checkpoint['checkpoint']==='page-2'&&$checkpoint['counts']['orders_pending']===1&&$checkpoint['counts']['discovery_pending']===1,'Backfill page/checkpoint/child transaction mismatch.');
    $reads=$http->reads;$syncHandler->handle($firstPage);$check($http->reads===$reads,'Commit-before-ack replay queried provider.');
    $syncQueue->complete($firstPage);
    $secondPage=$claimTask($runId,'page');$syncHandler->handle($secondPage);$syncQueue->complete($secondPage);
    $checkpoint=$syncStatus($runId);
    $check($checkpoint['pages']===2&&$checkpoint['discovery_state']==='complete'&&$checkpoint['historical_access']==='provider_limited'&&$checkpoint['counts']['orders_pending']===2,'Backfill final checkpoint mismatch.');
    $failed=$claimTask($runId,'order',5);$http->temporaryFailure=true;
    $db->exec('SAVEPOINT order_job_failure');
    try{
        try{$syncHandler->handle($failed);throw new RuntimeException('Provider outage job succeeded.');}
        catch(\Domains\ProductManagement\Infrastructure\Shopify\ShopifyTransientReadFailure $e){$check($e->failureKind()->retryable(),'Provider 503 must remain retryable.');}
    }finally{$db->exec('ROLLBACK TO SAVEPOINT order_job_failure');$db->exec('RELEASE SAVEPOINT order_job_failure');}
    $syncQueue->failWithRetryPolicy($failed,'fixture transient outage',true);
    $dead=$syncStatus($runId);$deadTasks=array_values(array_filter($dead['tasks'],fn($t)=>$t['job_id']===$failed->id));
    $check($deadTasks[0]['queue_status']==='dead'&&$deadTasks[0]['state']==='pending','Kernel Dead Letter lost pending business task.');
    $check($syncQueue->replayDead($org,$failed->id)===1,'Kernel dead replay failed.');
    $http->temporaryFailure=false;
    $job=$claimTask($runId,'order');$syncHandler->handle($job);$syncQueue->complete($job);
    $job=$claimTask($runId,'order');$syncHandler->handle($job);$syncQueue->complete($job);
    $check($syncStatus($runId)['counts']['orders_done']===2,'Backfill orders not reconciled after replay.');
    $scheduled=$periodic->run($org,$tick);
    $check($scheduled[0]['state']==='admitted','Periodic batch not admitted after prior completion.');
    $scheduledRun=$scheduled[0]['run_id'];
    $check($periodic->run($org,$tick)[0]['run_id']===$scheduledRun,'Periodic duplicate slot changed run identity.');
    $pageJob=$claimTask($scheduledRun,'page');$syncHandler->handle($pageJob);$syncQueue->complete($pageJob);
    $check($syncStatus($scheduledRun)['discovery_state']==='complete','Periodic batch did not reach native checkpoint.');
    echo "Sales R2 periodic sync tenant filter, slot idempotency and native queue checkpoint PASS.\n";
    $http->pageMode=false;
    $rawSync='{"id":12350}';$sigSync=base64_encode(hash_hmac('sha256',$rawSync,'order-fixture-secret',true));
    $gidSync=\Domains\ProductManagement\Infrastructure\Shopify\ShopifyOrderWebhookEvidence::extractVerified($rawSync,$sigSync,'order-fixture-secret','orders/create');
    $shopStore->recordVerifiedDelivery($org,$conn,'sync-delivery-'.$token,'orders/create',$rawSync,$gidSync);
    $webhookRun=$startSync([...$startInput,'mode'=>'webhooks'],'sync-webhook-'.$token)['run_id'];
    $job=$claimTask($webhookRun,'page');$syncHandler->handle($job);$syncQueue->complete($job);
    $job=$claimTask($webhookRun,'order');$syncHandler->handle($job);$syncQueue->complete($job);
    $check($syncStatus($webhookRun)['counts']['orders_done']===1&&$source->pending($org,'shopify',$conn)===[],'Verified webhook batch did not reconcile.');
    try{
        $syncHandler->handle(new \Kernel\Queue\Job(str_repeat('f',32),$org,\Domains\Sales\Application\Service\SalesOrderSyncService::JOB,[],1,5,60,'forged'));
        throw new RuntimeException('Forged job admitted.');
    }catch(\Kernel\Execution\ExecutionFailureException $e){$check(!$e->failureKind()->retryable(),'Forged job retryable.');}
    $reject(fn()=>$gateway->invoke($manager,'sales.order.source.sync.start',$startInput,'trusted_read','auto-sync-'.$token,'sync-status'));
    echo "Sales O2 bounded pagination, atomic backfill checkpoint, Kernel job admission, Dead Letter and replay PASS.\n";
    // O3: real canonical Product stock, E5 reservation table, Sales state and durable ledger.
    $products=new \Domains\ProductManagement\Application\Service\ProductManagementService($productStore);
    $product=$products->createProduct($org,['name'=>'Lifecycle stock','sku'=>'O3-'.strtoupper($token),'type'=>'stock'],'o3-product-'.$token,(string)$owner,'o3');
    $serviceProduct=$products->createProduct($org,['name'=>'Lifecycle service','sku'=>'O3-S-'.strtoupper($token),'type'=>'service'],'o3-service-'.$token,(string)$owner,'o3');
    foreach([$product,$serviceProduct] as $p)$db->prepare("UPDATE pm_products SET status='active' WHERE organization_id=? AND product_id=?")->execute([$org,$p['product_id']]);
    $locations=[];
    foreach(['A','B'] as $suffix)$locations[]=$products->createLocation($org,'O3-'.$suffix.'-'.strtoupper($token),'Order test warehouse','o3-location-'.$suffix.'-'.$token,(string)$owner,'o3')['location_id'];
    sort($locations,SORT_STRING);[$locA,$locB]=$locations;
    $variant=$product['variant_id'];
    foreach([[$locA,'10'],[$locB,'3']] as [$loc,$qty])$products->recordMovement($org,$variant,$loc,$qty,'receipt','manual:o3-opening','o3-opening-'.$loc,(string)$owner,'o3');
    $line=static fn($p,$qty)=>['sku'=>$p['sku'],'title'=>'Order item','product_id'=>$p['product_id'],'variant_id'=>$p['variant_id'],'quantity'=>$qty,'unit_price'=>'10.00'];
    $one=$createOrder(['currency'=>'EUR','lines'=>[$line($product,8),$line($serviceProduct,1)],'total'=>'90.00'],'o3-order-one-'.$token)['order']['order_id'];
    $two=$createOrder(['currency'=>'EUR','lines'=>[$line($product,6)],'total'=>'60.00'],'o3-order-two-'.$token)['order']['order_id'];
    $life=static fn(string $op,string $id,int $rev,string $suffix,array $extra=[])=>$gateway->invoke($manager,'sales.order.lifecycle.'.$op,
        ['order_id'=>$id,'expected_revision'=>$rev,'reference'=>'document:'.$suffix,...$extra],'human_api','o3-'.$suffix.'-'.$token,'o3');
    $lifeRead=static fn(string $id)=>$gateway->invoke($manager,'sales.order.lifecycle.read',['order_id'=>$id],'trusted_read','','o3-read');
    $atomicReject=static function(callable $fn)use($db,$reject):void{
        $save='o3_'.bin2hex(random_bytes(5));$db->exec('SAVEPOINT '.$save);
        try{$reject($fn);}finally{$db->exec('ROLLBACK TO SAVEPOINT '.$save);$db->exec('RELEASE SAVEPOINT '.$save);}
    };
    $balance=static fn($loc)=>$productStore->stockBalance($org,$variant,$loc);
    $check($life('confirm',$one,1,'confirm-one')['status']==='confirmed','Order confirmation failed.');
    $life('confirm',$two,1,'confirm-two');
    $allocated=$life('allocate',$one,2,'allocate-one',['items'=>[
        ['line_no'=>1,'location_id'=>$locA,'quantity'=>5],['line_no'=>1,'location_id'=>$locB,'quantity'=>3],['line_no'=>2,'location_id'=>null,'quantity'=>1]]]);
    $check($allocated['revision']===3&&$allocated['allocated_pending_quantity']===9&&$balance($locA)['reserved']==='5.000000'&&$balance($locB)['reserved']==='3.000000','Allocation did not reserve exact Product stock.');
    $allocA=array_values(array_filter($allocated['allocations'],fn($a)=>$a['location_id']===$locA))[0];
    $allocService=array_values(array_filter($allocated['allocations'],fn($a)=>$a['stock_mode']==='nonstock'))[0];
    $check($allocService['reservation_id']===null,'Service created phantom stock.');
    $atomicReject(fn()=>$productStore->releaseStock($org,$allocA['reservation_id'],'manual-bypass','o3-manual-bypass-'.$token,(string)$owner,'o3'));
    $atomicReject(fn()=>$products->recordMovement($org,$variant,$locA,'-6','issue','manual:oversell','o3-oversell-'.$token,(string)$owner,'o3'));
    $atomicReject(fn()=>$life('allocate',$two,2,'atomic-multi',['items'=>[
        ['line_no'=>1,'location_id'=>$locA,'quantity'=>4],['line_no'=>1,'location_id'=>$locB,'quantity'=>2]]]));
    $check($lifeRead($two)['revision']===2&&$lifeRead($two)['allocations']===[]&&$balance($locA)['reserved']==='5.000000','Failed multi-warehouse allocation leaked a reservation.');
    $fulfillItems=['items'=>[['allocation_id'=>$allocA['allocation_id'],'quantity'=>2],['allocation_id'=>$allocService['allocation_id'],'quantity'=>1]]];
    $partial=$life('fulfill',$one,3,'dispatch-one',$fulfillItems);
    $check($partial['fulfillment_state']==='partial'&&$partial['fulfilled_quantity']===3&&$balance($locA)['on_hand']==='8.000000'&&$balance($locA)['reserved']==='3.000000','Partial dispatch did not atomically consume reserve and stock.');
    $check($life('fulfill',$one,3,'dispatch-one',$fulfillItems)['replayed']&&$balance($locA)['on_hand']==='8.000000','Dispatch replay duplicated movement.');
    $atomicReject(fn()=>$gateway->invoke($manager,'sales.order.lifecycle.fulfill',['order_id'=>$one,'expected_revision'=>4,'reference'=>'document:dispatch-one','items'=>[['allocation_id'=>$allocA['allocation_id'],'quantity'=>1]]],'human_api','o3-duplicate-document-'.$token,'o3'));
    $check($balance($locA)['on_hand']==='8.000000','Document replay with new key duplicated shipment.');
    $atomicReject(fn()=>$life('fulfill',$one,3,'stale-dispatch',['items'=>[['allocation_id'=>$allocA['allocation_id'],'quantity'=>1]]]));
    $released=$life('release',$one,4,'deallocate-one',['items'=>[['allocation_id'=>$allocA['allocation_id'],'quantity'=>1]]]);
    $check($released['unallocated_quantity']===1&&$balance($locA)['reserved']==='2.000000'&&$balance($locA)['on_hand']==='8.000000','Deallocation changed physical stock or lost remaining order quantity.');
    $life('allocate',$one,5,'reallocate-one',['items'=>[['line_no'=>1,'location_id'=>$locA,'quantity'=>1]]]);
    $cancelled=$life('cancel',$one,6,'cancel-one');
    $check($cancelled['status']==='cancelled'&&$cancelled['cancelled_quantity']===6&&$cancelled['fulfilled_quantity']===3&&$cancelled['allocated_pending_quantity']===0&&$balance($locA)['reserved']==='0.000000'&&$balance($locB)['reserved']==='0.000000','Cancellation failed to release only unfulfilled stock.');
    $return=$life('return',$one,7,'return-restock',['items'=>[['allocation_id'=>$allocA['allocation_id'],'quantity'=>1,'disposition'=>'restock']]]);
    $check($return['returned_quantity']===1&&$return['return_state']==='partial'&&$balance($locA)['on_hand']==='9.000000','Return receipt did not restore physical stock.');
    $life('return',$one,8,'return-no-stock',['items'=>[['allocation_id'=>$allocA['allocation_id'],'quantity'=>1,'disposition'=>'no_restock']]]);
    $check($balance($locA)['on_hand']==='9.000000','No-restock return incorrectly received stock.');
    $atomicReject(fn()=>$life('return',$one,9,'excess-return',['items'=>[['allocation_id'=>$allocA['allocation_id'],'quantity'=>1,'disposition'=>'restock']]]));
    $review=$lifeRead($one)['financial_review'];
    $check($review['collection_state']==='unverified'&&$review['net_collected_amount']===null&&$review['review_required']&&$review['review_reasons']===['cancelled_order','returned_items'],'Cancelled/returned order must not infer payment or settlement.');
    $financeEvidence->facts[$one]=['schema_version'=>'1.0.0','organization_id'=>$org,'order_id'=>$one,'currency'=>'EUR',
        'evidence_reference'=>str_repeat('a',32),'revision'=>4,'captured_amount'=>'90.00','refunded_amount'=>'20.00',
        'chargeback_amount'=>'10.00','net_collected_amount'=>'60.00','outstanding_amount'=>'30.00'];
    $review=$lifeRead($one)['financial_review'];
    $check($review['collection_state']==='partial'&&$review['net_collected_amount']==='60.00'&&$review['finance_revision']===4&&$review['review_reasons']===['cancelled_order','returned_items','chargeback'],'Finance readback lost confirmed collection or review reasons.');
    $financeEvidence->facts[$one]['currency']='USD';
    $atomicReject(fn()=>$lifeRead($one));
    $financeEvidence->facts[$one]['currency']='EUR';
    $financeEvidence->facts[$one]['net_collected_amount']='100.00';
    $review=$lifeRead($one)['financial_review'];
    $check($review['collection_state']==='above_placed'&&in_array('excess_collection',$review['review_reasons'],true),'Excess collection not flagged.');
    unset($financeEvidence->facts[$one]);
    $twoAlloc=$life('allocate',$two,2,'atomic-multi',['items'=>[
        ['line_no'=>1,'location_id'=>$locA,'quantity'=>4],['line_no'=>1,'location_id'=>$locB,'quantity'=>2]]]);
    $twoFulfilled=$life('fulfill',$two,3,'dispatch-two',['items'=>array_map(fn($a)=>['allocation_id'=>$a['allocation_id'],'quantity'=>$a['quantity']],$twoAlloc['allocations'])]);
    $check($twoFulfilled['status']==='completed'&&$twoFulfilled['fulfillment_state']==='fulfilled'&&$balance($locA)['on_hand']==='5.000000'&&$balance($locB)['on_hand']==='1.000000','Complete fulfillment balances mismatch.');
    $externalLifecycle=$life('confirm',$externalOrderId,1,'external-confirm');
    $check($externalLifecycle['inventory_authority']==='external_review'&&$externalLifecycle['fulfillment_state']==='external_review'&&$externalLifecycle['external_observation']['provider_fulfillment_status']==='UNFULFILLED'&&$externalLifecycle['external_observation']['provider_financial_status']==='PAID','External order ownership not explicit.');
    $review=$lifeRead($externalOrderId)['financial_review'];
    $check($review['collection_state']==='unverified'&&$review['net_collected_amount']===null&&$review['review_reasons']===['external_order'],'Shopify PAID observation was treated as confirmed collection.');
    $atomicReject(fn()=>$life('allocate',$externalOrderId,2,'external-double-reserve',['items'=>[['line_no'=>1,'location_id'=>$locA,'quantity'=>1]]]));
    $atomicReject(fn()=>$life('cancel',$externalOrderId,2,'external-cancel'));
    $check($lifeRead($externalOrderId)['revision']===2&&$lifeRead($externalOrderId)['allocations']===[],'External operation mutated native inventory state.');
    $atomicReject(fn()=>$gateway->invoke($actor($org,$other),'sales.order.lifecycle.cancel',['order_id'=>$one,'expected_revision'=>9,'reference'=>'foreign'],'human_api','foreign-o3-'.$token,'o3'));
    $atomicReject(fn()=>$gateway->invoke($actor('foreign-'.$token,$owner),'sales.order.lifecycle.read',['order_id'=>$one],'trusted_read','','o3'));
    $atomicReject(fn()=>$gateway->invoke($manager,'sales.order.lifecycle.cancel',['order_id'=>$two,'expected_revision'=>4,'reference'=>'auto'],'trusted_read','automated-o3-'.$token,'o3'));
    foreach([$locA,$locB] as $loc){
        $q=$db->prepare("SELECT CAST(COALESCE(SUM(quantity_delta),0) AS DECIMAL(20,6)) FROM pm_stock_movements WHERE organization_id=? AND variant_id=? AND location_id=?");
        $q->execute([$org,$variant,$loc]);$check($q->fetchColumn()===$balance($loc)['on_hand'],'Physical movement ledger drift.');
        $q=$db->prepare("SELECT CAST(COALESCE(SUM(quantity),0) AS DECIMAL(20,6)) FROM pm_stock_reservations WHERE organization_id=? AND variant_id=? AND location_id=? AND status='active'");
        $q->execute([$org,$variant,$loc]);$check($q->fetchColumn()===$balance($loc)['reserved'],'E5 active reservation audit drift.');
    }
    $q=$db->prepare('SELECT payload FROM sales_order_evidence WHERE organization_id=? AND order_id=? ORDER BY revision');
    $q->execute([$org,$one]);$facts=array_map(fn($raw)=>json_decode($raw,true,512,JSON_THROW_ON_ERROR),$q->fetchAll(PDO::FETCH_COLUMN));
    $check(count($facts)===9&&array_column($facts,'revision')===range(1,9),'Immutable lifecycle evidence lost or duplicated.');
    foreach($facts as $fact)$check($fact['financial_evidence_reference']===null&&$fact['realized_revenue']===null,'O3 manufactured a Finance outcome.');
    // O5/O6/O7: actual lifecycle commands feed the redacted attribution source and scoped report.
    $journal=$orderRepo->lifecycleEvidence($org,$one,1,3);
    $check($journal['order_revision']===9&&$journal['has_more']&&$journal['next_after_revision']===4&&
        array_column($journal['events'],'revision')===[2,3,4],'Native lifecycle attribution cursor invalid.');
    $tail=$orderRepo->lifecycleEvidence($org,$one,4,100);
    $check(!$tail['has_more']&&array_column($tail['events'],'revision')===[5,6,7,8,9]&&
        $tail['events'][2]['status']==='cancelled'&&$tail['events'][3]['effect_quantity']===1,'Native correction facts missing.');
    $check($orderRepo->lifecycleEvidence('foreign-'.$token,$one)===null,'Foreign lifecycle source leaked.');
    $day=substr($createdOrder['order']['placed_at'],0,10);
    $orderRange=['from'=>$day,'to'=>(new DateTimeImmutable($day))->modify('+2 days')->format('Y-m-d')];
    $orderReport=static fn(array $extra=[])=>$gateway->invoke($manager,'sales.reports.data.read',['report_id'=>'orders',...$orderRange,...$extra],'trusted_read','','order-report');
    $r=$orderReport();$group=[];
    foreach($r['rows'] as $row)$group[$row['currency'].'/'.$row['bucket'].'/'.$row['metric']]=$row['value'];
    $check($r['basis']==='placed_cohort_current_state'&&$r['owner_id']===$owner&&
        $group['EUR/cancelled/gross_placed_value']==='90.00'&&$group['EUR/completed/gross_placed_value']==='60.00'&&
        $group['EUR/cancelled/net_collected_complete_cohort']===null,'Order report commercial/Finance separation invalid.');
    $atomicReject(fn()=>$orderReport(['scope'=>'tenant']));
    $atomicReject(fn()=>$orderReport(['scope'=>'owner','owner_id'=>$other]));
    $atomicReject(fn()=>$orderReport(['pipeline_id'=>$pid]));
    $atomicReject(fn()=>$gateway->invoke($actor('foreign-'.$token,$owner),'sales.reports.data.read',['report_id'=>'orders',...$orderRange],'trusted_read','','foreign-order-report'));
    $financeEvidence->facts[$one]=['schema_version'=>'1.0.0','organization_id'=>$org,'order_id'=>$one,'currency'=>'EUR',
        'evidence_reference'=>str_repeat('a',32),'revision'=>4,'captured_amount'=>'90.00','refunded_amount'=>'20.00',
        'chargeback_amount'=>'10.00','net_collected_amount'=>'60.00','outstanding_amount'=>'30.00'];
    $r=$orderReport();$net=array_values(array_filter($r['rows'],fn($row)=>$row['currency']==='EUR'&&$row['bucket']==='cancelled'&&$row['metric']==='net_collected_complete_cohort'));
    $check(count($net)===1&&$net[0]['value']==='60.00','Verified net collection missing.');
    unset($financeEvidence->facts[$one]);
    $check(!str_contains(json_encode($r,JSON_THROW_ON_ERROR),$one),'Order aggregate leaked order identifiers.');
    echo "Sales O5 native lifecycle source and O6 scoped order report candidate PASS.\n";
    echo "Sales O3 Product-owned E5 reserve, multi-warehouse rollback, partial fulfillment, release, cancellation, return, tenant and external ownership fences PASS.\n";



    $check($writes->quickUpdateOpportunity($ownedId,['priority'=>'high'],$owner,'p4-own')->ok,'Guarded own write failed.');
    $check($read->deal($org,$ownedId)['priority']==='high','Guarded write did not change native state.');
    $shared=$writes->updateOpportunity($ownedId,['full_name'=>'Forbidden shared contact edit'],$owner);
    $check(!$shared->ok&&$shared->code==='sales_access_denied','Shared contact edited through owned case.');
    $foreignBefore=$read->deal($org,$otherId);
    $denied=$writes->quickUpdateOpportunity($otherId,['priority'=>'urgent'],$owner,'p4-foreign');
    $check(!$denied->ok&&$denied->code==='sales_access_denied'&&$read->deal($org,$otherId)['priority']===$foreignBefore['priority'],'Foreign mutation bypass.');
    $denyOwner=$writes->updateLead($leadId,['owner_id'=>$other],$owner,'p4-assign');
    $check(!$denyOwner->ok&&$denyOwner->code==='sales_access_denied','Unauthorized assignment accepted.');
    $created=$writes->createLead(['full_name'=>'Private guard fixture','email'=>'guard-'.$token.'@example.test'],$owner,'p4-create','guard-'.$token);
    $check($created->ok,'Authorized lead creation failed.');
    $newLead=(int)$created->data['lead_id'];
    $db->prepare('UPDATE tn_leads SET assigned_user_id=? WHERE organization_id=? AND id=?')->execute([$other,$org,$newLead]);
    $replay=$writes->createLead(['full_name'=>'Private guard fixture','email'=>'guard-'.$token.'@example.test'],$owner,'p4-replay','guard-'.$token);
    $check(!$replay->ok&&$replay->code==='sales_access_denied','Receipt replay exposed reassigned lead.');
    // R2: customer can be selected independently; shared contact requires tenant scope.
    $reject(fn()=>$createOrder([...$orderInput,'customer_id'=>$person],'r2-no-scope-'.$token));
    $grant->execute([$org,$owner,'sales.director.view',(string)$owner]);
    $customerOrder=$createOrder([...$orderInput,'customer_id'=>$person],'r2-customer-'.$token);
    $check($customerOrder['order']['customer_id']===$person&&$customerOrder['order']['deal_id']===null,'Independent customer order failed.');
    $check($createOrder([...$orderInput,'customer_id'=>$person],'r2-customer-'.$token)['replayed'],'Customer order replay failed.');
    $reject(fn()=>$createOrder($orderInput,'r2-customer-'.$token));
    $reject(fn()=>$createOrder([...$orderInput,'customer_id'=>PHP_INT_MAX],'r2-invalid-customer-'.$token));
    $db->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=? AND capability="sales.director.view"')->execute([$org,$owner]);
    echo "Sales R2 independent customer identity, scope and replay PASS.\n";
    $db->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=? AND capability="sales.workspace.use"')->execute([$org,$owner]);
    $denied=$writes->quickUpdateOpportunity($ownedId,['priority'=>'urgent'],$owner,'p4-revoked');
    $check(!$denied->ok&&$denied->code==='sales_access_denied'&&$read->deal($org,$ownedId)['priority']==='high','Revoked permission still wrote.');
    // P5: stable table data contract for Workspace/export, exact values and scope.
    $reportCall=static fn(string $id,array $extra=[])=>$gateway->invoke($manager,'sales.reports.data.read',['report_id'=>$id,...$range,...$extra],'trusted_read','','reports-test');
    $report=$reportCall('forecast',['pipeline_id'=>$pid]);
    $usd=array_values(array_filter($report['rows'],static fn(array $r):bool=>$r['metric']==='weighted_value'&&$r['currency']==='USD'&&$r['bucket']==='in_period'));
    $check($report['row_count']===count($report['rows'])&&count($usd)===1&&$usd[0]['value']==='1256.26','Forecast report lost exact money or row metadata.');
    foreach(['outcomes','conversion','stages'] as $reportId){
        $result=$reportCall($reportId);
        $check($result['schema_version']==='1.0.0'&&$result['report_id']===$reportId&&$result['owner_id']===$owner
            &&!str_contains(json_encode($result,JSON_THROW_ON_ERROR),'Private'),'Report scope or PII failure.');
    }
    $reject(fn()=>$reportCall('outcomes',['scope'=>'tenant']));
    $reject(fn()=>$reportCall('forecast',['scope'=>'owner','owner_id'=>$other]));
    $reject(fn()=>$reportCall('conversion',['pipeline_id'=>$pid]));
    $reject(fn()=>$reportCall('unknown'));
    $db->prepare('DELETE FROM cos_organization_memberships WHERE organization_id=? AND user_id=?')->execute([$org,$owner]);
    $reject(fn()=>$reportCall('outcomes'));
    // R3 evidence is separate from commercial intake, never a Product stock mutation.
    $providerOrder='gid://shopify/Order/12345';
    $beforeR3=$orderRepo->get($org,$externalOrderId);
    $readback=$source->fulfillmentEvidence($org,'shopify',$conn,$providerOrder);
    $check($readback['unmapped_locations']===['gid://shopify/Location/88']&&$readback['assignments'][0]['items'][0]['remaining_quantity']===1
        &&$readback['inventory_authority']==='external_review'&&!$readback['physical_commitment_verified']&&!$readback['local_stock_write_allowed'],'R3 assignment fabricated authority.');
    $http->fulfillmentScope=false;$reject(fn()=>$source->fulfillmentEvidence($org,'shopify',$conn,$providerOrder));$http->fulfillmentScope=true;
    $http->fulfillmentTruncated=true;$reject(fn()=>$source->fulfillmentEvidence($org,'shopify',$conn,$providerOrder));$http->fulfillmentTruncated=false;
    $reject(fn()=>$source->fulfillmentEvidence('foreign-'.$token,'shopify',$conn,$providerOrder));
    $mappedLocation=$productStore->createLocation($org,'R3-'.$token,'R3 mapped warehouse','r3-location-'.$token,(string)$owner,'r3-ci')['location_id'];
    $reject(fn()=>$shopStore->mapFulfillmentLocation($org,$conn,'gid://shopify/Location/88',$mappedLocation));
    $db->prepare('INSERT INTO pm_external_stock_observations(organization_id,connection_id,variant_gid,location_gid,inventory_gid,on_hand,available) VALUES (?,?,?,?,?,1,0)')
        ->execute([$org,$conn,'gid://shopify/ProductVariant/42','gid://shopify/Location/88','gid://shopify/InventoryItem/99']);
    $shopStore->mapFulfillmentLocation($org,$conn,'gid://shopify/Location/88',$mappedLocation);
    $shopStore->mapFulfillmentLocation($org,$conn,'gid://shopify/Location/88',$mappedLocation);
    $mapped=$source->fulfillmentEvidence($org,'shopify',$conn,$providerOrder);
    $check($mapped['provider_hash']===$readback['provider_hash']&&$mapped['unmapped_locations']===[]&&$mapped['assignments'][0]['canonical_location_id']===$mappedLocation
        &&$orderRepo->get($org,$externalOrderId)===$beforeR3&&!$mapped['local_stock_write_allowed'],'R3 mapping changed provider digest or Sales order state.');
    // Re-enable the isolated integration actor only for the explicit R3 reconciliation.
    $db->prepare('INSERT INTO cos_organization_memberships(organization_id,user_id,role,status) VALUES (?,?,"manager","ACTIVE")')->execute([$org,$owner]);
    $grant->execute([$org,$owner,'sales.workspace.use',(string)$owner]);
    $http->financial='PAID';$http->edited=false;$http->current='120.00';$http->updated='2026-11-25T14:00:00Z';$http->unmapped=false;
    $r3input=['channel'=>'shopify','connection_id'=>$conn,'external_order_id'=>$providerOrder,'include_fulfillment_evidence'=>true];
    $r3key='r3-evidence-'.$token;
    $r3=$reconcile->reconcile($org,$owner,$r3input,$r3key,'r3-ci');
    $check($r3['order_id']===$externalOrderId,'External evidence created another order.');
    $evidenceView=(new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesOrderSourceRepository($db))->latestForOrder($org,$externalOrderId)['fulfillment_evidence'];
    $check($evidenceView['current_order_revision']&&$evidenceView['assignment_count']===1&&$evidenceView['unmapped_locations']===[]&&!$evidenceView['local_stock_write_allowed'],'Durable external evidence readback failed.');
    $check($reconcile->reconcile($org,$owner,$r3input,$r3key,'r3-ci')['replayed'],'External evidence receipt replay failed.');
    $q=$db->prepare('SELECT COUNT(*) FROM sales_order_external_fulfillment_evidence WHERE organization_id=? AND request_key=?');$q->execute([$org,$r3key]);$check((int)$q->fetchColumn()===1,'External evidence duplicated.');
    $reject(fn()=>$reconcile->reconcile($org,$owner,array_diff_key($r3input,['include_fulfillment_evidence'=>true]),$r3key,'r3-ci'));
    $check($orderRepo->get($org,$externalOrderId)===$beforeR3,'External evidence changed native commercial order.');
    // Independently observed provider fulfillment/return, not a local stock or Finance effect.
    $http->fulfilledLifecycle=true;$http->updated='2026-11-25T15:00:00Z';
    $lifeInput=[...$r3input,'include_lifecycle_evidence'=>true];$lifeKey='r3-life-'.$token;
    $rejectLife=static function()use($db,$reject,$reconcile,$org,$owner,$lifeInput,$lifeKey):void{
        // The enclosing fixture owns the transaction; production guard rolls back on denial.
        $db->exec('SAVEPOINT r3_denial');
        try{$reject(fn()=>$reconcile->reconcile($org,$owner,$lifeInput,$lifeKey,'r3-ci'));}
        finally{$db->exec('ROLLBACK TO SAVEPOINT r3_denial');$db->exec('RELEASE SAVEPOINT r3_denial');}
    };
    $http->returnScope=false;$rejectLife();$http->returnScope=true;
    $http->lifecycleCountMismatch=true;$rejectLife();$http->lifecycleCountMismatch=false;
    $http->badReturn=true;$rejectLife();$http->badReturn=false;
    $life=$reconcile->reconcile($org,$owner,$lifeInput,$lifeKey,'r3-ci');
    $check($life['order_id']===$externalOrderId,'Provider lifecycle changed order identity.');
    $lifeView=(new \Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesOrderSourceRepository($db))->latestForOrder($org,$externalOrderId)['fulfillment_evidence'];
    $check($lifeView['provider_lifecycle']===['provider_fulfilled_quantity'=>1,'assigned_pending_quantity'=>0,'return_requested_quantity'=>1,'return_processed_quantity'=>1,'cancelled_unfulfilled_quantity'=>null,'review_reasons'=>[]]
        &&$lifeView['current_order_revision']&&!$lifeView['local_stock_write_allowed']&&!$lifeView['physical_commitment_verified'],'Provider lifecycle quantities or stock fences invalid.');
    $check($reconcile->reconcile($org,$owner,$lifeInput,$lifeKey,'r3-ci')['replayed'],'Lifecycle replay failed.');
    $reject(fn()=>$reconcile->reconcile($org,$owner,$r3input,$lifeKey,'r3-ci'));
    $check($orderRepo->get($org,$externalOrderId)===$beforeR3,'Provider fulfillment/return modified native order or stock authority.');
    // Independent deterministic partial/cancellation proof: quantities are tied to provider line IDs.
    $normalizer=\Domains\ProductManagement\Infrastructure\Shopify\ShopifyFulfillmentEvidenceNormalizer::class;
    $line='gid://shopify/LineItem/77';$fl='gid://shopify/FulfillmentLineItem/702';
    $complete=static fn(array $nodes):array=>['nodes'=>$nodes,'pageInfo'=>['hasNextPage'=>false]];
    $rawLife=['order'=>['id'=>$providerOrder,'updatedAt'=>'2026-11-25T15:00:00Z','test'=>false,'cancelledAt'=>null,'edited'=>false,'displayFulfillmentStatus'=>'PARTIALLY_FULFILLED',
        'lineItems'=>$complete([['id'=>$line,'quantity'=>3]]),
        'fulfillmentOrders'=>$complete([['id'=>'gid://shopify/FulfillmentOrder/900','status'=>'IN_PROGRESS','requestStatus'=>'UNSUBMITTED','assignedLocation'=>['location'=>['id'=>'gid://shopify/Location/88']],
            'lineItems'=>$complete([['id'=>'gid://shopify/FulfillmentOrderLineItem/901','totalQuantity'=>3,'remainingQuantity'=>1,'lineItem'=>['id'=>$line]]])]]),
        'fulfillmentsCount'=>['count'=>1,'precision'=>'EXACT'],
        'fulfillments'=>[['id'=>'gid://shopify/Fulfillment/701','status'=>'SUCCESS','location'=>['id'=>'gid://shopify/Location/88'],
            'fulfillmentLineItems'=>$complete([['id'=>$fl,'quantity'=>2,'lineItem'=>['id'=>$line]]])]],
        'returns'=>$complete([['id'=>'gid://shopify/Return/703','status'=>'OPEN','returnLineItems'=>$complete([['__typename'=>'ReturnLineItem','id'=>'gid://shopify/ReturnLineItem/704','quantity'=>1,'processedQuantity'=>0,'fulfillmentLineItem'=>['id'=>$fl]]])]])]];
    $partial=$normalizer::normalize($rawLife,$providerOrder,true)['lifecycle']['lines'][$line];
    $check($partial['ordered']===3&&$partial['provider_fulfilled']===2&&$partial['assigned_pending']===1&&$partial['return_requested']===1&&$partial['return_processed']===0&&$partial['cancelled_unfulfilled']===null,'Partial quantities invalid.');
    $rawLife['order']['cancelledAt']='2026-11-25T15:00:00Z';
    $rawLife['order']['fulfillmentOrders']['nodes'][0]['status']='CLOSED';
    $rawLife['order']['fulfillmentOrders']['nodes'][0]['lineItems']['nodes'][0]['remainingQuantity']=0;
    $cancelled=$normalizer::normalize($rawLife,$providerOrder,true)['lifecycle']['lines'][$line];
    $check($cancelled['cancelled_unfulfilled']===1&&$cancelled['provider_fulfilled']===2,'Cancellation residual incorrectly included fulfilled units.');
    $rawLife['order']['fulfillments'][0]['fulfillmentLineItems']['nodes'][0]['quantity']=4;
    $reject(fn()=>$normalizer::normalize($rawLife,$providerOrder,true));
    $review=$shopStore->inventoryCutoverReview($org,$conn,$source->fulfillmentEvidence($org,'shopify',$conn,$providerOrder,true));
    $check($review['status']==='CUTOVER_BLOCKED'&&!$review['local_stock_write_allowed']&&!$review['ownership_changed']
        &&in_array('provider_fulfillment_history',$review['blocking_reasons'],true)
        &&in_array('provider_global_write_fence_unverified',$review['blocking_reasons'],true),'Cutover inferred from a per-order read.');
    $reject(fn()=>$shopStore->inventoryCutoverReview('foreign-'.$token,$conn,$source->fulfillmentEvidence($org,'shopify',$conn,$providerOrder,true)));
    echo "Sales R3.3 full provider lifecycle, partial quantity, return processing, cancellation, immutable line binding, replay and no stock effect PASS.\n";
    echo "Sales R3.4 provider ownership preflight blocks unauthenticated global handover PASS.\n";
    // A mapped product can own a native variant even without a variant mapping.
    // Create unrelated native stock and reserve it BEFORE external authority binds.
    $censusProduct=$productStore->createProduct($org,['name'=>'Census stock','type'=>'stock','sku'=>'CENSUS-'.strtoupper($token),'uom'=>'pcs','track_inventory'=>true],'census-product-'.$token,(string)$owner,'r3-census');
    $db->prepare("UPDATE pm_products SET status='active' WHERE organization_id=? AND product_id=?")->execute([$org,$censusProduct['product_id']]);
    $cv=$censusProduct['variant_id'];$cp=$censusProduct['product_id'];
    $productStore->postMovement($org,$cv,$locA,'5','receipt','manual:census-opening','census-opening-'.$token,(string)$owner,'r3-census');
    $productStore->reserveForOrder($org,$cp,$cv,$censusProduct['sku'],$locA,2,'sales-order:'.str_repeat('d',32).':1:'.str_repeat('c',32),'census-reserve-'.$token,(string)$owner,'r3-census');
    $censusBalance=$productStore->stockBalance($org,$cv,$locA);
    $shopStore->map($org,$conn,'product','gid://shopify/Product/401',$cp);
    $otherConn=$shopStore->provision($org,'census-'.$token.'.myshopify.com','shopify_env_primary');
    $shopStore->map($org,$otherConn,'variant','gid://shopify/ProductVariant/402',$cv);
    $db->prepare("UPDATE pm_external_connections SET status='disabled' WHERE organization_id=? AND connection_id=?")->execute([$org,$otherConn]);
    $censusBeforeReads=$http->reads;
    $census=$shopStore->inventoryCutoverCensus($org,$conn);
    $cc=$census['local_counts'];
    $check($census['status']==='CUTOVER_BLOCKED'&&!$census['provider_census_complete']&&!$census['local_stock_write_allowed']&&!$census['ownership_changed']
        &&$cc['native_variants']===1&&$cc['tracked_native_variants']===1&&$cc['tracked_variants_without_mapping']===1
        &&$cc['invalid_mappings']>=3&&$cc['active_native_reservations']===1&&$cc['nonzero_native_balances']===1
        &&$cc['other_authoritative_connections']===1,'Connection census missed inherited scope, orphan mapping, native stock/reservation or disabled authority.');
    $shopStore->map($org,$conn,'variant','gid://shopify/ProductVariant/402',$cv);
    $db->prepare("INSERT INTO pm_external_stock_observations(organization_id,connection_id,variant_gid,location_gid,inventory_gid,on_hand,available,observed_at) VALUES (?,?,?,?,?,5,NULL,DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 2 DAY))")
        ->execute([$org,$conn,'gid://shopify/ProductVariant/402','gid://shopify/Location/999','gid://shopify/InventoryItem/402']);
    $census=$shopStore->inventoryCutoverCensus($org,$conn);$cc=$census['local_counts'];
    $check($cc['tracked_variants_without_mapping']===0&&$cc['tracked_variants_without_fresh_observation']===1
        &&$cc['stale_or_incomplete_observations']===1&&$cc['unmapped_observations']===1,'Connection census accepted stale, incomplete or unmapped stock observation.');
    $db->prepare("INSERT INTO pm_external_stock_observations(organization_id,connection_id,variant_gid,location_gid,inventory_gid,on_hand,available,observed_at) VALUES (?,?,?,?,?,5,3,UTC_TIMESTAMP(6))")
        ->execute([$org,$conn,'gid://shopify/ProductVariant/402','gid://shopify/Location/88','gid://shopify/InventoryItem/403']);
    $db->prepare("UPDATE pm_external_connections SET status='error' WHERE organization_id=? AND connection_id=?")->execute([$org,$conn]);
    $census=$shopStore->inventoryCutoverCensus($org,$conn);$cc=$census['local_counts'];
    $check($cc['tracked_variants_without_fresh_observation']===0&&$cc['inconsistent_inventory_variants']===1
        &&$census['connection_status']==='error'&&$census['configured_inventory_mode']==='shopify_authoritative'&&in_array('connection_not_ready',$census['blocking_reasons'],true)
        &&in_array('provider_global_write_fence_unverified',$census['blocking_reasons'],true)
        &&$shopStore->inventoryCutoverCensus($org,$otherConn)['connection_status']==='disabled'
        &&$productStore->stockBalance($org,$cv,$locA)===$censusBalance&&$orderRepo->get($org,$externalOrderId)===$beforeR3
        &&$http->reads===$censusBeforeReads,'Census changed native stock/order, contacted provider or ignored conflicting inventory identity/error state.');
    $reject(fn()=>$shopStore->inventoryCutoverCensus('foreign-'.$token,$conn));
    if(strtoupper($conn)!==$conn)$reject(fn()=>$shopStore->inventoryCutoverCensus($org,strtoupper($conn)));
    if(strtoupper($org)!==$org)$reject(fn()=>$shopStore->inventoryCutoverCensus(strtoupper($org),$conn));
    $db->prepare("UPDATE pm_external_connections SET status='ready' WHERE organization_id=? AND connection_id=?")->execute([$org,$conn]);
    echo "Sales R3.8 connection-wide local inventory census, inherited product authority, stale observations, disabled overlap, tenant and no-write fences PASS.\n";
    echo "Sales R3 Product-owned fulfillment assignment readback, location mapping, scope/pagination fences, durable evidence and no stock effect PASS.\n";
    echo "Sales S5 scoped exact summary, redacted lists and timeline PASS.\n";
}finally{$db->rollBack();}


// Two physical connections, committed isolated fixture: prove row locks, not just
// rejection against an uncommitted fixture visible only on the first connection.
$lockActor=0;$lockPerson=0;$lockDeal=0;
$db2=new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',getenv('DB_HOST')?:'127.0.0.1',(int)(getenv('DB_PORT')?:3306),getenv('DB_DATABASE')?:'cos'),getenv('DB_USERNAME')?:'cos',getenv('DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db2->exec('SET SESSION innodb_lock_wait_timeout=1');
try {
    $db->beginTransaction();
    $lockActor=$makeUser('lock');
    $db->prepare('INSERT INTO sales_user_capabilities(organization_id,user_id,capability,status,granted_by,created_at,updated_at) VALUES (?,?,?,"ACTIVE",?,NOW(6),NOW(6))')->execute([$org,$lockActor,'sales.workspace.use',(string)$lockActor]);
    $db->prepare('INSERT INTO tn_people(organization_id,public_id,full_name) VALUES (?,?,?)')->execute([$org,'LP-'.$token,'Lock fixture']);
    $lockPerson=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO tn_client_cases(organization_id,public_id,person_id,type,title,status,stage,pipeline_id,stage_id,priority,assigned_user_id,currency) VALUES (?,?,?,"buy","Lock fixture","active","new",?,?,"normal",?,"USD")')->execute([$org,'LD-'.$token,$lockPerson,$pid,$stage,$lockActor]);
    $lockDeal=(int)$db->lastInsertId();
    $db->commit();
    $locked=static function(callable $competing)use($check):void {
        try {$competing();} catch(PDOException $e) {
            $check((int)($e->errorInfo[1]??0)===1205,'Unexpected competing transaction error: '.$e->getMessage());return;
        }
        throw new RuntimeException('Competing mutation bypassed the authorization lock.');
    };
    $guard->run($org,$lockActor,function()use($db2,$org,$lockActor,$lockDeal,$locked):void{
        $locked(fn()=>$db2->prepare('UPDATE tn_client_cases SET assigned_user_id=NULL WHERE organization_id=? AND id=?')->execute([$org,$lockDeal]));
        $locked(fn()=>$db2->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=? AND capability="sales.workspace.use"')->execute([$org,$lockActor]));
        $locked(fn()=>$db2->prepare('DELETE FROM cos_organization_memberships WHERE organization_id=? AND user_id=?')->execute([$org,$lockActor]));
    },'deal',$lockDeal);
    $db2->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=? AND capability="sales.workspace.use"')->execute([$org,$lockActor]);
    $reject(fn()=>$guard->run($org,$lockActor,static fn()=>null,'deal',$lockDeal));
    echo "Sales two-connection authorization lock and revocation PASS.\n";
} finally {
    if($db->inTransaction())$db->rollBack();
    if($lockDeal>0)$db->prepare('DELETE FROM tn_client_cases WHERE organization_id=? AND id=?')->execute([$org,$lockDeal]);
    if($lockPerson>0)$db->prepare('DELETE FROM tn_people WHERE organization_id=? AND id=?')->execute([$org,$lockPerson]);
    if($lockActor>0){
        $db->prepare('DELETE FROM sales_user_capabilities WHERE organization_id=? AND user_id=?')->execute([$org,$lockActor]);
        $db->prepare('DELETE FROM cos_organization_memberships WHERE organization_id=? AND user_id=?')->execute([$org,$lockActor]);
        $db->prepare('DELETE FROM tn_users WHERE organization_id=? AND id=?')->execute([$org,$lockActor]);
    }
}


// O3: independent committed stock fixture and two physical MySQL connections.
// A second order cannot reserve while the first holds Product locks, or oversell after commit.
$raceProduct=null;$raceLocation=null;$raceCorrelation='o3-race-'.$token;
$raceStore=new \Domains\ProductManagement\Infrastructure\Persistence\MySqlProductManagementStore($db,new \Infrastructure\Platform\Persistence\MySql\Event\MysqlEventStore($db));
$raceStore2=new \Domains\ProductManagement\Infrastructure\Persistence\MySqlProductManagementStore($db2,new \Infrastructure\Platform\Persistence\MySql\Event\MysqlEventStore($db2));
$raceActor='1';$raceKeyA='o3-race-reserve-a-'.$token;$raceKeyB='o3-race-reserve-b-'.$token;
try{
    $db->beginTransaction();
    $raceProduct=$raceStore->createProduct($org,['name'=>'O3 race fixture','type'=>'stock','sku'=>'O3-RACE-'.strtoupper($token),'uom'=>'pcs','track_inventory'=>true],'o3-race-product-'.$token,$raceActor,$raceCorrelation);
    $db->prepare("UPDATE pm_products SET status='active' WHERE organization_id=? AND product_id=?")->execute([$org,$raceProduct['product_id']]);
    $raceLocation=$raceStore->createLocation($org,'O3-RACE-'.strtoupper($token),'Race fixture','o3-race-location-'.$token,$raceActor,$raceCorrelation)['location_id'];
    $raceStore->postMovement($org,$raceProduct['variant_id'],$raceLocation,'5','receipt','manual:o3-race-opening','o3-race-opening-'.$token,$raceActor,$raceCorrelation);
    $db->commit();
    $sourceA='sales-order:'.str_repeat('a',32).':1:'.str_repeat('b',32);
    $sourceB='sales-order:'.str_repeat('c',32).':1:'.str_repeat('d',32);
    $db->beginTransaction();
    $first=$raceStore->reserveForOrder($org,$raceProduct['product_id'],$raceProduct['variant_id'],$raceProduct['sku'],$raceLocation,4,$sourceA,$raceKeyA,$raceActor,$raceCorrelation);
    $db2->beginTransaction();
    try{
        try{
            $raceStore2->reserveForOrder($org,$raceProduct['product_id'],$raceProduct['variant_id'],$raceProduct['sku'],$raceLocation,4,$sourceB,$raceKeyB,$raceActor,$raceCorrelation);
            throw new RuntimeException('Competing inventory reservation bypassed row locks.');
        }catch(PDOException $e){$check((int)($e->errorInfo[1]??0)===1205,'Unexpected competing inventory error.');}
    }finally{$db2->rollBack();}
    $db->commit();
    $db2->beginTransaction();
    try{
        $reject(fn()=>$raceStore2->reserveForOrder($org,$raceProduct['product_id'],$raceProduct['variant_id'],$raceProduct['sku'],$raceLocation,4,$sourceB,$raceKeyB,$raceActor,$raceCorrelation));
    }finally{$db2->rollBack();}
    $db2->beginTransaction();
    $second=$raceStore2->reserveForOrder($org,$raceProduct['product_id'],$raceProduct['variant_id'],$raceProduct['sku'],$raceLocation,1,$sourceB,$raceKeyB,$raceActor,$raceCorrelation);
    $db2->commit();
    $projection=$raceStore->stockBalance($org,$raceProduct['variant_id'],$raceLocation);
    $check($first['reservation_id']!==$second['reservation_id']&&$projection['on_hand']==='5.000000'&&$projection['reserved']==='5.000000'&&$projection['available']==='0.000000','Competing orders oversold stock or reused identity.');
    echo "Sales O3 two physical MySQL connections: reservation lock, oversell rejection and retry PASS.\n";
}finally{
    if($db->inTransaction())$db->rollBack();
    if($db2->inTransaction())$db2->rollBack();
    $db->beginTransaction();
    try{
        if($raceProduct!==null){
            $v=$raceProduct['variant_id'];
            $db->prepare('DELETE o FROM pm_order_reservation_operations o JOIN pm_stock_reservations r ON r.organization_id=o.organization_id AND r.reservation_id=o.reservation_id WHERE r.organization_id=? AND r.variant_id=?')->execute([$org,$v]);
            foreach(['pm_stock_reservations','pm_stock_movements','pm_stock_balances'] as $table)$db->prepare('DELETE FROM '.$table.' WHERE organization_id=? AND variant_id=?')->execute([$org,$v]);
            $db->prepare('DELETE FROM pm_variants WHERE organization_id=? AND variant_id=?')->execute([$org,$v]);
            $db->prepare('DELETE FROM pm_products WHERE organization_id=? AND product_id=?')->execute([$org,$raceProduct['product_id']]);
        }
        if($raceLocation!==null)$db->prepare('DELETE FROM pm_locations WHERE organization_id=? AND location_id=?')->execute([$org,$raceLocation]);
        foreach(['o3-race-product-'.$token,'o3-race-location-'.$token,'o3-race-opening-'.$token,$raceKeyA,$raceKeyB,'order-reserve:'.hash('sha256',$raceKeyA),'order-reserve:'.hash('sha256',$raceKeyB)] as $receiptKey)
            $db->prepare('DELETE FROM pm_operation_receipts WHERE organization_id=? AND idempotency_key=?')->execute([$org,$receiptKey]);
        $db->prepare('DELETE o FROM cos_event_outbox o JOIN cos_events e ON e.organization_id=o.organization_id AND e.id=o.event_id WHERE e.organization_id=? AND e.correlation_id=?')->execute([$org,$raceCorrelation]);
        $db->prepare('DELETE FROM cos_events WHERE organization_id=? AND correlation_id=?')->execute([$org,$raceCorrelation]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
