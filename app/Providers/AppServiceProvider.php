<?php

namespace App\Providers;

use App\Notifications\Channels\FcmChannel;
use App\Services\Push\FcmPushGateway;
use App\Services\Push\NotificationCategories;
use App\Services\Push\PushGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Blade;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PushGateway::class, fn () => new FcmPushGateway(config('push')));
        $this->app->singleton(NotificationCategories::class, fn () => new NotificationCategories(config('push')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Blade::anonymousComponentPath(resource_path('views/emails/components'), 'email');

        // Notifications that list 'fcm' in via() (fee notifications…) failed
        // with "Driver [fcm] not supported" before this was registered.
        Notification::resolved(function (ChannelManager $channels) {
            $channels->extend('fcm', fn ($app) => $app->make(FcmChannel::class));
        });

        // Per user, not per "throttle:" middleware: that calls
        // getAuthIdentifier(), which Teacher (a plain Model) lacks.
        $perUser = fn (Request $request) => $request->user()
            ? class_basename($request->user()) . ':' . $request->user()->getKey()
            : $request->ip();
        RateLimiter::for('push-devices', fn (Request $request) => Limit::perMinute(30)->by($perUser($request)));
        RateLimiter::for('course-material-uploads', fn (Request $request) => Limit::perMinute(40)->by($perUser($request)));
        RateLimiter::for('course-material-downloads', fn (Request $request) => Limit::perMinute(60)->by($perUser($request)));
        RateLimiter::for('test-notifications', fn (Request $request) => Limit::perMinute(5)->by($perUser($request)));

        // App admin sign-in, code and password reset routes: stops guessing a
        // password or a 6-digit code, from one address or against one sign-in.
        RateLimiter::for('app-admin-auth', fn (Request $request) => array_filter([
            Limit::perMinute(20)->by('ip:' . $request->ip()),
            $request->header('X-OTP-Token')
                ? Limit::perMinute(5)->by('otp:' . $request->header('X-OTP-Token'))
                : null,
        ]));
    }
}
