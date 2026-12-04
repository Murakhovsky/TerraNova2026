<?php
declare(strict_types=1);

use App\Application\Identity\Service\AccountAuthenticationService;
use App\Application\Identity\Service\CompanyWorkspaceService;
use App\Infrastructure\Module\PdoModuleLifecycleRepository;
use App\Infrastructure\Module\PdoModuleStateRepository;
use App\Infrastructure\Persistence\MySql\MysqlIdentityRepository;
use App\Security\CompanyTenantPolicy;
use App\Security\RoleTenantPermissionResolver;
use Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesWorkspaceScope;
use Domains\Sales\Infrastructure\Persistence\MySql\MysqlSalesAccessControl;
use Infrastructure\Platform\Persistence\MySql\Audit\MysqlAuditRepository;
use Infrastructure\Platform\Persistence\Pdo\PdoConnection;
use Kernel\Module\ActiveModuleResolver;
use Kernel\Module\ModuleCatalog;
use Kernel\Module\ModuleLifecycleManager;
use Kernel\Module\ModuleManifest;
use Kernel\Shared\Domain\OrganizationId;
use Kernel\Shared\Domain\UserId;
use Kernel\Tenant\Model\TenantContext;

if (getenv('COS_TEST_COMPANY_WORKSPACE')!=='1') throw new RuntimeException('Disposable MySQL fixture required.');
$root=dirname(__DIR__,2);
require $root.'/symfony/vendor/autoload.php';
$pdo=new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
    getenv('DB_HOST')?:'127.0.0.1',getenv('DB_PORT')?:'3306',getenv('DB_DATABASE')?:'cos'),
    getenv('DB_USERNAME')?:'cos',getenv('DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db=new PdoConnection($pdo);
$accounts=new AccountAuthenticationService($db,'default');
$catalog=new ModuleCatalog([new ModuleManifest('p0_fixture','Fixture','1.0.0')]);
$states=new PdoModuleStateRepository($pdo);
$installations=new PdoModuleLifecycleRepository($pdo);
$modules=new ActiveModuleResolver($catalog,$states,$installations);
$companies=new CompanyWorkspaceService($db,new MysqlAuditRepository($pdo),$catalog,$states,$installations);
$identities=new MysqlIdentityRepository($pdo);
$permissions=new RoleTenantPermissionResolver();
$token=bin2hex(random_bytes(6));
$users=[];$org=null;
$assert=static function(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);};
$deny=static function(callable $attempt,string $message):void {
    try {$attempt();}catch(DomainException){return;}throw new RuntimeException($message);
};
$execute=static function(string $sql,array $params)use($pdo):void {$s=$pdo->prepare($sql);$s->execute($params);};
$context=static function(int $id,string $org)use($identities,$permissions):TenantContext{
    $identity=$identities->resolve(UserId::fromString((string)$id),OrganizationId::fromString($org));
    if($identity===null)throw new RuntimeException('Membership unavailable.');
    return new TenantContext($identity->userId(),$identity->organizationId(),$identity->role(),$permissions->permissionsFor($identity));
};
try {
    foreach(['owner','employee','outsider'] as $role){
        $result=$accounts->register(['full_name'=>'CI '.$role,'email'=>$role.'-'.$token.'@example.test',
            'password'=>'Ci-Company-Password-abcdef123','password_repeat'=>'Ci-Company-Password-abcdef123','role'=>'buyer']);
        $assert(($result['ok']??false)===true,'Registration failed');
        $users[$role]=(int)$result['user']['id'];
    }
    $ownerHome=$context($users['owner'],'default');
    $employeeHome=$context($users['employee'],'default');
    $outside=$context($users['outsider'],'default');
    $key=bin2hex(random_bytes(16));
    $org=$companies->create($ownerHome,'P0 Company '.$token,'Europe/Kiev',$key);
    $assert($companies->create($ownerHome,'P0 Company '.$token,'Europe/Kiev',$key)===$org,'Duplicate creation');
    $assert($org!=='default'&&$companies->selectable($users['owner'],$org),'Owner membership missing');
    $assert(!$companies->selectable($users['employee'],$org)&&!$companies->selectable($users['outsider'],$org),'Foreign membership visible');
    $entry=new AccountAuthenticationService($db,$org);
    $employeeCredentials=['email'=>'employee-'.$token.'@example.test','password'=>'Ci-Company-Password-abcdef123'];
    $assert(($entry->authenticate($employeeCredentials)['ok']??false)===false,'Foreign entry accepted credentials without membership');
    $assert(($entry->authenticate(['email'=>'outsider-'.$token.'@example.test','password'=>'Ci-Company-Password-abcdef123'])['ok']??false)===false,'Foreign entry accepted unrelated account');

    $owner=$context($users['owner'],$org);
    $assert($owner->isAdmin()&&!$ownerHome->isAdmin(),'Tenant admin leaked to home account');
    $assert(!CompanyTenantPolicy::permitsPath($org,'/admin/engineering')&&!CompanyTenantPolicy::permitsPath($org,'/api/engineering/features'),'Company user gained deployment authority');
    $assert(CompanyTenantPolicy::permitsPath($org,'/product-management'),'Business workspace blocked');
    $assert(!$modules->isEnabled($org,'p0_fixture')&&!$modules->isInstalled($org,'p0_fixture'),'New company inherited legacy module defaults');
    $lifecycle=new ModuleLifecycleManager($catalog,$states,$installations);
    $lifecycle->enable($org,'p0_fixture');
    $assert($modules->isEnabled($org,'p0_fixture'),'Canonical activation failed');
    $lifecycle->disable($org,'p0_fixture');
    $assert(!$modules->isEnabled($org,'p0_fixture'),'Canonical deactivation failed');
    $companies->configure($owner,'Updated '.$token,'UTC');
    $assert($companies->company($org)['name']==='Updated '.$token,'Company profile did not persist');
    $code=$companies->invite($owner,'employee-'.$token.'@example.test','manager');
    $deny(fn()=>$companies->invite($owner,'employee-'.$token.'@example.test','manager'),'Duplicate pending invitation');
    $deny(fn()=>$companies->accept($outside,$code),'Foreign account accepted invitation');
    $assert($companies->accept($employeeHome,$code)===$org,'Invitation acceptance failed');
    $deny(fn()=>$companies->accept($employeeHome,$code),'Invite replay permitted');
    $employee=$context($users['employee'],$org);
    $inCompany=$entry->authenticate($employeeCredentials);
    $assert(($inCompany['ok']??false)===true&&$inCompany['user']['organization_id']===$org&&$inCompany['user']['organization_role']==='manager','Authorized tenant-specific login did not select the membership');
    $homeLogin=$accounts->authenticate($employeeCredentials);
    $assert(($homeLogin['ok']??false)===true&&$homeLogin['user']['organization_id']==='default'&&$homeLogin['user']['organization_role']==='buyer','Default entry inherited company role');

    $assert($employee->isManager()&&!$employee->isAdmin()&&!$employeeHome->isManager(),'Membership leaked permissions across tenants');
    $scope=new MysqlSalesWorkspaceScope($pdo,new MysqlSalesAccessControl($pdo));
    $assert($scope->resolve($org,$users['employee'],'self',null)===$users['employee'],'Sales ignored active non-home membership');
    $deny(fn()=>$companies->configure($employee,'Unauthorized','UTC'),'Manager configured company');
    $deny(fn()=>$companies->changeMember($owner,$users['owner'],'buyer','SUSPENDED'),'Owner could revoke own membership');
    $companies->changeMember($owner,$users['employee'],'buyer','ACTIVE');
    $assert(!$context($users['employee'],$org)->isManager(),'Role downgrade did not take effect');
    $companies->changeMember($owner,$users['employee'],'buyer','REVOKED');
    $assert(!$companies->selectable($users['employee'],$org),'Revoked company selectable');
    $assert(($entry->authenticate($employeeCredentials)['ok']??false)===false,'Revoked membership accepted tenant entry');

    $assert($identities->resolve(UserId::fromString((string)$users['employee']),OrganizationId::fromString($org))===null,'Revoked session still authenticated');
    $assert($accounts->hasActiveMembership($users['employee'],'default'),'Revocation leaked into home account');
    $assert(($accounts->authenticate(['email'=>'employee-'.$token.'@example.test','password'=>'Ci-Company-Password-abcdef123'])['ok']??false)===true,'Account cannot reauthenticate');
    echo "Company ownership, idempotent creation, activation, invitation, role, tenant switch and revocation MySQL acceptance PASS.\n";
} finally {
    if($org!==null){
        foreach(['cos_company_invitations','cos_company_ownership','cos_audit_log','cos_module_installations','cos_organization_modules','cos_organization_memberships'] as $table)
            $execute("DELETE FROM $table WHERE organization_id=?",[$org]);
        $execute('DELETE FROM cos_organizations WHERE id=?',[$org]);
    }
    foreach($users as $id)$execute('DELETE FROM tn_users WHERE id=?',[$id]);
}
