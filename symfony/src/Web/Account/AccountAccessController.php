<?php
declare(strict_types=1);

namespace App\Web\Account;

use App\Application\Identity\Service\CompanyWorkspaceService;
use App\Security\SessionCsrfValidator;
use App\Web\Experience\Extension\Model\WebExtensionContext;
use App\Web\Experience\Shell\ShellBreadcrumb;
use App\Web\Experience\Shell\WorkspaceShellFactory;
use DomainException;
use Kernel\Module\ActiveModuleResolver;
use Kernel\Module\ModuleControlService;
use Kernel\Module\ModuleCatalog;
use Kernel\Module\ModuleReadinessDiagnostic;
use Kernel\Observability\CorrelationId;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Kernel\Tenant\Model\TenantPermissions;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Twig\Environment;

final readonly class AccountAccessController
{
    public function __construct(
        private TenantContextProviderInterface $tenants,
        private WorkspaceShellFactory $shells,
        private Environment $twig,
        private CompanyWorkspaceService $companies,
        private ActiveModuleResolver $modules,
        private ModuleControlService $moduleControl,
        private ModuleCatalog $moduleCatalog,
        private ModuleReadinessDiagnostic $readiness,
        private SessionCsrfValidator $csrf,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant=$this->tenants->current();
        if ($tenant===null) return new RedirectResponse('/auth/login');
        $org=$tenant->organizationId()->value();
        $admin=$tenant->allows(TenantPermissions::ADMIN);
        $context=new WebExtensionContext($org,$tenant->role()->value(),'account','','access');
        $shell=$this->shells->create($tenant,$context,'Company · Доступ і дозволи',[
            new ShellBreadcrumb('Cabinet','/cabinet'),new ShellBreadcrumb('Company · Доступ і дозволи'),
        ]);
        $permissions=[];
        foreach (TenantPermissions::all() as $permission) {
            $permissions[]=['code'=>$permission,'allowed'=>$tenant->allows($permission)];
        }
        try {
            $company=$this->companies->company($org);
            $memberships=$this->companies->memberships((int)$tenant->userId()->value());
            $readiness=$admin?$this->readiness->diagnose($org):[];
            $readinessById=array_column($readiness['modules']??[],null,'id');
            $modules=array_map(function(array $module)use($readinessById,$readiness):array {
                $definition=$this->moduleCatalog->definition($module['id']);
                $diagnostic=$readinessById[$module['id']]??[];
                return $module+['runtime_available'=>$definition->contributions->runtimeModuleService!==null,
                    'readiness'=>$diagnostic['status']??null,
                    'schema_ready'=>($diagnostic['missing_migrations']??[])===[]&&($readiness['schema_status']??'AVAILABLE')==='AVAILABLE'];
            },$this->modules->describe($org));
            if (!$admin) $modules=array_values(array_filter($modules,static fn(array $m):bool=>$m['active']));
            $team=$admin?$this->companies->team($tenant):[];
            $invitations=$admin?$this->companies->invitations($tenant):[];
            $unavailable=false;
        } catch (Throwable $error) {
            error_log('company.workspace.read_failed '.$error::class);
            $company=null;$memberships=$modules=$team=$invitations=[];$unavailable=true;
        }
        $flash=$request->getSession()->getFlashBag();
        return new Response($this->twig->render('experience/account/access.html.twig',[
            'shell'=>$shell,'userId'=>$tenant->userId()->value(),'organizationId'=>$org,
            'role'=>$tenant->role()->value(),'permissions'=>$permissions,'company'=>$company,
            'memberships'=>$memberships,'modules'=>$modules,'team'=>$team,'invitations'=>$invitations,
            'admin'=>$admin,'roles'=>CompanyWorkspaceService::INVITABLE_ROLES,'unavailable'=>$unavailable,
            'csrfToken'=>$this->csrf->token($request),'creationKey'=>bin2hex(random_bytes(16)),
            'timezones'=>\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),
            'messages'=>$flash->get('company_success'),'errors'=>$flash->get('company_error'),
            'invitationCodes'=>$admin?$flash->get('company_invitation_'.$org):[],
        ]),$unavailable?503:200,[
            'Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store, private',
            'X-Robots-Tag'=>'noindex, nofollow',
        ]);
    }

    public function update(Request $request): Response
    {
        $actor=$this->tenants->current();
        if ($actor===null) return new RedirectResponse('/auth/login');
        if (!$this->csrf->isValid($request)) return new Response('Invalid CSRF token.',403);
        $org=$actor->organizationId()->value();
        $user=(int)$actor->userId()->value();
        $session=$request->getSession();
        $value=static fn(string $key):string=>trim((string)$request->request->get($key,''));
        $operation=$value('operation');
        $adminOperations=['configure','invite','revoke_invitation','change_member','enable_module','disable_module','upgrade_module'];
        if (in_array($operation,$adminOperations,true)&&!$actor->allows(TenantPermissions::ADMIN)) {
            return new Response('Company administrator required.',403);
        }
        try {
            $destination=null;
            $message='Зміни збережено.';
            switch ($operation) {
                case 'create':
                    $destination=$this->companies->create($actor,$value('name'),$value('timezone'),$value('creation_key'));
                    $message='Компанію створено. Виберіть потрібні Domains і запросіть учасників.';
                    break;
                case 'switch':
                    $destination=$value('organization_id');
                    $message='Компанію перемкнено.';
                    break;
                case 'configure':
                    $this->companies->configure($actor,$value('name'),$value('timezone'));
                    break;
                case 'invite':
                    $code=$this->companies->invite($actor,$value('email'),$value('role'));
                    $session->getFlashBag()->add('company_invitation_'.$org,$code);
                    $message='Запрошення створено. Передайте код одержувачу захищеним каналом.';
                    break;
                case 'accept':
                    $destination=$this->companies->accept($actor,$value('invitation_code'));
                    $message='Запрошення прийнято. Ви перейшли до компанії.';
                    break;
                case 'revoke_invitation':
                    $this->companies->revokeInvitation($actor,$value('invitation_id'));
                    break;
                case 'change_member':
                    if (!ctype_digit($value('member_id'))) throw new DomainException('Invalid member.');
                    $this->companies->changeMember($actor,(int)$value('member_id'),$value('role'),$value('status'));
                    break;
                case 'enable_module':
                case 'disable_module':
                case 'upgrade_module':
                    $moduleId=$value('module_id');
                    if (!preg_match('/^[a-z][a-z0-9_]*$/D',$moduleId)) throw new DomainException('Invalid module.');
                    $module=$this->modules->describeModule($org,$moduleId);
                    if ($operation==='enable_module'&&$this->moduleCatalog->definition($moduleId)->contributions->runtimeModuleService===null) throw new DomainException('Цей Domain ще не має виконуваного runtime.');
                    $arguments=[$org,$moduleId,(string)$user,CorrelationId::generate()->value(),'Company settings'];
                    if ($operation==='enable_module'&&!$module['active']) $this->moduleControl->enable(...$arguments);
                    if ($operation==='disable_module'&&$module['configured_enabled']) $this->moduleControl->disable(...$arguments);
                    if ($operation==='upgrade_module'&&$module['installed']&&!$module['current']) $this->moduleControl->upgrade(...$arguments);
                    $message='Стан Domain оновлено. Навігація відповідає активному стану.';
                    break;
                default:
                    return new Response('Unsupported company operation.',400);
            }
            if ($destination!==null) {
                if (!$this->companies->selectable($user,$destination)) return new Response('Membership unavailable.',403);
                if ($destination!==$org) {
                    // Do not carry pending invitation secrets or stale CSRF tokens across tenants.
                    $session->getFlashBag()->clear();
                    $session->migrate(true);
                    $session->set('cos_organization_id',$destination);
                    $session->set('cos_csrf_token',bin2hex(random_bytes(32)));
                }
            }
            $session->getFlashBag()->add('company_success',$message);
        } catch (DomainException $error) {
            $session->getFlashBag()->add('company_error',$error->getMessage());
        } catch (\RuntimeException|\InvalidArgumentException $error) {
            // Domain lifecycle rejection can include dependency details. DB/provider
            // exceptions must not be displayed as raw infrastructure errors.
            error_log('company.workspace.rejected '.$error::class);
            $session->getFlashBag()->add('company_error','Зміна недоступна. Перевірте залежності, права та поточний стан.');
        } catch (Throwable $error) {
            error_log('company.workspace.write_failed '.$error::class);
            $session->getFlashBag()->add('company_error','Не вдалося підтвердити результат. Перевірте актуальний стан перед повтором.');
        }
        return new RedirectResponse('/account/access',303);
    }
}
