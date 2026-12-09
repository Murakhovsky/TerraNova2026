<?php

declare(strict_types=1);

namespace App\Web\Experience\Shell;

use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Kernel\Tenant\Model\TenantPermissions;
use Kernel\Tenant\Model\TenantContext;
use App\Web\Experience\Extension\Model\WebExtensionContext;

final readonly class CoreCommandCatalog
{
    public function __construct(private ?TenantContextProviderInterface $tenants = null) {}

    private function actor(WebExtensionContext $context): ?TenantContext
    {
        $actor = $this->tenants?->current();
        return $actor !== null
            && $actor->organizationId()->value() === $context->organizationId
            && $actor->role()->value() === $context->role ? $actor : null;
    }

    public function matchesActor(WebExtensionContext $context): bool
    {
        return $this->actor($context) !== null;
    }

    public function canOpenCore(WebExtensionContext $context): bool
    {
        $actor = $this->actor($context);
        return $actor !== null && $actor->isManager() && $actor->allows(TenantPermissions::ACCESS);
    }

    public function canOpenOperations(WebExtensionContext $context): bool
    {
        return $this->canOpenCore($context)
            && $this->actor($context)?->allows(TenantPermissions::MANAGE) === true;
    }

    /** @return list<ShellCommandItem> */
    public function commands(WebExtensionContext $context): array
    {
        $commands = [];
        if ($this->canOpenCore($context)) {
            $commands = [
                new ShellCommandItem('core.home', 'nav.home', '/admin', 'command', 'Core'),
                new ShellCommandItem('core.cos', 'nav.expert', '/cos/control-center', 'command', 'Core'),
                new ShellCommandItem('core.analytics', 'nav.insights', '/admin/analytics', 'command', 'Core'),
                new ShellCommandItem('core.administration', 'Open Administration', '/admin/administration', 'command', 'Core'),
            ];
        }
        if ($this->canOpenOperations($context)) {
            $commands[] = new ShellCommandItem('core.unified', 'nav.workspaces', '/workspace/unified', 'navigation', 'Workspace');
            $commands[] = new ShellCommandItem('core.operations', 'nav.operations', '/workspace/operations', 'navigation', 'Workspace');
            $commands[] = new ShellCommandItem('core.my-work', 'nav.my_work', '/workspace/my-work', 'navigation', 'Workspace');
        }


        if ($this->canOpenOperations($context)) {
            $commands[] = new ShellCommandItem(
                'core.engineering',
                'Open Engineering Workflows',
                '/admin/engineering',
                'command',
                'Admin',
            );
        }

        if ($this->canOpenCore($context) && $context->role === 'admin') {
            $commands[] = new ShellCommandItem(
                'core.users',
                'Open User Administration',
                '/admin/users',
                'command',
                'Admin',
            );
        }

        return $commands;
    }
}
