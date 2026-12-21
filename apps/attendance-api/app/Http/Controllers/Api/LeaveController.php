<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LeaveEntitlement;
use App\Models\LeaveRecord;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\Leave\LeaveService;
use App\Services\Microsoft\CalendarPilot;
use App\Services\Microsoft\OutlookNotices;
use App\Services\Organisation\OrgStructure;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Leave: officers' own balances and requests; supervisor and HR approvals; HR's balances,
 * year-end carry-over, leave types, and leave recorded directly (with an approval reference).
 */
class LeaveController extends Controller
{
    public function __construct(private readonly LeaveService $leave) {}

    /** GET /me/leave?year=: own balances and requests. */
    public function mine(Request $request)
    {
        $user = $request->user();
        $year = $this->year($request);
        $types = LeaveType::where('active', true)->orderBy('name')->get();
        if (! $user->employee_id) {
            return ['employee' => false, 'year' => $year, 'types' => [], 'balances' => [], 'requests' => []];
        }
        $balances = $this->leave->balances([(string) $user->employee_id], $year)[(string) $user->employee_id] ?? [];
        $pilot = config('attendance.calendar.pilot') ? app(CalendarPilot::class) : null;
        $now = now(config('attendance.timezone'));
        $calendar = $pilot?->suggestions((string) $user->employee_id, $now);

        return [
            'employee' => true,
            'calendar' => $calendar,
            'notices' => $calendar ? OutlookNotices::forOfficer((string) $user->employee_id, $now) : null,
            'year' => $year,
            'types' => $types->map->toPublic(),
            'balances' => $types->filter(fn ($t) => isset($balances[$t->id]))->values()
                ->map(fn (LeaveType $t) => ['type' => $t->toPublic()] + $balances[$t->id]),
            'requests' => LeaveRequest::with(['type', 'requester', 'supervisorDecider', 'hrDecider', 'employee'])
                ->where('employee_id', $user->employee_id)->orderByDesc('start_date')->limit(100)->get()
                ->map(fn ($r) => $this->present($r, $request)),
        ];
    }

    /** GET /leave/days?leave_type_id=&start_date=&end_date=[&employee_id=]: working days and balance before asking. */
    public function preview(Request $request)
    {
        $data = $request->validate([
            'leave_type_id' => 'required|integer|exists:leave_types,id',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'employee_id' => 'nullable|string|max:50',
        ]);
        $employee = $this->employeeFor($request, $data['employee_id'] ?? null);
        if (! $employee instanceof Employee) {
            return $employee;
        }
        $type = LeaveType::find($data['leave_type_id']);

        return [
            'days' => $this->leave->workingDays($employee, $data['start_date'], $data['end_date']),
            'available' => $this->leave->available($employee, $type, (int) substr($data['start_date'], 0, 4)),
        ];
    }

    /** POST /me/leave-requests */
    public function store(Request $request)
    {
        $user = $request->user();
        $employee = $user->employee_id ? Employee::find($user->employee_id) : null;
        if (! $employee) {
            return response()->json(['error' => 'NO_EMPLOYEE_RECORD'], 403);
        }
        $data = $this->validateDates($request) + $request->validate(['reason' => 'nullable|string|max:1000',
            'notice_id' => 'nullable|integer|min:1']);
        $notice = $data['notice_id'] ?? null;
        if ($notice) {
            // From an Outlook notice: the officer's own, and the dates must touch it.
            abort_unless(app(CalendarPilot::class)->enabled(), 409);
            if (! OutlookNotices::overlaps(OutlookNotices::ownNotice($user, $notice), $data['start_date'], $data['end_date'])) {
                return response()->json(['error' => 'OUTSIDE_NOTICE_DATES'], 422);
            }
        }
        $result = $this->leave->submit($user, $employee, LeaveType::find($data['leave_type_id']), $data['start_date'], $data['end_date'], $data['reason'] ?? null,
            $notice ? fn (LeaveRequest $created) => OutlookNotices::linkSubmitted($user, $notice, $created) : null);
        if (is_array($result)) {
            return $this->refused($result);
        }

        return response()->json(['id' => $result->id, 'status' => $result->status, 'days' => $result->days], 201);
    }

