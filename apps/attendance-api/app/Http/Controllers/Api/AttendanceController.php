<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Site;
use App\Services\Attendance\DailySummaryService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Officer, supervisor and HR attendance views, manual entries and exports. */
class AttendanceController extends Controller
{
    public function __construct(private readonly DailySummaryService $summaries) {}

    /** GET /me/attendance: the signed-in officer's own records (ATT-06). */
    public function mine(Request $request)
    {
        $user = $request->user();
        if (! $user->employee_id) {
            return ['days' => [], 'note' => 'This account is not linked to an employee record.'];
        }
        [$from, $to] = $this->range($request);

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(),
            'days' => $this->summaries->summarise([$user->employee_id], $from, $to)];
    }

    /** GET /reports/attendance: team (supervisor) or organisation (HR/admin/auditor) summary (ATT-09). */
    public function report(Request $request)
    {
        [$from, $to] = $this->range($request);
        $filters = $request->validate([
            'department_id' => 'nullable|integer',
            'site_id' => 'nullable|integer',
            'employee_id' => 'nullable|string|max:50',
        ]);
        $scope = $request->user()->visibleEmployeeIds();
        if (! empty($filters['employee_id'])) {
            $scope = $scope === null || in_array($filters['employee_id'], $scope, true) ? [$filters['employee_id']] : [];
        }
        $rows = $this->summaries->summarise($scope, $from, $to, $filters['department_id'] ?? null, $filters['site_id'] ?? null);
        Audit::record(Audit::actorFor($request->user()), 'report.viewed', null,
            ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => count($rows)]);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $rows,
            'totals' => $this->totals($rows),
        ];
    }

    /** GET /reports/attendance.csv: export for HR reconciliation (ATT-10; no payroll impact). */
    public function exportCsv(Request $request)
    {
        $data = $this->report($request);
        Audit::record(Audit::actorFor($request->user()), 'report.exported', null,
            ['from' => $data['from'], 'to' => $data['to'], 'rows' => count($data['days'])]);
        $filename = "sig-attendance-{$data['from']}-to-{$data['to']}.csv";

        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['date', 'employee_id', 'name', 'department', 'status', 'first_in', 'last_out', 'worked_minutes', 'scheduled_minutes', 'shift', 'leave', 'holiday', 'flags'], escape: '');
            foreach ($data['days'] as $row) {
                $cells = [$row['date'], $row['employee_id'], $row['display_name'], $row['department'], $row['status'],
                    $row['first_in'], $row['last_out'], $row['worked_minutes'], $row['scheduled_minutes'], $row['shift'], $row['leave'], $row['holiday'], implode(' ', $row['flags'])];
                // Neutralise spreadsheet formulas in text cells.
                fputcsv($out, array_map(fn ($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'".$c : $c, $cells), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** GET /reference: departments, sites and employees visible to the user (filters and forms). */
    public function reference(Request $request)
    {
        $user = $request->user();
        // Units within scope; officers: their own unit only.
        $units = $user->scope() === 'own' ? array_filter([$user->employee?->department_id]) : $user->unitIds();

        return [
            'departments' => Department::when($units !== null, fn ($q) => $q->whereIn('id', $units ?: [0]))
                ->orderBy('name')->get(['id', 'name', 'parent_id', 'kind', 'active']),
            'sites' => Site::orderBy('name')->get(['id', 'name', 'active']),
            'employees' => Employee::query()->tap(fn ($q) => $user->limitToVisible($q))
                ->orderBy('display_name')->get(['employee_id', 'display_name', 'employment_status', 'department_id']),
            'timezone' => config('attendance.timezone'),
        ];
    }

    /** POST /manual-events: alternative attendance for no phone / outage (ATT-05, ATT-11). */
    public function storeManual(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'employee_id' => 'required|string|max:50',
            'event_type' => 'required|in:IN,OUT',
            'occurred_at' => 'required|date_format:Y-m-d\TH:i',
            'site_id' => 'required|integer|exists:sites,id',
            'reason' => 'required|string|min:5|max:500',
        ]);
        $scope = $user->visibleEmployeeIds();
        if ($scope !== null && ! in_array($data['employee_id'], $scope, true)) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }
        if ($user->employee_id === $data['employee_id']) {
            return response()->json(['error' => 'SELF_ENTRY_NOT_ALLOWED'], 403);
        }
        $employee = Employee::findOrFail($data['employee_id']);
        $occurred = Carbon::createFromFormat('Y-m-d\TH:i', $data['occurred_at'], config('attendance.timezone'))->utc();
        if ($occurred->isFuture()) {
            throw ValidationException::withMessages(['occurred_at' => 'Manual entries cannot be in the future.']);
        }
        $event = AttendanceEvent::create([
            'employee_id' => $employee->employee_id,
            'site_id' => $data['site_id'],
            'event_type' => $data['event_type'],
            'occurred_at' => $occurred,
            'source' => 'manual',
            'created_by' => $user->id,
            'note' => $data['reason'],
            'recorded_at' => Carbon::now('UTC'),
        ]);
        Audit::record(Audit::actorFor($user), 'event.manual_created', 'event:'.$event->id,
            ['employee' => $employee->employee_id, 'type' => $data['event_type']]);

        return response()->json(['id' => $event->id], 201);
    }

    /** @return array{0: Carbon, 1: Carbon} local dates */
    private function range(Request $request): array
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $tz = config('attendance.timezone');
        $to = isset($data['to']) ? Carbon::createFromFormat('Y-m-d', $data['to'], $tz)->startOfDay() : Carbon::now($tz)->startOfDay();
        $from = isset($data['from']) ? Carbon::createFromFormat('Y-m-d', $data['from'], $tz)->startOfDay() : $to->copy()->subDays(13);
        if ($from->gt($to) || $from->diffInDays($to) >= DailySummaryService::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => 'Choose a range of at most '.DailySummaryService::MAX_DAYS.' days.']);
        }

        return [$from, $to];
    }

    private function totals(array $rows): array
    {
        $totals = ['recorded' => 0, 'exception' => 0, 'leave' => 0, 'no_record' => 0, 'late' => 0, 'missing_out' => 0, 'worked_minutes' => 0];
        foreach ($rows as $row) {
            $totals[$row['status']]++;
            $totals['worked_minutes'] += $row['worked_minutes'];
            foreach (['late', 'missing_out'] as $flag) {
                if (in_array($flag, $row['flags'], true)) {
                    $totals[$flag]++;
                }
            }
        }

        return $totals;
    }
}
