<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    /**
     * Named rate limits, each with its own counter. (Unnamed "throttle:N,M" limits share
     * one counter per client IP across every route, so kiosk polling would have used up
     * the registration and credential-offer allowance.)
     */
    public function boot(): void
    {
        // Kiosk polling: per terminal (its bearer token), not per network address.
        RateLimiter::for('kiosk', fn (Request $request) => Limit::perMinute(120)
            ->by('kiosk|'.hash('sha256', (string) $request->bearerToken())));
        RateLimiter::for('registration', fn (Request $request) => Limit::perHour(5)
            ->by('registration|'.$request->ip()));
        RateLimiter::for('credential-offer', fn (Request $request) => Limit::perMinutes(10, 5)
            ->by('credential-offer|'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('payroll-upload', fn (Request $request) => Limit::perHour(30)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('entra', fn (Request $request) => Limit::perMinute(20)
            ->by('entra|'.$request->ip()));
    }
}
