<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Site;
use App\Services\Attendance\DailySummaryService;
use App\Services\Attendance\SummaryPdf;
use App\Services\Attendance\YearSummaryService;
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
            fputcsv($out, ['date', 'employee_id', 'name', 'department', 'status', 'first_in', 'last_out', 'worked_hours', 'scheduled_hours', 'shift', 'leave', 'absence_reason', 'holiday', 'flags', 'worked', 'scheduled'], escape: '');
            foreach ($data['days'] as $row) {
                $cells = [$row['date'], $row['employee_id'], $row['display_name'], $row['department'], $row['status'],
                    $row['first_in'], $row['last_out'], self::hours($row['worked_minutes']), self::hours($row['scheduled_minutes']), $row['shift'], $row['leave'],
                    $row['absence'] ? $row['absence']['label'].' ('.$row['absence']['status'].')' : null, $row['holiday'], implode(' ', $row['flags']),
                    self::hm($row['worked_minutes']), self::hm($row['scheduled_minutes'])];
                // Neutralise spreadsheet formulas in text cells.
                fputcsv($out, array_map(fn ($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'".$c : $c, $cells), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** GET /reports/summary: the one-page year summary for a Director / Permanent Secretary. */
    public function summary(Request $request, YearSummaryService $years)
    {
        $data = $this->summaryFilters($request);
        $summary = $years->build($request->user(), $data['year'], $data['department_id'] ?? null);
        Audit::record(Audit::actorFor($request->user()), 'report.summary_viewed', null,
            ['year' => $summary['year'], 'department_id' => $data['department_id'] ?? null]);

        return $summary;
    }

    /** GET /reports/summary.pdf: the same summary on one A4 page. */
    public function summaryPdf(Request $request, YearSummaryService $years)
    {
        $data = $this->summaryFilters($request);
        $summary = $years->build($request->user(), $data['year'], $data['department_id'] ?? null);
        Audit::record(Audit::actorFor($request->user()), 'report.summary_exported', null,
            ['year' => $summary['year'], 'department_id' => $data['department_id'] ?? null]);
        $name = 'attendance-summary-'.$summary['year'].'-'.(preg_replace('/[^a-z0-9]+/', '-', strtolower($summary['organisation'])) ?: 'all').'.pdf';

        return response(SummaryPdf::render($summary), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.trim($name, '-').'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function summaryFilters(Request $request): array
    {
        @set_time_limit(120);
        $data = $request->validate(['year' => 'nullable|integer', 'department_id' => 'nullable|integer']);
        $data['year'] = (int) ($data['year'] ?? Carbon::now(config('attendance.timezone'))->year);

        return $data;
    }

    /** Minutes as hours and minutes: 450 -> "7h 30m". */
    public static function hm(int $minutes): string
    {
        return number_format(intdiv($minutes, 60)).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m';
    }

    /** Minutes as decimal hours with 2 decimal places (450 -> "7.50"). */
    public static function hours(int $minutes): string
    {
        return number_format($minutes / 60, 2, '.', '');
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
            'employees' => Employee::query()->notDeleted()->tap(fn ($q) => $user->limitToVisible($q))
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
        $totals = ['recorded' => 0, 'exception' => 0, 'leave' => 0, 'explained' => 0, 'no_record' => 0, 'late' => 0, 'late_explained' => 0, 'missing_out' => 0, 'worked_minutes' => 0];
        foreach ($rows as $row) {
            $totals[$row['status']]++;
            $totals['worked_minutes'] += $row['worked_minutes'];
            foreach (['late', 'late_explained', 'missing_out'] as $flag) {
                if (in_array($flag, $row['flags'], true)) {
                    $totals[$flag]++;
                }
            }
        }

        return $totals;
    }
}
