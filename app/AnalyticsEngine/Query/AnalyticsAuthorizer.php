<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Context\TenantDirectory;
use App\Models\Edumanageadmin;
use App\Models\Schooladmin;

/**
 * Who may read what. Everything not listed here is refused.
 *
 *   platform admin   an app admin listed in ANALYTICS_PLATFORM_ADMIN_IDS: every scope
 *   tenant admin     a school admin listed in ANALYTICS_TENANT_ADMIN_IDS: their own
 *                    university and each of its branches
 *   branch admin     a school admin with BRANCH_PERMISSION: their own branch
 *
 * The two lists are configuration rather than permissions because the
 * application's own permissions cannot carry them: any signed-in user can
 * create an app admin, and the admins of a branch can grant each other any permission.
 */
class AnalyticsAuthorizer
{
    public const BRANCH_PERMISSION = 'schoolAdmin.systemAnalytics.view';
    private const GUARD = 'schooladmin'; // config/auth.php; Guards::SCHOOL_ADMIN is spelled differently

    public function __construct(private readonly TenantDirectory $tenants) {}

    public function allows(?object $user, AnalyticsScope $scope): bool
    {
        if ($user instanceof Edumanageadmin) {
            return in_array((string) $user->getKey(), config('analytics.access.platform_admin_ids'), true);
        }
        if (! $user instanceof Schooladmin || ! $user->school_branch_id) {
            return false;
        }

        $branch = (string) $user->school_branch_id;
        if ($scope->level === AnalyticsScope::BRANCH && $scope->id === $branch && $user->checkPermissionTo(self::BRANCH_PERMISSION, self::GUARD)) {
            return true;
        }
        if ($scope->level === AnalyticsScope::PLATFORM || ! in_array((string) $user->getKey(), config('analytics.access.tenant_admin_ids'), true)) {
            return false;
        }
        $tenant = $this->tenants->tenantOf($branch);

        return $tenant !== null && $tenant === ($scope->level === AnalyticsScope::TENANT ? $scope->id : $this->tenants->tenantOf($scope->id));
    }

    /** The university of the user's own branch. */
    public function ownTenant(object $user): ?string
    {
        return ($user->school_branch_id ?? null) ? $this->tenants->tenantOf((string) $user->school_branch_id) : null;
    }

    /** @return AnalyticsScope[] the scopes whose live channel the user may follow (a platform admin asks for others by id) */
    public function liveScopes(object $user): array
    {
        $scopes = [AnalyticsScope::platform()];
        if ($user instanceof Schooladmin && $user->school_branch_id) {
            $scopes = [AnalyticsScope::branch((string) $user->school_branch_id)];
            if (($tenant = $this->ownTenant($user)) !== null) {
                $scopes[] = AnalyticsScope::tenant($tenant);
            }
        }

        return array_values(array_filter($scopes, fn ($scope) => $this->allows($user, $scope)));
    }
}
