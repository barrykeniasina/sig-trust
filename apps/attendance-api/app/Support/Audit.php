<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Append-only audit trail. Metadata must already be redacted: no claims, tokens or presentations. */
final class Audit
{
    private static ?string $correlationId = null;

    public static function correlationId(): string
    {
        return self::$correlationId ??= (string) Str::uuid();
    }

    public static function useCorrelationId(?string $id): void
    {
        self::$correlationId = $id && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $id) ? $id : null;
    }

    public static function record(string $actor, string $action, ?string $objectRef = null, array $metadata = []): void
    {
        DB::table('audit_events')->insert([
            'actor' => mb_substr($actor, 0, 150),
            'action' => $action,
            'object_ref' => $objectRef,
            'occurred_at' => now()->format('Y-m-d H:i:s.v'),
            'correlation_id' => self::correlationId(),
            'metadata' => $metadata ? json_encode($metadata, JSON_UNESCAPED_SLASHES) : null,
        ]);
    }

    public static function actorFor(?\App\Models\User $user): string
    {
        return $user ? 'user:'.$user->username : 'anonymous';
    }
}
