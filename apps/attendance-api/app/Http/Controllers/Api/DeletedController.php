<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PublicHoliday;
use App\Models\Role;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Deleted items: public holidays, payroll staff lists, sites, custom roles and user accounts are only marked deleted
 * (soft delete), and can be restored here. Whoever may delete an item may restore it, within
 * their scope. (Photos are not soft-deleted: a purged photo is gone for good.)
 */
class DeletedController extends Controller
{
    /** type => [module whose delete permission covers it, label] */
    private const TYPES = [
        'holiday' => ['schedules', 'Public holiday'],
        'payroll_run' => ['payroll_check', 'Payroll staff list'],
        'role' => ['roles', 'Role'],
        'employee' => ['people', 'Staff record'],
        'account' => ['users', 'User account'],
        'site' => ['devices', 'Site'],
    ];

    public function index(Request $request)
    {
        $user = $request->user();
        $types = $this->allowedTypes($user);
        if (! $types) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }
        $items = collect();
        if (in_array('holiday', $types, true)) {
            $items = $items->concat(PublicHoliday::onlyTrashed()->orderByDesc('deleted_at')->limit(200)->get()
                ->map(fn (PublicHoliday $h) => $this->item('holiday', $h->id, $h->name,
                    $h->holiday_date->toDateString().($h->province ? ' · '.$h->province : ' · national'), $h->deleted_at, $h->deleted_by)));
        }
        if (in_array('payroll_run', $types, true)) {
            $units = $user->unitIds();
            $items = $items->concat(DB::table('payroll_runs')->whereNotNull('deleted_at')
                ->when($units !== null, fn ($q) => $q->whereIn('department_id', $units ?: [0]))
                ->orderByDesc('deleted_at')->limit(200)->get()
                ->map(fn ($r) => $this->item('payroll_run', $r->id, $r->label,
                    substr((string) $r->period_from, 0, 10).' to '.substr((string) $r->period_to, 0, 10).' · '.$r->line_count.' lines', $r->deleted_at, $r->deleted_by)));
        }
        if (in_array('role', $types, true)) {
            $items = $items->concat(Role::onlyTrashed()->orderByDesc('deleted_at')->limit(200)->get()
                ->map(fn (Role $r) => $this->item('role', $r->id, $r->name, $r->code.' · scope '.$r->scope, $r->deleted_at, $r->deleted_by)));
        }
        if (in_array('site', $types, true)) {
            $items = $items->concat(Site::onlyTrashed()->orderByDesc('deleted_at')->limit(200)->get()
                ->map(fn (Site $s) => $this->item('site', $s->id, $s->name, $s->time_zone, $s->deleted_at, $s->deleted_by)));
        }
        if (in_array('account', $types, true)) {
            // Accounts deleted on the Organisation page (HR officers) or elsewhere, within scope.
            $units = $user->unitIds();
            $items = $items->concat(User::whereNotNull('deleted_at')->with('department')
                ->when($units !== null, fn ($q) => $q->whereIn('department_id', $units ?: [0]))
                ->orderByDesc('deleted_at')->limit(200)->get()
                ->map(fn (User $u) => $this->item('account', $u->id, $u->display_name,
                    $u->username.' · '.($u->roleRecord?->name ?? $u->role).($u->department ? ' · '.$u->department->name : ''), $u->deleted_at, $u->deleted_by)));
        }
        $names = User::whereIn('id', $items->pluck('deleted_by')->filter(fn ($v) => is_int($v))->unique()->values()->all() ?: [0])->pluck('display_name', 'id');
        if (in_array('employee', $types, true)) {
            // Staff records HR deleted on the People page (within the user's scope).
            $items = $items->concat(\App\Models\Employee::where('status_hold', 'deleted')->with('department')
                ->tap(fn ($q) => $user->limitToVisible($q))->orderByDesc('status_hold_at')->limit(200)->get()
                ->map(fn ($e) => [
                    'type' => 'employee', 'type_label' => self::TYPES['employee'][1], 'id' => (string) $e->employee_id,
                    'name' => $e->display_name,
                    'detail' => $e->employee_id.($e->department ? ' · '.$e->department->name : '').($e->status_hold_reason ? ' · '.$e->status_hold_reason : ''),
                    'deleted_at' => $e->status_hold_at ? \Illuminate\Support\Carbon::parse($e->status_hold_at, 'UTC')->toIso8601String() : null,
                    'deleted_by' => null, 'deleted_by_name' => preg_replace('/^user:/', '', (string) $e->status_hold_by),
                ]));
        }

