<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Query\Builder;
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
        /*
         * whereInList: "column in (list)" for employee numbers, however long the list. SQL Server
         * allows at most 2100 parameters in one query, and a ministry can have thousands of staff,
         * so a long list goes as one JSON parameter that OPENJSON unpacks. (The WITH column takes
         * the database collation, so it compares with the column without a collation conflict.)
         */
        Builder::macro('whereInList', function (string $column, array $values, string $boolean = 'and') {
            /** @var Builder $this */
            $values = array_values(array_unique(array_map('strval', $values)));
            if (count($values) <= 500 || $this->getConnection()->getDriverName() !== 'sqlsrv') {
                return $this->whereIn($column, $values ?: [''], $boolean);
            }

            return $this->whereRaw($this->getGrammar()->wrap($column)
                ." in (select [v] from openjson(?) with ([v] nvarchar(100) '$'))", [json_encode($values)], $boolean);
        });
        Builder::macro('orWhereInList', fn (string $column, array $values) => $this->whereInList($column, $values, 'or'));

        // Kiosk polling: per terminal (its bearer token), not per network address.
        RateLimiter::for('kiosk', fn (Request $request) => Limit::perMinute(120)
            ->by('kiosk|'.hash('sha256', (string) $request->bearerToken())));
        RateLimiter::for('registration', fn (Request $request) => Limit::perHour(5)
            ->by('registration|'.$request->ip()));
        RateLimiter::for('credential-offer', fn (Request $request) => Limit::perMinutes(10, 5)
            ->by('credential-offer|'.($request->user()?->id ?? $request->ip())));
        // Own web clock-in and clock-out: a few presses a minute is plenty.
        RateLimiter::for('web-clock', fn (Request $request) => Limit::perMinute(10)->by('web-clock|'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('wallet-app', fn (Request $request) => Limit::perMinute(60)->by('wallet-app|'.$request->ip()));
        RateLimiter::for('payroll-upload', fn (Request $request) => Limit::perHour(30)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('calendar-sync', fn (Request $request) => Limit::perMinute(12)->by('calendar-sync|'.$request->user()?->id));
        RateLimiter::for('calendar-title', fn (Request $request) => Limit::perMinute(30)->by('calendar-title|'.$request->user()?->id));
        RateLimiter::for('entra', fn (Request $request) => Limit::perMinute(20)
            ->by('entra|'.$request->ip()));
    }
}
