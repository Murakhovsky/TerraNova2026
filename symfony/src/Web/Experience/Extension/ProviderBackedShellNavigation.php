<?php

declare(strict_types=1);

namespace App\Web\Experience\Extension;

use App\Security\CompanyTenantPolicy;
use App\Web\Experience\Extension\Model\NavigationContribution;
use App\Web\Experience\Extension\Model\WebExtensionContext;
use App\Web\Experience\Shell\CoreCommandCatalog;
use App\Web\Experience\Shell\ShellCommandItem;
use App\Web\Experience\Shell\ShellNavigationItem;

final readonly class ProviderBackedShellNavigation
{
    public function __construct(
        private WebExtensionCatalog $extensions,
        private CoreCommandCatalog $coreCommands,
    ) {
    }

    /**
     * @return array{
     *   primary:list<ShellNavigationItem>,
     *   utility:list<ShellNavigationItem>,
     *   commands:list<ShellCommandItem>
     * }
     */
    public function compose(WebExtensionContext $context): array
    {
        if (!$this->coreCommands->matchesActor($context)) {
            return ['primary' => [], 'utility' => [], 'commands' => []];
        }

        $manager = $this->coreCommands->canOpenCore($context);
        $managedWorkspace = $this->coreCommands->canOpenOperations($context);
        // Until a provider exposes a verified narrower discovery policy, only
        // the authenticated managed workspace may enumerate business links.
        $extensions = $managedWorkspace ? $this->extensions->forContext($context) : null;
        $platform = !CompanyTenantPolicy::selfService($context->organizationId);
        $contributions = [];
        if ($manager) {
            $contributions[] = new NavigationContribution('home', 'nav.home', '/admin', 'HM', 0);
            $contributions[] = new NavigationContribution('cos', 'nav.expert', '/cos/control-center', 'OS', 80, $platform ? 'administration' : null);
            if (!$platform) $contributions[] = new NavigationContribution('cos-overview', 'Overview', '/cos/control-center', priority: 10, parentKey: 'cos');
            $contributions[] = new NavigationContribution('architecture', 'Architecture', '/cos/architecture', priority: 30, parentKey: $platform ? 'administration' : 'cos');
            $contributions[] = new NavigationContribution('analytics', 'nav.insights', '/admin/analytics', 'AN', 4);
            $contributions[] = new NavigationContribution('administration', 'Administration', '/admin/administration', 'AD', 70);
            $contributions[] = new NavigationContribution('content', 'Content', '/admin/content', priority: 60, parentKey: 'administration');
            $contributions[] = new NavigationContribution('experience', 'Experience & Quality', '/admin/experience', priority: 70, parentKey: 'administration');
            if ($managedWorkspace) {
                $contributions[] = new NavigationContribution('engineering', 'Engineering', '/admin/engineering', priority: 30, parentKey: 'administration');
            }
        }
        if ($managedWorkspace) {
            $contributions[] = new NavigationContribution('workspaces', 'nav.workspaces', '/workspace/unified', 'WS', 2);
            $contributions[] = new NavigationContribution('unified', 'nav.workspace_home', '/workspace/unified', priority: 10, parentKey: 'workspaces');
            $contributions[] = new NavigationContribution('unified-actions', 'nav.actions', '/workspace/unified/actions', priority: 20, parentKey: 'workspaces');
            $contributions[] = new NavigationContribution('unified-property', 'nav.property_query', '/workspace/unified/property', priority: 30, parentKey: 'workspaces');
            $contributions[] = new NavigationContribution('operations', 'nav.my_work', '/workspace/my-work', 'OP', 1);
            $contributions[] = new NavigationContribution('operations-center', 'nav.operations', '/workspace/operations', priority: 10, parentKey: 'operations');
            $contributions[] = new NavigationContribution('goals', 'nav.goals', '/workspace/goals', 'GL', 3);
            $contributions[] = new NavigationContribution('ai-workspace', 'nav.ai', '/workspace/ai?view=workspace', 'AI', 5);
            $contributions[] = new NavigationContribution('capability-library', 'nav.capabilities', '/workspace/capabilities', 'CP', 6);
            $contributions[] = new NavigationContribution('capability-intents', 'nav.intents', '/workspace/capabilities/intents', priority: 40, parentKey: 'workspaces');
            $contributions[] = new NavigationContribution('workspace-map', 'nav.map', '/workspace/navigation', priority: 50, parentKey: 'workspaces');
        }
        if ($manager && $context->role === 'admin') {
            $contributions[] = new NavigationContribution('settings', 'General Settings', '/admin/settings', 'ST', 90, 'administration');
            $contributions[] = new NavigationContribution('llm-settings', 'AI & LLM', '/admin/settings/llm', priority: 20, parentKey: 'administration');
            $contributions[] = new NavigationContribution('users', 'Users', '/admin/users', priority: 10, parentKey: 'administration');
        }

        foreach ($extensions?->navigation() ?? [] as $entry) {
            if ($platform && in_array($entry->key, ['diagnostics', 'sales-admin'], true)) {
                $entry = new NavigationContribution($entry->key, $entry->label, $entry->path, $entry->glyph, $entry->priority, 'administration');
            }
            $contributions[] = $entry;
        }

        $contributions=array_values(array_filter($contributions,
            static fn(NavigationContribution $item): bool=>CompanyTenantPolicy::permitsPath($context->organizationId,$item->path)));
        $primary = $this->buildTree($contributions, $context);
        $utility = [
            new ShellNavigationItem(
                'cabinet',
                'Cabinet',
                '/cabinet',
                'ME',
                $context->activeItem === 'cabinet',
            ),
            new ShellNavigationItem(
                'access',
                CompanyTenantPolicy::selfService($context->organizationId) ? 'company.entry_nav' : 'Access',
                '/account/access',
                'AC',
                $context->activeItem === 'access',
            ),
        ];

        $commands = [
            ...$this->coreCommands->commands($context),
            ...($extensions?->commands() ?? []),
        ];

        $commands=array_values(array_filter($commands,
            static fn(ShellCommandItem $command): bool=>CompanyTenantPolicy::permitsPath($context->organizationId,$command->path)));

        // Every discoverable destination is available through the same command palette.
        $known = array_fill_keys(array_map(static fn (ShellCommandItem $command): string => $command->path, $commands), true);
        foreach ([...$primary, ...$utility] as $item) {
            foreach ([$item, ...$item->children] as $entry) {
                if (isset($known[$entry->path])) continue;
                $commands[] = new ShellCommandItem('navigate.' . $entry->key, $entry->label, $entry->path);
                $known[$entry->path] = true;
            }
        }

        return [
            'primary' => $primary,
            'utility' => $utility,
            'commands' => $commands,
        ];
    }

    /**
     * @param list<NavigationContribution> $contributions
     * @return list<ShellNavigationItem>
     */
    private function buildTree(array $contributions, WebExtensionContext $context): array
    {
        $roots = [];
        $children = [];

        foreach ($contributions as $contribution) {
            if ($contribution->parentKey === null) {
                $roots[] = $contribution;
                continue;
            }

            $children[$contribution->parentKey][] = $contribution;
        }

        usort(
            $roots,
            static fn (NavigationContribution $left, NavigationContribution $right): int
                => [$left->priority, $left->key] <=> [$right->priority, $right->key],
        );

        $items = [];

        foreach ($roots as $root) {
            $childContributions = $children[$root->key] ?? [];
            usort(
                $childContributions,
                static fn (NavigationContribution $left, NavigationContribution $right): int
                    => [$left->priority, $left->key] <=> [$right->priority, $right->key],
            );

            $childItems = array_map(
                fn (NavigationContribution $child): ShellNavigationItem => new ShellNavigationItem(
                    $child->key,
                    $child->label,
                    $child->path,
                    $child->glyph,
                    $context->activeItem === $child->key,
                ),
                $childContributions,
            );

            $items[] = new ShellNavigationItem(
                $root->key,
                $root->label,
                $root->path,
                $root->glyph,
                $context->activeSection === $root->key || $context->activeItem === $root->key
                    || in_array(true, array_map(static fn (ShellNavigationItem $child): bool => $child->active, $childItems), true),
                $childItems,
            );
        }

        return $items;
    }
}
