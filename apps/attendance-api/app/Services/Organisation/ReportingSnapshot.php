<?php

namespace App\Services\Organisation;

use App\Services\Identity\EntraException;
use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

final class ReportingSnapshot
{
    private const KEY = 'reporting:SIG-ICTS:v1';

    public function __construct(private readonly ReportingLines $lines) {}

    private function store()
    {
        // Shared by the scheduler and API even when the default cache is container-local.
        return Cache::store(app()->environment('testing') ? 'array' : 'database');
    }

    private function scope(): string
    {
        return ReportingAccess::demo() ? 'demo' : hash('sha256', json_encode([
            config('reporting.tenant_id') ?: config('attendance.entra.tenant_id'),
            config('reporting.client_id') ?: config('attendance.entra.client_id'),
            config('reporting.groups'), config('reporting.director'),
        ], JSON_THROW_ON_ERROR));
    }

    public function current(): array
    {
        $blank = ['demo' => ReportingAccess::demo(), 'attempt' => null, 'success' => null,
            'failure' => null, 'chart' => null, 'interval' => config('reporting.interval')];
        $stored = $this->store()->get(self::KEY);
        if (! $stored || $stored['scope'] !== $this->scope()) {
            return $blank;
        }
        $state = Crypt::decrypt($stored['data']);
        $state['interval'] = config('reporting.interval');

        return $state;
    }

    public function refresh(string $actor, bool $scheduled = false): ?array
    {
        if (! ReportingAccess::enabled()) {
            return null;
        }
        $lock = $this->store()->lock(self::KEY.':lock', 900);
        if (! $lock->get()) {
            return null;
        }
        try {
            $state = $this->current();
            if ($scheduled && $state['attempt'] && strtotime($state['attempt']) > now()->timestamp - $state['interval'] * 60) {
                return null;
            }
            $state['attempt'] = now()->toIso8601String();
            try {
                $chart = $state['demo'] ? $this->lines->demo() : $this->lines->preview();
                $state['chart'] = $chart;
                $state['success'] = now()->toIso8601String();
                $state['failure'] = null;
            } catch (\Throwable $error) {
                $state['failure'] = $error instanceof EntraException ? $error->reason : 'GRAPH_UNAVAILABLE';
                if (in_array($state['failure'], ['REPORTING_ACCESS_REVOKED', 'REPORTING_SCOPE_INVALID'], true)) {
                    $state['chart'] = null;
                    $state['success'] = null;
                }
            }
            // Never publish a partial graph. Repeated failures cannot extend a snapshot's lifetime.
            $expires = $state['success'] ? strtotime($state['success']) + 86400 : now()->timestamp + 86400;
            if (! $lock->isOwnedByCurrentProcess() || ! $this->store()->put(self::KEY, [
                'scope' => $this->scope(), 'data' => Crypt::encrypt($state),
            ], max(1, $expires - now()->timestamp))) {
                throw new \RuntimeException('Reporting snapshot could not be saved.');
            }
            self::audit($actor, $state['failure'] ? 'failed' : 'refreshed', $state);

            return $state;
        } finally {
            $lock->release();
        }
    }

    public static function audit(string $actor, string $event, array $state): void
    {
        Audit::record($actor, 'reporting.'.$event, 'unit:SIG-ICTS', [
            'demo' => $state['demo'], 'failure' => $state['failure'],
            'connected' => count($state['chart']['connected'] ?? []),
            'unresolved' => count($state['chart']['unresolved'] ?? []),
        ]);
    }
}