    /** GET /leave-requests?status=pending|all&year=: the approval queue (supervisor: their scope; HR, admin, auditor: all). */
    public function index(Request $request)
    {
        $user = $request->user();
        $data = $request->validate(['status' => 'nullable|in:pending,approved,rejected,cancelled,all']);
        $status = $data['status'] ?? 'pending';
        $year = $this->year($request);
        $requests = LeaveRequest::with(['type', 'requester', 'supervisorDecider', 'hrDecider', 'employee'])
            ->tap(fn ($q) => $user->limitToVisible($q))
            ->when($status === 'pending', fn ($q) => $q->whereIn('status', LeaveRequest::PENDING))
            ->when(! in_array($status, ['pending', 'all'], true), fn ($q) => $q->where('status', $status))
            ->when($status !== 'pending', fn ($q) => $q->whereYear('start_date', $year))
            ->orderBy($status === 'pending' ? 'created_at' : 'start_date', $status === 'pending' ? 'asc' : 'desc')
            ->limit(300)->get();

        return ['requests' => $requests->map(fn ($r) => $this->present($r, $request))];
    }

    /** POST /leave-requests/{id}/decision {decision: approve|reject, note} */
    public function decide(Request $request, int $id)
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'note' => 'required_if:decision,reject|nullable|string|max:1000']);
        $result = $this->leave->decide($request->user(), LeaveRequest::findOrFail($id), $data['decision'] === 'approve', $data['note'] ?? null);

        return isset($result['error']) ? $this->refused($result) : $result;
    }

    /** POST /leave-requests/{id}/cancel {note} */
    public function cancel(Request $request, int $id)
    {
        $data = $request->validate(['note' => 'nullable|string|max:1000']);
        $result = $this->leave->cancel($request->user(), LeaveRequest::findOrFail($id), $data['note'] ?? null);

        return isset($result['error']) ? $this->refused($result) : $result;
    }

    /** GET /leave/balances?year=&unit_id=: everyone's balances (HR, admin). */
    public function balances(Request $request, OrgStructure $org)
    {
        $data = $request->validate(['unit_id' => 'nullable|integer']);
        $year = $this->year($request);
        $types = LeaveType::where('tracks_balance', true)->orderBy('name')->get();
        $people = Employee::where('employment_status', 'active')
            ->tap(fn ($q) => $request->user()->limitToVisible($q))
            ->when($data['unit_id'] ?? null, fn ($q, $unit) => $q->whereIn('department_id', $org->subtreeIds($unit)))
            ->orderBy('display_name')->get(['employee_id', 'display_name', 'department_id']);
        $balances = $this->leave->balances($people->pluck('employee_id')->map(fn ($id) => (string) $id)->all(), $year);
        $units = $org->units();

        return [
            'year' => $year,
            'types' => $types->map->toPublic(),
            'people' => $people->map(fn (Employee $e) => [
                'employee_id' => $e->employee_id,
                'display_name' => $e->display_name,
                'unit' => $units->get($e->department_id)?->name,
                'balances' => $balances[(string) $e->employee_id] ?? [],
            ]),
        ];
    }

    /** PUT /leave/balances: set a person's entitlement or adjustment for a year (HR). */
    public function updateBalance(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'required|string|exists:employees,employee_id',
            'leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->where('tracks_balance', true)],
            'year' => 'required|integer|min:2000|max:2100',
            'entitled_days' => 'required|numeric|min:0|max:365',
            'adjusted_days' => 'required|numeric|min:-365|max:365',
            'note' => 'required|string|min:3|max:500',
        ]);
        $user = $request->user();
        if (! $user->coversEmployee((string) $data['employee_id'])) {
            return response()->json(['error' => 'NOT_FOUND'], 404);
        }
        if ($user->employee_id !== null && (string) $user->employee_id === (string) $data['employee_id']) {
            return response()->json(['error' => 'OWN_RECORD_NOT_ALLOWED'], 403);
        }
        $row = LeaveEntitlement::firstOrNew(['employee_id' => $data['employee_id'], 'leave_type_id' => $data['leave_type_id'], 'year' => $data['year']]);
        $before = $row->exists ? ['entitled' => $row->entitled_days, 'adjusted' => $row->adjusted_days] : null;
        $row->fill([
            'entitled_days' => round($data['entitled_days'] * 2) / 2, 'adjusted_days' => round($data['adjusted_days'] * 2) / 2,
            'note' => $data['note'], 'updated_by' => $user->id,
        ]);
        $row->carried_over_days ??= 0;
        $row->save();
        Audit::record(Audit::actorFor($user), 'leave.balance_set', 'employee:'.$data['employee_id'], [
            'type' => $data['leave_type_id'], 'year' => $data['year'], 'before' => $before,
            'entitled' => $row->entitled_days, 'adjusted' => $row->adjusted_days,
        ]);

        return ['saved' => true];
    }

    /** POST /leave/carry-over {year}: bring unused days from the year before (HR). */
    public function carryOver(Request $request)
    {
        $year = (int) $request->validate(['year' => 'required|integer|min:2001|max:2100'])['year'];

        return ['year' => $year, 'balances' => $this->leave->carryOver($request->user(), $year)];
    }

    /** GET /leave/types */
    public function types()
    {
        return ['types' => LeaveType::orderBy('kind')->orderBy('name')->get()->map->toPublic()];
    }

    public function storeType(Request $request)
    {
        $type = LeaveType::create($this->validateType($request));
        Audit::record(Audit::actorFor($request->user()), 'leave.type_created', 'leave-type:'.$type->id, ['code' => $type->code]);

        return response()->json(['id' => $type->id], 201);
    }

    public function updateType(Request $request, int $id)
    {
        $type = LeaveType::findOrFail($id);
        $data = $this->validateType($request, $type);
        unset($data['code']); // the code is kept: records refer to it
        $type->fill($data);
        $changed = array_keys($type->getDirty());
        $type->save();
        Audit::record(Audit::actorFor($request->user()), 'leave.type_updated', 'leave-type:'.$type->id, ['changed' => $changed]);

        return ['id' => $type->id];
    }

    /** GET /leave: leave and duty records, newest first (HR, admin). */
    public function records(Request $request)
    {
        $year = $this->year($request);

        return [
            'leave' => LeaveRecord::with(['employee', 'type'])->whereYear('start_date', $year)
                ->tap(fn ($q) => $request->user()->limitToVisible($q))
                ->orderByDesc('start_date')->limit(300)->get()->map(fn (LeaveRecord $l) => [
                    'id' => $l->id,
                    'employee_id' => $l->employee_id,
                    'employee_name' => $l->employee?->display_name,
                    'start_date' => $l->start_date->toDateString(),
                    'end_date' => $l->end_date->toDateString(),
                    'category' => $l->category,
                    'type' => $l->type?->name ?? $l->category,
                    'days' => $l->days,
                    'approval_reference' => $l->approval_reference,
                    'from_request' => $l->leave_request_id !== null,
                    'cancelled' => $l->cancelled_at !== null,
                ]),
            // Kept for older clients: type codes.
            'categories' => LeaveType::where('active', true)->orderBy('name')->pluck('code'),
            'types' => LeaveType::where('active', true)->orderBy('name')->get()->map->toPublic(),
            'year' => $year,
        ];
    }

    /** POST /leave: HR records approved leave or duty directly, with the approval reference. */
    public function storeRecord(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'required|string|exists:employees,employee_id',
            'leave_type_id' => 'required_without:category|nullable|integer|exists:leave_types,id',
            'category' => 'required_without:leave_type_id|nullable|string|exists:leave_types,code',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'approval_reference' => 'required|string|max:100',
        ]);
        $user = $request->user();
        if (! $user->coversEmployee((string) $data['employee_id'])) {
            return response()->json(['error' => 'NOT_FOUND'], 404);
        }
        if ($user->employee_id !== null && (string) $user->employee_id === (string) $data['employee_id']) {
            return response()->json(['error' => 'SELF_ENTRY_NOT_ALLOWED'], 403);
        }
        $type = isset($data['leave_type_id']) ? LeaveType::find($data['leave_type_id']) : LeaveType::where('code', $data['category'])->first();
        $employee = Employee::find($data['employee_id']);
        $check = $this->leave->check($employee, $type, $data['start_date'], $data['end_date']);
        if (isset($check['error'])) {
            return $this->refused($check);
        }
        $leave = LeaveRecord::create([
            'employee_id' => $employee->employee_id, 'start_date' => $data['start_date'], 'end_date' => $data['end_date'],
            'category' => $type->code, 'leave_type_id' => $type->id, 'days' => $check['days'],
            'approval_reference' => $data['approval_reference'], 'created_by' => $user->id,
        ]);
        Audit::record(Audit::actorFor($user), 'leave.recorded', 'leave:'.$leave->id, ['category' => $type->code, 'days' => $check['days']]);

        return response()->json(['id' => $leave->id, 'days' => $check['days']], 201);
    }

    /** POST /leave/{id}/cancel: cancel a record HR entered directly (requests are cancelled as requests). */
    public function cancelRecord(Request $request, int $id)
    {
        $record = LeaveRecord::current()->findOrFail($id);
        if (! $request->user()->coversEmployee((string) $record->employee_id)) {
            return response()->json(['error' => 'NOT_FOUND'], 404);
        }
        if ($record->leave_request_id) {
            return response()->json(['error' => 'CANCEL_THE_REQUEST'], 409);
        }
        $user = $request->user();
        if ($user->employee_id !== null && (string) $user->employee_id === (string) $record->employee_id) {
            return response()->json(['error' => 'SELF_ENTRY_NOT_ALLOWED'], 403);
        }
        $record->fill(['cancelled_by' => $user->id, 'cancelled_at' => now()])->save();
        Audit::record(Audit::actorFor($user), 'leave.record_cancelled', 'leave:'.$record->id, ['employee' => $record->employee_id]);

        return ['cancelled' => true];
    }

    private function present(LeaveRequest $r, Request $request): array
    {
        $user = $request->user();
        $tz = config('attendance.timezone');
        $own = $user->employee_id !== null && (string) $user->employee_id === (string) $r->employee_id;
        $when = fn ($at) => $at ? Carbon::parse($at)->setTimezone($tz)->format('Y-m-d H:i') : null;

        return [
            'id' => $r->id,
            'employee_id' => $r->employee_id,
            'employee_name' => $r->employee?->display_name,
            'type' => ['id' => $r->type->id, 'code' => $r->type->code, 'name' => $r->type->name, 'tracks_balance' => $r->type->tracks_balance],
            'start_date' => $r->start_date->toDateString(),
            'end_date' => $r->end_date->toDateString(),
            'days' => $r->days,
            'reason' => $r->reason,
            'status' => $r->status,
            'requested_by' => $r->requester?->display_name,
            'requested_at' => $when($r->created_at),
            'supervisor' => $r->supervisor_decided_by ? ['by' => $r->supervisorDecider?->display_name, 'at' => $when($r->supervisor_decided_at), 'note' => $r->supervisor_note] : null,
            'hr' => $r->hr_decided_by ? ['by' => $r->hrDecider?->display_name, 'at' => $when($r->hr_decided_at), 'note' => $r->hr_note] : null,
            'cancelled' => $r->cancelled_at ? ['at' => $when($r->cancelled_at), 'note' => $r->cancel_note] : null,
            // The decision this user may give now: supervisor, hr, or null.
            'step' => $this->leave->decisionFor($user, $r),
            'can_cancel' => ($own && $r->isPending()) || ($user->may('leave_admin', 'delete') && ! $own && ($r->isPending() || $r->status === 'approved')),
        ];
    }

    private function validateDates(Request $request): array
    {
        $earliest = Carbon::now(config('attendance.timezone'))->subDays(LeaveService::MAX_DAYS_BACK)->toDateString();

        return $request->validate([
            'leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->where('active', true)],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$earliest],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date', function ($attribute, $value, $fail) use ($request) {
                if (substr((string) $value, 0, 4) !== substr((string) $request->input('start_date'), 0, 4)) {
                    $fail('Leave cannot run into the next year. Make one request per year.');
                }
            }],
        ], ['start_date.after_or_equal' => 'Leave can start at most '.LeaveService::MAX_DAYS_BACK.' days ago.']);
    }

    private function validateType(Request $request, ?LeaveType $type = null): array
    {
        $data = $request->validate([
            'code' => [$type ? 'nullable' : 'required', 'string', 'max:30', 'regex:/^[a-z0-9_]+$/', Rule::unique('leave_types', 'code')->ignore($type?->id)],
            'name' => ['required', 'string', 'max:100', Rule::unique('leave_types', 'name')->ignore($type?->id)],
            'kind' => ['required', Rule::in(['leave', 'duty'])],
            'tracks_balance' => 'required|boolean',
            'default_days' => 'required|numeric|min:0|max:365',
            'max_carry_over' => 'nullable|numeric|min:0|max:365',
            'hr_approval' => 'required|boolean',
            'active' => 'sometimes|boolean',
        ]);
        $data['default_days'] = round($data['default_days'] * 2) / 2;

        return $data;
    }

    private function employeeFor(Request $request, ?string $employeeId)
    {
        $user = $request->user();
        $id = $employeeId ?? $user->employee_id;
        if (! $id) {
            return response()->json(['error' => 'NO_EMPLOYEE_RECORD'], 403);
        }
        $scope = $user->visibleEmployeeIds();
        if ((string) $id !== (string) $user->employee_id && $scope !== null && ! in_array((string) $id, array_map('strval', $scope), true)) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }

        return Employee::find($id) ?? response()->json(['error' => 'NO_EMPLOYEE_RECORD'], 404);
    }

    private function year(Request $request): int
    {
        return (int) ($request->validate(['year' => 'nullable|integer|min:2000|max:2100'])['year']
            ?? Carbon::now(config('attendance.timezone'))->year);
    }

    private function refused(array $result)
    {
        return response()->json(array_filter(['error' => $result['error'], 'detail' => $result['detail'] ?? null]), $result['status']);
    }
}
