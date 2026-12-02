<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by($request->ip().'|'.strtolower((string) $request->input('email'))));
        RateLimiter::for('buyer-login', fn (Request $request) => Limit::perMinute(5)->by($request->ip().'|'.(string) $request->input('phone_number')));
        RateLimiter::for('registration', fn (Request $request) => Limit::perHour(10)->by($request->ip()));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perHour(5)->by($request->ip().'|'.preg_replace('/\D+/', '', (string) $request->input('phone_number'))));
        RateLimiter::for('password-reset-verify', fn (Request $request) => Limit::perMinute(10)
            ->by($request->ip().'|'.preg_replace('/\D+/', '', (string) $request->input('phone_number'))));
        RateLimiter::for('orders', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
        RateLimiter::for('reports', fn (Request $request) => Limit::perHour(5)->by($request->ip()));
        RateLimiter::for('tracking', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('admin-login', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by($request->ip().'|'.strtolower((string) $request->input('email'))),
            Limit::perHour(20)->by($request->ip()),
        ]);
        RateLimiter::for('admin-bootstrap-status', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('admin-bootstrap', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by($request->ip().'|'.strtolower((string) $request->input('email'))),
            Limit::perHour(10)->by($request->ip()),
        ]);
        RateLimiter::for('admin-invite', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by($request->ip().'|'.preg_replace('/\D+/', '', (string) $request->input('phone'))),
            Limit::perHour(20)->by($request->ip()),
        ]);
        RateLimiter::for('admin-otp-verify', fn (Request $request) => Limit::perMinute(10)
            ->by($request->ip().'|'.(string) $request->input('challenge_id')));
        RateLimiter::for('otp-send', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by('phone|'.(string) $request->input('phone')),
            Limit::perHour(20)->by('ip|'.$request->ip()),
        ]);
        RateLimiter::for('otp-verify', fn (Request $request) => Limit::perMinute(5)->by($request->ip().'|'.(string) $request->input('phone')));

        // Force CORS headers for API requests.
        // This is necessary because your CORS middleware must run even when
        // exceptions happen (like 500 responses).
        $this->app->afterResolving(\Illuminate\Routing\Router::class, function ($router) {
            $router->middlewareGroup('api', array_merge($router->getMiddlewareGroup('api') ?? [], [
                \App\Http\Middleware\Cors::class,
            ]));
        });

        ResetPassword::createUrlUsing(function ($user, string $token){
            return config('app.frontend_url')."/reset-password"."?token={$token}"."&phone=".urlencode($user->phone_number);
        });
    }
}
