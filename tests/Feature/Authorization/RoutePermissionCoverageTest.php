<?php

namespace Tests\Feature\Authorization;

use App\Constant\Authorization\PermissionRegistry;
use App\Constant\System\Guards;
use App\Http\Middleware\Authorization\AuthorizeAdminPermission;
use App\Http\Middleware\Authorization\AuthorizePlatformAdmin;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every signed-in route states who may call it: a permission
 * (AdminCan::of / only), anyone signed in (AdminCan::anyone) or platform
 * administrators (AdminCan::platform). A new route without one fails here.
 */
class RoutePermissionCoverageTest extends TestCase
{
    public function test_every_authenticated_route_declares_its_authorization(): void
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (!in_array('auth:sanctum', $middleware, true)) {
                continue;
            }
            $declared = collect($middleware)->contains(fn ($m) => is_string($m) && (
                $m === AuthorizeAdminPermission::ALIAS
                || str_starts_with($m, AuthorizeAdminPermission::ALIAS . ':')
                || $m === AuthorizePlatformAdmin::ALIAS
            ));
            if (!$declared) {
                $missing[] = implode('|', $route->methods()) . ' ' . $route->uri();
            }
        }

        $this->assertSame([], $missing, 'Routes without AdminCan::of/only/anyone/platform');
    }

    public function test_every_route_permission_is_in_the_registry(): void
    {
        $unknown = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $m) {
                if (!is_string($m) || !str_starts_with($m, AuthorizeAdminPermission::ALIAS . ':')) {
                    continue;
                }
                $names = explode(',', substr($m, strlen(AuthorizeAdminPermission::ALIAS) + 1));
                foreach (array_diff($names, [AuthorizeAdminPermission::ADMINS_ONLY]) as $name) {
                    if (!PermissionRegistry::has($name, Guards::SCHOOL_ADMIN)) {
                        $unknown[] = $route->uri() . ' => ' . $name;
                    }
                }
            }
        }

        $this->assertSame([], $unknown);
    }

    public function test_role_and_access_routes_are_for_administrators_only(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (!preg_match('#^api/v1/(role|permission)(/|$)#', $route->uri())) {
                continue;
            }
            $check = collect($route->gatherMiddleware())
                ->first(fn ($m) => is_string($m) && str_starts_with($m, AuthorizeAdminPermission::ALIAS));
            $this->assertNotNull($check, $route->uri());
            $this->assertStringContainsString(AuthorizeAdminPermission::ADMINS_ONLY, $check, $route->uri());
        }
    }
}
