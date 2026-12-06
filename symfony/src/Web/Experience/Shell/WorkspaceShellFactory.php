<?php

declare(strict_types=1);

namespace App\Web\Experience\Shell;

use App\Application\Identity\Service\CompanyWorkspaceService;
use App\Security\CompanyTenantPolicy;
use App\Web\Experience\Extension\Model\WebExtensionContext;
use App\Web\Experience\Extension\ProviderBackedShellNavigation;
use Kernel\Tenant\Model\TenantContext;

final readonly class WorkspaceShellFactory
{
    public function __construct(private ProviderBackedShellNavigation $navigation, private ?CompanyWorkspaceService $companies = null)
    {
    }

    /**
     * @param list<ShellBreadcrumb> $breadcrumbs
     */
    public function create(
        TenantContext $tenant,
        WebExtensionContext $context,
        string $title,
        array $breadcrumbs = [],
        bool $aiAvailable = true,
        ShellConnectionState $connectionState = ShellConnectionState::Live,
    ): ShellViewModel {
        $navigation = $this->navigation->compose($context);
        $role = ucfirst($tenant->role()->value());
        $userId = $tenant->userId()->value();
        $tenantLabel = $tenant->organizationId()->value();
        if (CompanyTenantPolicy::selfService($tenantLabel)) {
            try { $tenantLabel = $this->companies?->company($tenantLabel)['name'] ?? $tenantLabel; }
            catch (\Throwable) { /* keep verified tenant ID if metadata is unavailable */ }
        }

        return new ShellViewModel(
            title: $title,
            tenantLabel: mb_substr((string)$tenantLabel,0,80),
            userLabel: $role . ' #' . $userId,
            userInitials: strtoupper(substr($role, 0, 2)),
            activeSection: $context->activeSection,
            primaryNavigation: $navigation['primary'],
            utilityNavigation: $navigation['utility'],
            breadcrumbs: $breadcrumbs,
            commands: $navigation['commands'],
            connectionState: $connectionState,
            aiAvailable: $aiAvailable,
        );
    }
}
