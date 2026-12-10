<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        RateLimiter::for('account-access', function (Request $request): array {
            $identity = $request->input('identifier', $request->input('email'));
            $key = is_string($identity) ? hash('sha256', mb_strtolower(trim($identity))) : 'unknown';
            $route = $request->route()->getName();

            return [
                Limit::perMinute(30)->by($route.'-ip-'.$request->ip()),
                Limit::perMinute(8)->by($route.'-identity-'.$key),
            ];
        });
    }
}
