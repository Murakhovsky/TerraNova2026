<?php
declare(strict_types=1);

namespace App\Web\Experience\Shell;

use App\Web\Experience\Extension\Model\WebExtensionContext;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class WorkspaceNavigationController
{
    public function __construct(
        private TenantContextProviderInterface $tenants,
        private WorkspaceShellFactory $shells,
        private CoreCommandCatalog $commands,
        private Environment $twig,
    ) {}

    public function __invoke(): Response
    {
        $tenant = $this->tenants->current();
        if ($tenant === null) return new RedirectResponse('/auth/login');
        $context = new WebExtensionContext($tenant->organizationId()->value(), $tenant->role()->value(), activeSection: 'workspace-map', activeItem: 'workspace-map');
        if (!$this->commands->canOpenOperations($context)) return new Response('Forbidden', 403);
        $shell = $this->shells->create($tenant, $context, 'nav.map', [new ShellBreadcrumb('nav.map')]);
        return new Response($this->twig->render('experience/workspace/navigation.html.twig', ['shell' => $shell]), 200, [
            'Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
