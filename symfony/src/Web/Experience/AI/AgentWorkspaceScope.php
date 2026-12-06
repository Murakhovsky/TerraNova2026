<?php
declare(strict_types=1);

namespace App\Web\Experience\AI;

use App\Web\Experience\Extension\Model\WorkspaceDefinition;
use App\Web\Experience\Model\EntityRef;
use Kernel\Agent\AgentRunProjection;
use Kernel\Tenant\Model\TenantContext;

final class AgentWorkspaceScope
{
    public static function permitsEntity(WorkspaceDefinition $workspace, ?EntityRef $entity): bool
    {
        if ($entity === null) {
            return true;
        }

        // The Marketing WebExtension's canonical entity type is marketing.campaign.
        // Hermes' existing subject type is marketing_campaign. Only the exact
        // Marketing campaign collection may bridge these two representations.
        if ($workspace->id === 'marketing.campaigns'
            && in_array($workspace->entityType, [null, 'marketing.campaign'], true)
            && $entity->type === 'marketing_campaign') {
            return true;
        }
        return $workspace->entityType !== null && $workspace->entityType === $entity->type;
    }

    public static function permitsRun(TenantContext $actor, ?EntityRef $entity, AgentRunProjection $run): bool
    {
        if (!AgentWorkspaceAccess::allows($actor) || $run->organizationId !== $actor->organizationId()->value()) {
            return false;
        }
        if ($entity === null) {
            return true;
        }

        // Match the existing canonical read model's legacy subject alias, never another ID.
        $parts = explode('.', $entity->type);
        return $run->subjectId === $entity->id
            && in_array($run->subjectType, [$entity->type, end($parts)], true);
    }
}
