<?php
declare(strict_types=1);
$root=dirname(__DIR__,2);
$get=static fn(string $path):string=>(string)file_get_contents($root.'/'.$path);
$source=$get('symfony/src/Web/Experience/Unified/UnifiedBusinessWorkspaceController.php');
$read=$get('symfony/src/Web/Experience/Unified/Business/WorkspaceCapabilityRead.php');
$confirm=$get('symfony/src/Web/Experience/Unified/Business/SalesOrderConfirmationController.php');
foreach (['providers()->workspaces()','BusinessRecordProvider','recordPage','safePath','selectedKey','WorkspaceCompositionResolver','no-store, private'] as $part) {
    if(!str_contains($source,$part))throw new RuntimeException('Missing workspace boundary '.$part);
}
foreach (['TenantPermissions::MANAGE',"'read_only'","'query'","'trusted_read'",'CanonicalCapabilityGateway'] as $part) {
    if(!str_contains($read,$part))throw new RuntimeException('Missing read boundary '.$part);
}
foreach (['SessionCsrfValidator','UIActionResolver','expected_revision','idempotency_key','sales.order.lifecycle.read',"'human_ui'","'unknown'"] as $part) {
    if(!str_contains($confirm,$part))throw new RuntimeException('Missing command fence '.$part);
}
$draft=$get('symfony/src/Web/Experience/Unified/Business/FinanceBudgetDraftController.php');
foreach (['SessionCsrfValidator','UIActionResolver','marketing.campaign.get','finance.budget.envelope.get',"'human_ui'","'DRAFT'","'reserved_minor'","'committed_minor'"] as $part) {
    if(!str_contains($draft,$part))throw new RuntimeException('Missing Finance draft fence '.$part);
}
foreach (['Finance','Marketing','ProductManagement','Property','Sales'] as $domain) {
    $manifest=require $root.'/app/Domains/'.$domain.'/module.php';
    $services=$manifest['contributions']['extension_services'];
    if(empty($services['web.workspace'])||empty($services['web.entity_links']))throw new RuntimeException('Unregistered provider '.$domain);
    $provider=$get('symfony/src/Web/Experience/Extension/Provider/'.$domain.'WebProvider.php');
    foreach (['WorkspaceProviderInterface','EntityLinkProviderInterface','BusinessRecordProvider','WorkspaceCapabilityRead','function record('] as $part) {
        if(!str_contains($provider,$part))throw new RuntimeException('Missing provider contract '.$domain.': '.$part);
    }
    foreach (['PDO','Doctrine\\','SELECT ','INSERT ','/api/v1/'] as $bad) {
        if(str_contains($provider,$bad))throw new RuntimeException('Provider bypass '.$domain.': '.$bad);
    }
}
if(!str_contains($get('symfony/config/routes/cuw_sales_order.yaml'),'methods: [POST]'))throw new RuntimeException('Command must be POST only.');
$financeRoute=$get('symfony/config/routes/cuw_finance_budget.yaml');
$financePage=$get('resources/experience/pages/finance/budget-draft.yaml');
if(!str_contains($financeRoute,'methods: [GET, HEAD]')||!str_contains($financeRoute,'methods: [POST]')
    ||!str_contains($financePage,'cos_cuw_finance_budget_draft')||!str_contains($financePage,'status: CONTRACTED')) {
    throw new RuntimeException('Finance requires separate contracted GET and governed POST.');
}
$security=$get('symfony/config/packages/security.yaml');
$auth=$get('symfony/src/Security/SessionAuthenticator.php');
if(!str_contains($security,'|marketing|')||!str_contains($security,"path: '^/marketing(?:/|$)', roles: IS_AUTHENTICATED_FULLY")
    ||!str_contains($auth,"str_starts_with(\$path,'/marketing/')")) {
    throw new RuntimeException('Native Marketing URL must use canonical SessionAuthenticator and manager gate.');
}
$intake=$get('symfony/src/Web/Experience/Unified/Business/SalesOrderCreateController.php');
foreach (['SessionCsrfValidator','UIActionResolver','sales.order.read','product_management.product.get','idempotency_key',"'human_ui'",'intdiv'] as $part) {
    if(!str_contains($intake,$part))throw new RuntimeException('Missing native order intake fence '.$part);
}
$lifecycle=$get('symfony/src/Web/Experience/Unified/Business/SalesOrderLifecycleController.php');
foreach (['SessionCsrfValidator','UIActionResolver','sales.order.lifecycle.read','expected_revision','inventory_authority','allocated_pending_quantity',"'human_ui'"] as $part) {
    if(!str_contains($lifecycle,$part))throw new RuntimeException('Missing native inventory lifecycle fence '.$part);
}
$payment=$get('symfony/src/Web/Experience/Unified/Business/FinanceOrderPaymentProposalController.php');
$proposal=$get('symfony/src/Persistence/Finance/FinanceOrderPaymentGoalProposalService.php');
foreach (['SessionCsrfValidator','sales.order.read','finance.order.payment.operations.read','expected_revision','proposals->propose'] as $part) {
    if(!str_contains($payment,$part))throw new RuntimeException('Missing documentary payment proposal fence '.$part);
}
foreach (['requireExecutable','CapabilityJsonInputValidator','newRunsEnabled','independent_plan','independent_action','proposePlan','FinanceOrderRunOutcomeProvider::CRITERION'] as $part) {
    if(!str_contains($proposal,$part))throw new RuntimeException('Missing Finance approval fence '.$part);
}
foreach (['gateway->invoke','->executeAction','->approvePlan','->startRun'] as $forbidden) {
    if(str_contains($payment,$forbidden)||str_contains($proposal,$forbidden))throw new RuntimeException('Finance proposal bypass '.$forbidden);
}
$activation=$get('app/Domains/ProductManagement/Infrastructure/Persistence/MySqlProductManagementStore.php');
foreach (['Activation requires a local draft with an active SKU.','assertShopifyLocalOwnership','Product revision conflict.'] as $part) {
    if(!str_contains($activation,$part))throw new RuntimeException('Missing local activation fence '.$part);
}
$orderPage=$get('resources/experience/pages/sales/order-create.yaml');
if(!str_contains($orderPage,'cos_cuw_sales_order_new')||!str_contains($orderPage,'status: CONTRACTED'))
    throw new RuntimeException('Missing contracted native order form page.');
echo "CUW-E registered providers and canonical human command boundary PASS.\n";
