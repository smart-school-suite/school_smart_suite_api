<?php

namespace App\Providers;

use App\Constant\Authorization\SystemRoles;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Spatie\Permission\Guard;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void {}

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Blade::anonymousComponentPath(resource_path('views/emails/components'), 'email');

        // Super admins may do everything, including what permissions added
        // later allow, without holding each permission (Spatie's recommended
        // approach). Returning null leaves the decision to the normal checks.
        Gate::before(function ($user) {
            if (!method_exists($user, 'hasRole')) {
                return null;
            }
            $superAdminRole = SystemRoles::SUPER_ADMINS[Guard::getDefaultName($user)] ?? null;

            return $superAdminRole !== null && $user->hasRole($superAdminRole) ? true : null;
        });
    }
}
