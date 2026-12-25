<?php

namespace App\Services\Organisation;

use App\Models\User;
use App\Support\Modules;

final class ReportingAccess
{
    public static function demo(): bool
    {
        return app()->environment('local', 'testing') && config('reporting.demo');
    }

    public static function enabled(): bool
    {
        return self::demo() || config('reporting.enabled');
    }

    public static function directory(?User $user): bool
    {
        return $user?->role === Modules::LOCKED_ROLE && self::forUser($user) === 'refresh';
    }

    public static function forUser(?User $user): ?string
    {
        if (! $user?->active || ! self::enabled()) {
            return null;
        }
        if (self::demo()) {
            return $user->role === Modules::LOCKED_ROLE && $user->auth_source === 'local' ? 'refresh' : null;
        }
        // Explicit application account IDs only. Acting grants never transfer pilot access.
        $id = (string) $user->getKey();
        if (in_array($id, config('reporting.admins'), true)) {
            return 'refresh';
        }

        return in_array($id, config('reporting.reviewers'), true) ? 'view' : null;
    }
}
