<?php

namespace App\Services\Organisation;

use App\Models\User;
use App\Support\Modules;

/**
 * Who may use reporting lines and the employee directory. Three things must all hold: the role
 * grants it (Roles and permissions), the Directory module is on for the unit (Modules), and the
 * unit is within the user's organisation.
 */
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

    /** @return list<int> units the user may see here: the module is on and they cover the unit */
    public static function units(User $user): array
    {
        $on = app(UnitModules::class)->units('directory');
        $own = $user->unitIds();

        return $own === null ? $on : array_values(array_intersect($on, $own));
    }

    private static function allowed(?User $user, string $module, string $action): bool
    {
        if (! $user?->active || ! self::enabled()) {
            return false;
        }
        if (self::demo()) {
            return $user->role === Modules::LOCKED_ROLE && $user->auth_source === 'local';
        }

        // The Administrator always reaches the page, to link the first group.
        return $user->may($module, $action) && ($user->scope() === 'all' || self::units($user));
    }

    /** Employee directory: read, create (link staff) or update (approve, review, remove links). */
    public static function directory(?User $user, string $action = 'read'): bool
    {
        return self::allowed($user, 'directory', $action);
    }

    public static function supervisors(?User $user): bool
    {
        return ! self::demo() && self::allowed($user, 'directory_changes', 'update')
            && in_array($user->scope(), ['organisation', 'all'], true) && self::units($user) !== [];
    }

    /** Reporting lines chart: refresh, view or null. */
    public static function forUser(?User $user): ?string
    {
        return self::allowed($user, 'reporting_lines', 'update') ? 'refresh'
            : (self::allowed($user, 'reporting_lines', 'read') ? 'view' : null);
    }

    /**
     * Choosing which Entra groups are read is central. A ministry's own staff could otherwise link
     * another ministry's group to their unit and see its members.
     */
    public static function central(?User $user, string $module): bool
    {
        return ! self::demo() && self::allowed($user, $module, 'update') && $user->scope() === 'all';
    }
}
