<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\RateLimiter;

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
        RateLimiter::for('usage', function (Request $request) {
            $customerId = Auth::guard('customer')->id();

            return [
                Limit::perMinute(120)->by(
                    $customerId ? 'usage-customer:'.$customerId : 'usage-ip:'.$request->ip(),
                ),
                Limit::perMinute(1200)->by('usage-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('customer-api', function (Request $request) {
            $customerId = Auth::guard('customer')->id();

            return Limit::perMinute(120)->by(
                $customerId ? 'customer-api:'.$customerId : 'customer-api-ip:'.$request->ip(),
            );
        });

        RateLimiter::for('customer-token-login', function (Request $request) {
            return Limit::perMinute(6)->by('customer-token-login:'.$request->ip());
        });
    }
}
