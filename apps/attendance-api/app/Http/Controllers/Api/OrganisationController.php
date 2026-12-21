<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Services\Attendance\WorkCalendar;
use App\Services\Identity\EntraDirectorySync;
use App\Services\Organisation\OrgStructure;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Organisation structure (HR, admin): units in a tree (ministry > division > unit), and each
 * person's unit, position, supervisor and work schedule.
 */
class OrganisationController extends Controller
{
    public function __construct(private readonly OrgStructure $org) {}

    /**
     * GET /org: the units within the user's scope (HR and administrators: their ministry or
     * division and everything below it) with staff counts and supervisors, plus the lists the
     * forms need, and how many staff are not yet placed in any unit.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $units = $user->unitIds();
        $staff = Employee::where('employment_status', 'active')->whereNotNull('department_id')
            ->select('department_id', DB::raw('count(*) as n'))->groupBy('department_id')->pluck('n', 'department_id');
        $supervisors = User::whereIn('role', \App\Models\Role::where('scope', 'team')->pluck('code')->all() ?: [''])->where('active', true)->whereNotNull('department_id')
            ->orderBy('display_name')->get(['department_id', 'display_name', 'username'])->groupBy('department_id');
        // HR officers and ministry administrators assigned to each unit (the Administrator creates them).
        $orgRoles = \App\Models\Role::where('scope', 'organisation')->pluck('name', 'code');
        $hr = User::whereIn('role', $orgRoles->keys()->all() ?: [''])->whereNotNull('department_id')->whereNull('deleted_at')
            ->orderBy('display_name')->get(['id', 'department_id', 'display_name', 'username', 'role', 'active', 'auth_source', 'employee_id'])->groupBy('department_id');

        return [
            'units' => $this->org->units()->when($units !== null, fn ($c) => $c->only($units))->sortBy('name')->values()->map(fn (Department $d) => [
                'id' => $d->id,
                'name' => $d->name,
                'code' => $d->code,
                'kind' => $d->kind,
                'parent_id' => $d->parent_id,
                'province' => $d->province,
                'province_inherited' => $d->province ? null : $this->org->provinceOf($d->parent_id),
                'schedule_id' => $d->shift_id,
                'active' => $d->active,
                'staff' => (int) ($staff[$d->id] ?? 0),
                'supervisors' => ($supervisors->get($d->id) ?? collect())->map(fn ($u) => $u->display_name)->values(),
                'hr' => ($hr->get($d->id) ?? collect())->map(fn ($u) => ['id' => $u->id, 'display_name' => $u->display_name,
                    'username' => $u->username, 'role' => $orgRoles[$u->role] ?? $u->role, 'role_code' => $u->role, 'active' => (bool) $u->active,
                    'auth_source' => $u->auth_source ?? 'local', 'employee_id' => $u->employee_id])->values(),
            ]),
            'schedules' => Shift::orderBy('name')->get()->map->toPublic(),
            'provinces' => Department::PROVINCES,
            'kinds' => Department::KINDS,
            'unplaced' => $user->seesUnplaced()
                ? Employee::where('employment_status', 'active')->whereNull('department_id')->count() : 0,
            // The units at the top of what this user manages (null: the whole tree).
            'roots' => $units === null ? null : array_values(array_filter($units, fn ($id) => ! in_array($this->org->units()->get($id)?->parent_id, $units, true))),
        ];
    }

    public function storeUnit(Request $request)
    {
        $data = $this->validateUnit($request);
        // Ministries and other top-level units: the Administrator (full access) only.
        if (! $request->user()->coversUnit($data['parent_id'] ?? null)) {
            return response()->json(['error' => 'OUTSIDE_YOUR_ORGANISATION'], 403);
        }
        $unit = Department::create($data);
        $this->org->forget();
        Audit::record(Audit::actorFor($request->user()), 'org.unit_created', 'unit:'.$unit->id, ['name' => $unit->name]);

        return response()->json(['id' => $unit->id], 201);
    }

    public function updateUnit(Request $request, int $id)
    {
        $unit = Department::findOrFail($id);
        $user = $request->user();
        if (! $user->coversUnit($unit->id)) {
            return response()->json(['error' => 'NOT_FOUND'], 404);
        }
        $data = $this->validateUnit($request, $unit);
        // Within an organisation units move only inside it; the organisation's own top unit
        // stays where the Administrator put it.
        $parent = $data['parent_id'] ?? null;
        if ($user->unitIds() !== null && $parent !== $unit->parent_id
            && ($unit->id === $user->department_id || ! $user->coversUnit($parent))) {
            return response()->json(['error' => 'OUTSIDE_YOUR_ORGANISATION'], 403);
        }
        if ($this->org->wouldLoop($unit->id, $data['parent_id'] ?? null)) {
            return response()->json(['error' => 'UNIT_LOOP'], 422);
        }
        if (! ($data['active'] ?? true) && $unit->active) {
            $children = Department::where('parent_id', $unit->id)->where('active', true)->exists();
            $people = Employee::where('department_id', $unit->id)->where('employment_status', 'active')->exists();
            if ($children || $people) {
                return response()->json(['error' => 'UNIT_IN_USE'], 409);
            }
        }
        $unit->fill($data);
        $changed = array_keys($unit->getDirty());
        $unit->save();
        $this->org->forget();
        if ($changed) {
            Audit::record(Audit::actorFor($request->user()), 'org.unit_updated', 'unit:'.$unit->id, ['changed' => $changed]);
        }

        return ['id' => $unit->id];
    }

    /** GET /org/staff?unit_id=: people placed in the unit (or in no unit), with schedule and supervisor. */
    public function staff(Request $request)
    {
        $data = $request->validate(['unit_id' => 'nullable|integer', 'include_inactive' => 'nullable|boolean']);
        $user = $request->user();
        if (isset($data['unit_id']) ? ! $user->coversUnit((int) $data['unit_id']) : ! $user->seesUnplaced()) {
            return response()->json(['error' => 'NOT_FOUND'], 404);
        }
        $today = Carbon::now(config('attendance.timezone'))->toDateString();
        $people = Employee::with('supervisor')
            ->when(isset($data['unit_id']), fn ($q) => $q->where('department_id', $data['unit_id']), fn ($q) => $q->whereNull('department_id'))
            ->when(! ($data['include_inactive'] ?? false), fn ($q) => $q->where('employment_status', 'active'))
            ->orderBy('display_name')->get();
        $ids = $people->pluck('employee_id')->map(fn ($id) => (string) $id)->all();
        $calendar = WorkCalendar::for($ids, $today, $today);
        $own = $ids ? DB::table('shift_assignments')->whereNull('deleted_at')->whereInList('employee_id', $ids)
            ->where('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->get()->keyBy(fn ($a) => (string) $a->employee_id) : collect();
        $next = $ids ? DB::table('shift_assignments')->whereNull('deleted_at')->whereInList('employee_id', $ids)->where('effective_from', '>', $today)
            ->orderBy('effective_from')->get()->groupBy(fn ($a) => (string) $a->employee_id) : collect();
        $schedules = Shift::all()->keyBy('id');

        return ['staff' => $people->map(function (Employee $e) use ($calendar, $today, $own, $next, $schedules) {
            $schedule = $calendar->scheduleFor($e, $today);
            $mine = $own->get((string) $e->employee_id);
            $upcoming = ($next->get((string) $e->employee_id) ?? collect())->first();

            return [
                'employee_id' => $e->employee_id,
                'display_name' => $e->display_name,
                'position_title' => $e->position_title,
                'employment_status' => $e->employment_status,
                'source' => $e->source,
                'unit_id' => $e->department_id,
                'unit_from_source' => $e->unitFromSource(),
                'supervisor' => $e->supervisor ? ['employee_id' => $e->supervisor->employee_id, 'display_name' => $e->supervisor->display_name] : null,
                // entra: their manager in Entra ID (kept up to date); manual: chosen by HR.
                'supervisor_source' => $e->supervisor_source,
                'entra_linked' => $e->entra_object_id !== null,
                'schedule' => $schedule ? ['id' => $schedule->id, 'name' => $schedule->name] : null,
                // own: assigned to this person; unit: from their unit; default: the default schedule.
                'schedule_source' => $mine ? 'own' : ($this->org->scheduleIdOf($e->department_id) ? 'unit' : 'default'),
                'schedule_from' => $mine ? substr((string) $mine->effective_from, 0, 10) : null,
                'next_schedule' => $upcoming ? [
                    'name' => $upcoming->shift_id ? $schedules->get($upcoming->shift_id)?->name : null,
                    'from' => substr((string) $upcoming->effective_from, 0, 10),
                ] : null,
            ];
        })];
    }

    /**
     * PUT /people/{id}/placement: unit, position, supervisor and work schedule. A schedule
     * change applies from effective_from; schedule_id null returns the person to their unit's
     * schedule. Units of registry and Entra ID records are changed at the source.
     */
    public function updatePlacement(Request $request, string $employeeId)
    {
        $employee = Employee::findOrFail($employeeId);
        $data = $request->validate([
            'unit_id' => ['sometimes', 'nullable', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'position_title' => 'sometimes|nullable|string|max:200',
            'supervisor_id' => 'sometimes|nullable|string|max:50|exists:employees,employee_id',
            // true: the supervisor follows the person's manager in Entra ID again.
            'supervisor_from_entra' => 'sometimes|boolean',
            'schedule_id' => ['sometimes', 'nullable', 'integer', Rule::exists('shifts', 'id')->where('active', true)],
            'effective_from' => 'required_with:schedule_id|nullable|date_format:Y-m-d',
        ]);
        $actor = $request->user();
        if ($actor->employee_id !== null && (string) $actor->employee_id === (string) $employee->employee_id) {
            return response()->json(['error' => 'OWN_RECORD_NOT_ALLOWED'], 403);
        }
        if (array_key_exists('unit_id', $data) && $data['unit_id'] !== $employee->department_id
            && $employee->department_id !== null && $employee->unitFromSource()) {
            return response()->json(['error' => 'UNIT_FROM_SOURCE', 'source' => $employee->source], 409);
        }
        // New staff go into a unit of the user's organisation; moving someone out of it
        // (unit null) hands them back to the not-placed list for another ministry to take on.
        if (! empty($data['unit_id']) && ! $actor->coversUnit((int) $data['unit_id'])) {
            return response()->json(['error' => 'OUTSIDE_YOUR_ORGANISATION'], 403);
        }
        if ($employee->department_id === null && empty($data['unit_id']) && ! $actor->coversEmployee((string) $employee->employee_id)) {
            return response()->json(['error' => 'PLACE_IN_A_UNIT_FIRST'], 422);
        }
        $followEntra = (bool) ($data['supervisor_from_entra'] ?? false);
        if ($followEntra && $employee->entra_object_id === null) {
            return response()->json(['error' => 'NOT_IN_ENTRA'], 422);
        }
        if ($followEntra) {
            unset($data['supervisor_id']);
        }
        if (! empty($data['supervisor_id']) && ! $actor->coversEmployee((string) $data['supervisor_id'])) {
            return response()->json(['error' => 'OUTSIDE_YOUR_ORGANISATION'], 403);
        }
        if (! empty($data['supervisor_id']) && $this->org->supervisorWouldLoop((string) $employee->employee_id, (string) $data['supervisor_id'])) {
            return response()->json(['error' => 'SUPERVISOR_LOOP'], 422);
        }

        $changes = [];
        DB::transaction(function () use ($employee, $data, $actor, $followEntra, &$changes) {
            $fill = [];
            if (array_key_exists('unit_id', $data)) {
                $fill['department_id'] = $data['unit_id'];
            }
            if (array_key_exists('position_title', $data)) {
                $fill['position_title'] = filled($data['position_title']) ? trim($data['position_title']) : null;
            }
            // A supervisor chosen here stays until HR changes it; the Entra ID sync leaves it alone.
            if (array_key_exists('supervisor_id', $data) && (string) ($data['supervisor_id'] ?: '') !== (string) ($employee->supervisor_id ?? '')) {
                $fill['supervisor_id'] = $data['supervisor_id'] ?: null;
                $fill['supervisor_source'] = 'manual';
            }
            if ($followEntra && $employee->supervisor_source !== 'entra') {
                $fill['supervisor_source'] = 'entra';
            }
            $employee->fill($fill);
            $changes = array_keys($employee->getDirty());
            $employee->save();

            if (array_key_exists('schedule_id', $data)) {
                $from = $data['effective_from'] ?? Carbon::now(config('attendance.timezone'))->toDateString();
                $this->assignSchedule((string) $employee->employee_id, $data['schedule_id'], $from, $actor->id);
                $changes[] = 'schedule';
            }
        });
        if ($followEntra) {
            // Take the manager from Entra ID now; if Graph is not reachable the next sync does it.
            app(EntraDirectorySync::class)->followManager($employee->fresh());
            $changes[] = 'supervisor_source';
        }
        if ($changes) {
            Audit::record(Audit::actorFor($actor), 'org.placement_updated', 'employee:'.$employee->employee_id, [
                'changed' => array_values(array_unique($changes)),
                'schedule_id' => $data['schedule_id'] ?? null,
                'effective_from' => $data['effective_from'] ?? null,
            ]);
        }

        return ['employee_id' => $employee->employee_id, 'changed' => array_values(array_unique($changes))];
    }

    /**
     * From $from on, the person works $scheduleId (null: their unit's schedule). Earlier
     * assignments end the day before; ones that would only start on or after $from are replaced.
     */
    private function assignSchedule(string $employeeId, ?int $scheduleId, string $from, int $userId): void
    {
        $dayBefore = Carbon::parse($from)->subDay()->toDateString();
        // Plans that would only start on or after $from are replaced: marked deleted, kept for history.
        DB::table('shift_assignments')->whereNull('deleted_at')->where('employee_id', $employeeId)->where('effective_from', '>=', $from)
            ->update(['deleted_at' => now()->format('Y-m-d H:i:s.v'), 'deleted_by' => $userId]);
        DB::table('shift_assignments')->whereNull('deleted_at')->where('employee_id', $employeeId)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->update(['effective_to' => $dayBefore]);
        if ($scheduleId) {
            DB::table('shift_assignments')->insert([
                'employee_id' => $employeeId, 'shift_id' => $scheduleId, 'effective_from' => $from, 'effective_to' => null,
                'created_by' => $userId, 'created_at' => now()->format('Y-m-d H:i:s.v'),
            ]);
        }
    }

    private function validateUnit(Request $request, ?Department $unit = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200', Rule::unique('departments', 'name')->ignore($unit?->id)],
            'code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('departments', 'code')->ignore($unit?->id)],
            'kind' => ['required', Rule::in(Department::KINDS)],
            'parent_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'province' => ['nullable', Rule::in(Department::PROVINCES)],
            'schedule_id' => ['nullable', 'integer', Rule::exists('shifts', 'id')->where('active', true)],
            'active' => 'sometimes|boolean',
        ]);
        $data['name'] = trim($data['name']);
        $data['code'] = filled($data['code'] ?? null) ? strtoupper(trim($data['code'])) : null;
        $data['shift_id'] = $data['schedule_id'] ?? null;
        unset($data['schedule_id']);
        if ($unit && ($data['parent_id'] ?? null) === $unit->id) {
            abort(response()->json(['error' => 'UNIT_LOOP'], 422));
        }

        return $data;
    }
}
