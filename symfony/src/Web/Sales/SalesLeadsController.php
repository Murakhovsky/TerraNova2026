<?php

declare(strict_types=1);

namespace App\Web\Sales;

use App\Application\Sales\Admin\SalesAdminQuery;
use App\Application\Sales\Query\ListSalesLeadsQuery;
use App\Web\Experience\Archetype\PageArchetype;
use App\Web\Experience\Archetype\PagePresentationFactory;
use App\Web\Experience\Extension\Model\WebExtensionContext;
use App\Web\Experience\Shell\ShellBreadcrumb;
use App\Web\Experience\Shell\WorkspaceShellFactory;
use Kernel\Application\Bus\QueryBusInterface;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Kernel\Tenant\Model\TenantContext;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Twig\Environment;

final readonly class SalesLeadsController
{
    public function __construct(
        private Environment $twig,
        private QueryBusInterface $queries,
        private \App\Security\SalesRequestScope $scope,
        private TenantContextProviderInterface $tenants,
        private WorkspaceShellFactory $shells,
        private PagePresentationFactory $pages,
        private SalesLeadsPresenter $presenter,
        private \App\Application\Capability\CanonicalCapabilityGateway $gateway,
        private \App\Security\SessionCsrfValidator $sessionCsrf,
    ) {
    }

    public function index(Request $request): Response
    {
        $tenant = $this->manager();
        if ($tenant instanceof Response) {
            return $tenant;
        }

        $filters = [
            'q' => trim((string) $request->query->get('q', '')),
            'status' => trim((string) $request->query->get('status', '')),
            'source' => trim((string) $request->query->get('source', '')),
        ];

        $context = new WebExtensionContext(
            organizationId: $tenant->organizationId()->value(),
            role: $tenant->role()->value(),
            surface: 'workspace',
            activeSection: 'sales',
            activeItem: 'leads',
        );
        $shell = $this->shells->create($tenant, $context, 'Lead List', [
            new ShellBreadcrumb('Workspace', '/admin'),
            new ShellBreadcrumb('Sales', '/sales/dashboard'),
            new ShellBreadcrumb('Leads'),
        ]);

        try {
            $data = $this->queries->ask(
                new ListSalesLeadsQuery($tenant->organizationId(), $request->query->all()),
            );
            $leads = $this->presenter->present(
                is_array($data) ? $data : [],
                $filters,
                $this->owners($tenant),
            );

            return $this->render([
                'shell' => $shell,
                'page' => $this->pages->create(
                    PageArchetype::Collection,
                    $this->patterns(),
                    $leads->state(),
                ),
                'leads' => $leads,
                'csrfToken' => $this->sessionCsrf->token($request),
                'createAvailable' => $this->canCreate($tenant),
                'leadKey' => 'cuw-'.bin2hex(random_bytes(16)),
            ]);
        } catch (Throwable $error) {
            error_log('sales.leads.read_failed ' . $error->getMessage());
            $leads = $this->presenter->present(
                [],
                $filters,
                [],
                'Lead List тимчасово недоступний. Деталі записано в лог.',
            );

            return $this->render([
                'shell' => $shell,
                'page' => $this->pages->create(
                    PageArchetype::Collection,
                    $this->patterns(),
                    'error',
                ),
                'leads' => $leads,
                'csrfToken' => $this->csrf($request),
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    private function canCreate(TenantContext $tenant): bool
    {
        try {
            return $tenant->allows(\Kernel\Tenant\Model\TenantPermissions::ACCESS)
                && $tenant->allows(\Kernel\Tenant\Model\TenantPermissions::MANAGE)
                && ($this->gateway->describe($tenant, 'sales.lead.create')['status'] ?? null) === 'direct_human';
        } catch (Throwable) {
            return false;
        }
    }

    public function create(Request $request): Response
    {
        $tenant = $this->manager();
        if ($tenant instanceof Response) return $tenant;
        if (!$this->sessionCsrf->isValid($request) || !$this->canCreate($tenant)) return new Response('Forbidden', 403);
        $key = (string) $request->request->get('idempotency_key', '');
        $name = trim((string) $request->request->get('full_name', ''));
        $phone = trim((string) $request->request->get('phone', ''));
        $email = trim((string) $request->request->get('email', ''));
        $message = trim((string) $request->request->get('message', ''));
        if (!preg_match('/^cuw-[a-f0-9]{32}$/D', $key) || $name === '' || mb_strlen($name) > 160
            || ($phone === '' && $email === '') || mb_strlen($phone) > 50
            || ($email !== '' && (mb_strlen($email) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL)))
            || mb_strlen($message) > 2000) {
            return new Response('Invalid lead details.', 422);
        }
        $input = ['full_name' => $name];
        if ($phone !== '') $input['phone'] = $phone;
        if ($email !== '') $input['email'] = $email;
        if ($message !== '') $input['message'] = $message;
        $trace = \Kernel\Observability\CorrelationId::generate()->value();
        try {
            // Canonical adapter verifies the native lead receipt and tenant identity.
            $result = $this->gateway->invoke($tenant, 'sales.lead.create', $input, 'human_ui', $key, $trace);
            $id = $result['lead_id'] ?? null;
            if (!is_int($id) || $id < 1) throw new \DomainException('Lead receipt unavailable.');
            return new RedirectResponse('/sales/leads/'.$id, 303);
        } catch (Throwable $error) {
            error_log('cos.sales.lead.create_unverified '.$error::class.' trace='.$trace);
            // No automatic retry or false success after an attempted dispatch.
            return new Response($this->twig->render('experience/unified/business/command_unverified.html.twig', [
                'shell' => $this->shells->create($tenant, new WebExtensionContext($tenant->organizationId()->value(), $tenant->role()->value(), 'workspace', 'sales', 'leads'), 'Lead List', [new ShellBreadcrumb('Leads', '/sales/leads')]),
                'trace' => $trace, 'back' => '/sales/leads',
            ]), 503, ['Cache-Control'=>'no-store, private','X-Robots-Tag'=>'noindex, nofollow']);
        }
    }

    private function manager(): TenantContext|Response
    {
        $tenant = $this->tenants->current();
        if ($tenant === null) {
            return new RedirectResponse('/auth/login');
        }
        if (!$tenant->isManager()) {
            return new Response('Forbidden', Response::HTTP_FORBIDDEN);
        }

        return $tenant;
    }

    /** @return list<array<string,mixed>> */
    private function owners(TenantContext $tenant): array
    {
        $users = $this->queries->ask(new SalesAdminQuery($tenant->organizationId(), 'team.users'));
        if (!is_array($users)) {
            return [];
        }

        return array_values(array_filter(
            $this->scope->ownerOptions($tenant->organizationId()->value(),$users),
            static fn (mixed $user): bool => is_array($user)
                && strtolower((string) ($user['status'] ?? '')) === 'active'
                && in_array(
                    strtolower((string) ($user['organization_role'] ?? $user['role'] ?? '')),
                    ['manager', 'admin'],
                    true,
                ),
        ));
    }

    private function csrf(Request $request): string
    {
        return $request->hasSession()
            ? (string) $request->getSession()->get('cos_csrf_token', '')
            : '';
    }

    /** @return list<string> */
    private function patterns(): array
    {
        return [
            'PageHeader',
            'FilterBar',
            'EntityList',
            'ActionBar',
            'EmptyState',
            'ErrorState',
        ];
    }

    /** @param array<string,mixed> $variables */
    private function render(array $variables, int $status = Response::HTTP_OK): Response
    {
        return new Response(
            $this->twig->render('experience/sales/leads.html.twig', $variables),
            $status,
            [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
                'X-Robots-Tag' => 'noindex, nofollow',
            ],
        );
    }
}
