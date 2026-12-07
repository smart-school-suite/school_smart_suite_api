<?php

namespace App\Http\Middleware\Authorization;

use App\Exceptions\AppException;
use App\Models\Schooladmin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A school administrator may pass only with one of the route's permissions,
 * from their roles or granted to them directly. Super admins always pass
 * (Gate::before in AppServiceProvider).
 *
 * Which school's data they reach is not decided here: IdentifyTenant and the
 * services scope every query to the administrator's own branch.
 *
 * Use App\Support\Authorization\AdminCan to attach it to a route.
 */
class AuthorizeAdminPermission
{
    public const ALIAS = 'admin.can';
    public const ADMINS_ONLY = 'admins-only';

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $adminsOnly = in_array(self::ADMINS_ONLY, $permissions, true);
        $permissions = array_values(array_diff($permissions, [self::ADMINS_ONLY]));
        $user = $request->user();

        if ($user instanceof Schooladmin) {
            if ($permissions !== [] && !$user->canAny($permissions)) {
                throw new AppException(
                    "You don't have permission to do this.",
                    403,
                    'Permission Required',
                    'Your account does not have the permission this action needs. Ask a super admin of your school to grant it to you.'
                );
            }

            return $next($request);
        }

        if ($adminsOnly) {
            throw new AppException(
                'Only school administrators can do this.',
                403,
                'Not Allowed',
                'This action is only available to school administrators.'
            );
        }

        return $next($request);
    }
}