        return ['items' => $items->sortByDesc('deleted_at')->values()->map(fn ($i) => $i + ['deleted_by_name' => $names[$i['deleted_by']] ?? null])];
    }

    /** POST /deleted/{type}/{id}/restore */
    public function restore(Request $request, string $type, string $id)
    {
        $user = $request->user();
        if (! in_array($type, $this->allowedTypes($user), true)) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }
        $actor = Audit::actorFor($user);
        if ($type !== 'employee') {
            abort_unless(ctype_digit($id), 404);
            $id = (int) $id;
        }
        switch ($type) {
            case 'employee':
                // Back to disabled: HR checks the record, then enables it on the People page.
                $employee = \App\Models\Employee::where('status_hold', 'deleted')->tap(fn ($q) => $user->limitToVisible($q))->findOrFail($id);
                $employee->forceFill(['employment_status' => 'inactive', 'status_hold' => 'disabled', 'status_hold_by' => $actor,
                    'status_hold_at' => now()->format('Y-m-d H:i:s.v')])->save();
                Audit::record($actor, 'employee.restored', 'employee:'.$employee->employee_id);
                break;
            case 'account':
                // Back as a disabled account: the Administrator checks it, then enables it.
                $units = $user->unitIds();
                $account = User::whereNotNull('deleted_at')->when($units !== null, fn ($q) => $q->whereIn('department_id', $units ?: [0]))->findOrFail($id);
                if (! $user->mayAssignRole($account->roleRecord)) {
                    return response()->json(['error' => 'SUPER_ADMIN_ONLY'], 403);
                }
                $account->forceFill(['deleted_at' => null, 'deleted_by' => null, 'active' => false])->save();
                Audit::record($actor, 'user.restored', 'user:'.$account->username);
                break;
            case 'holiday':
                $holiday = PublicHoliday::onlyTrashed()->findOrFail($id);
                if (PublicHoliday::whereDate('holiday_date', $holiday->holiday_date)->where('province', $holiday->province)->exists()) {
                    return response()->json(['error' => 'HOLIDAY_EXISTS'], 409);
                }
                $holiday->forceFill(['deleted_by' => null])->restore();
                Audit::record($actor, 'holiday.restored', 'holiday:'.$id, ['date' => $holiday->holiday_date->toDateString()]);
                break;
            case 'payroll_run':
                $units = $user->unitIds();
                $run = DB::table('payroll_runs')->whereNotNull('deleted_at')->where('id', $id)
                    ->when($units !== null, fn ($q) => $q->whereIn('department_id', $units ?: [0]))->first();
                abort_unless($run, 404);
                // The same file for the same period was uploaded again after this one was deleted.
                if (DB::table('payroll_runs')->whereNull('deleted_at')->where('file_sha256', $run->file_sha256)
                    ->where('period_from', $run->period_from)->where('period_to', $run->period_to)
                    ->where(fn ($q) => $run->department_id === null ? $q->whereNull('department_id') : $q->where('department_id', $run->department_id))->exists()) {
                    return response()->json(['error' => 'PAYROLL_DUPLICATE'], 409);
                }
                DB::table('payroll_runs')->where('id', $id)->update(['deleted_at' => null, 'deleted_by' => null]);
                Audit::record($actor, 'payroll.restored', 'payroll-run:'.$id, ['lines' => (int) $run->line_count]);
                break;
            case 'site':
                $site = Site::onlyTrashed()->findOrFail($id);
                $site->forceFill(['deleted_at' => null, 'deleted_by' => null])->save();
                Audit::record($actor, 'site.restored', 'site:'.$id, ['name' => $site->name]);
                break;
            case 'role':
                $role = Role::onlyTrashed()->findOrFail($id);
                if (Role::where('name', $role->name)->exists()) {
                    return response()->json(['error' => 'NAME_IN_USE'], 409);
                }
                $role->forceFill(['deleted_by' => null])->restore();
                Audit::record($actor, 'role.restored', 'role:'.$role->code);
                break;
        }

        return ['restored' => true];
    }

    /** @return list<string> the item types this user may see and restore */
    private function allowedTypes(User $user): array
    {
        return array_keys(array_filter(self::TYPES, fn ($t) => $user->may($t[0], 'delete')));
    }

    private function item(string $type, int $id, ?string $name, string $detail, $deletedAt, $deletedBy): array
    {
        return [
            'type' => $type,
            'type_label' => self::TYPES[$type][1],
            'id' => $id,
            'name' => $name,
            'detail' => $detail,
            'deleted_at' => $deletedAt ? \Illuminate\Support\Carbon::parse($deletedAt, 'UTC')->toIso8601String() : null,
            'deleted_by' => $deletedBy ? (int) $deletedBy : null,
        ];
    }
}
