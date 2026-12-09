<?php
declare(strict_types=1);

namespace App\Security;

/**
 * Tenant administrators are not platform operators. Self-service company IDs
 * are generated only by CompanyWorkspaceService. Keep deployment-wide
 * administration and engineering off that tenant boundary.
 */
final class CompanyTenantPolicy
{
    public static function selfService(string $organizationId): bool
    {
        return preg_match('/^company-[a-f0-9]{24}$/D',$organizationId)===1;
    }

    public static function permitsPath(string $organizationId,string $path): bool
    {
        if (!self::selfService($organizationId)) return true;
        return preg_match('#^/(?:admin/(?:administration|engineering|content|experience|diagnostics|settings|analytics|users|createUser|updateUser)(?:/|$)|api/engineering(?:/|$)|api/v1/(?:engineering|admin)(?:/|$)|dev(?:/|$)|cos/architecture(?:/|$))#',$path)!==1;
    }
}
