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

    private ?array $links = null;

    public function linked(array $links): self
    {
        $copy = clone $this;
        $copy->links = $links;

        return $copy;
    }

    private function key(): string
    {
        return $this->links === null ? self::KEY : 'reporting:linked:v1';
    }

    private function store()
    {
        // Shared by the scheduler and API even when the default cache is container-local.
        return Cache::store(app()->environment('testing') ? 'array' : 'database');
    }

    private function scope(array $links): string
    {
        return ReportingAccess::demo() ? 'demo' : hash('sha256', json_encode([
            config('reporting.tenant_id') ?: config('attendance.entra.tenant_id'),
            config('reporting.client_id') ?: config('attendance.entra.client_id'),
            $links, $this->links === null ? config('reporting.director') : null,
        ], JSON_THROW_ON_ERROR));
    }

    private function sources(): array
    {
        return ReportingAccess::demo() ? [] : ($this->links ?? app(ReportingGroups::class)->directoryLinks());
    }

    public function current(): array
    {
        return $this->read($this->sources());
    }

    private function read(array $links): array
    {
        $blank = ['demo' => ReportingAccess::demo(), 'attempt' => null, 'success' => null,
            'failure' => null, 'chart' => null, 'interval' => config('reporting.interval')];
        if ($this->links !== null) {
            $blank['linked'] = true;
        }
        if (! $blank['demo'] && ! $links) {
            return $blank + ['unconfigured' => true];
        }
        $stored = $this->store()->get($this->key());
        if (! $stored || $stored['scope'] !== $this->scope($links)) {
            return $blank;
        }
        $state = Crypt::decrypt($stored['data']);
        $state['interval'] = config('reporting.interval');

        return $state;
    }

    /** Prevent a snapshot replacement between validation and a link decision. */
    public function withCurrent(callable $decision): void
    {
        $lock = $this->store()->lock($this->key().':lock', 60);
        abort_unless($lock->get(), 409);
        try {
            $decision($this->current());
        } finally {
            $lock->release();
        }
    }

    public function refresh(string $actor, bool $scheduled = false): ?array
    {
        if (! ReportingAccess::enabled()) {
            return null;
        }
        $lock = $this->store()->lock($this->key().':lock', 900);
        if (! $lock->get()) {
            return null;
        }
        try {
            $links = $this->sources();
            $state = $this->read($links);
            if (isset($state['unconfigured'])) {
                return $state;
            }
            if ($scheduled && $state['attempt'] && strtotime($state['attempt']) > now()->timestamp - $state['interval'] * 60) {
                return null;
            }
            $state['attempt'] = now()->toIso8601String();
            try {
                $chart = $state['demo'] ? $this->lines->demo() : $this->lines->preview($links, $this->links === null);
                if ($this->links !== null) {
                    $chart['unit'] = 'linked';
                    $chart['links'] = $this->links;
                } elseif (! $state['demo']) {
                    $chart['directoryUnit'] = $links[0]['unit_id'];
                }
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
            if (! $lock->isOwnedByCurrentProcess() || ! $this->store()->put($this->key(), [
                'scope' => $this->scope($links), 'data' => Crypt::encrypt($state),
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
        Audit::record($actor, 'reporting.'.$event, isset($state['linked']) ? 'reporting:linked' : 'unit:SIG-ICTS', [
            'demo' => $state['demo'], 'failure' => $state['failure'],
            'connected' => count($state['chart']['connected'] ?? []),
            'unresolved' => count($state['chart']['unresolved'] ?? []),
        ]);
    }
}
