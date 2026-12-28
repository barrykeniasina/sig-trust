<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Site;
use App\Services\Attendance\DailySummaryService;
use App\Services\Attendance\SummaryPdf;
use App\Services\Attendance\PeriodSummaryService;
use App\Services\Attendance\PersonPdf;
use App\Services\Microsoft\CalendarHistory;
use App\Services\Microsoft\CalendarPilot;
use App\Services\Microsoft\OutlookNotices;
use App\Support\Audit;
use Illuminate\Validation\Rule;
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

    public function today(Request $request)
    {
        $user = $request->user();
        abort_if($user->scope() === 'own' && $user->actingFor()->isEmpty(), 403);
        $filters = $request->validate([
            'department_id' => 'nullable|integer|min:1',
            'site_id' => 'nullable|integer|min:1',
        ]);
        $now = Carbon::now(config('attendance.timezone'));
        $rows = $this->summaries->summarise($user->visibleEmployeeIds(), $now, $now,
            $filters['department_id'] ?? null, $filters['site_id'] ?? null, $now);

        if ($user->may('leave_approval', 'update')) {
            $pilot = app(CalendarPilot::class);
            if ($pilot->enabled()) {
                $eligible = array_fill_keys($pilot->ids(), true);
                foreach ($rows as $index => $row) {
                    $id = (string) $row['employee_id'];
                    $rows[$index]['calendar'] = isset($eligible[$id])
                        ? $pilot->view($id, $now, false, $row['leave'] !== null ? $row['category'] : null) : null;
                }
                $rows = OutlookNotices::attach($rows, $pilot, $user, $now, null);
            }
        }

        return ['as_of' => $now->format('Y-m-d H:i:s'), 'days' => $rows];
    }

    /** GET /reports/attendance: team (supervisor) or organisation (HR/admin/auditor) summary (ATT-09). */
    public function report(Request $request)
    {
        @set_time_limit(180); // up to a year for a whole organisation
        [$from, $to] = $this->range($request);
        $filters = $request->validate([
            'department_id' => 'nullable|integer',
            'site_id' => 'nullable|integer',
            'employee_id' => 'nullable|string|max:50',
            'outlook' => ['nullable', Rule::in(array_merge(CalendarHistory::FILTERS, array_keys(CalendarHistory::LABELS)))],
            'reconciliation' => ['nullable', Rule::in(OutlookNotices::FILTERS)],
        ]);
        $user = $request->user();
        $pilot = $user->may('leave_approval', 'update') ? app(CalendarPilot::class) : null;
        $calendar = $pilot?->enabled() ?? false;
        $filter = $filters['outlook'] ?? null;
        $reconcile = $filters['reconciliation'] ?? null;
        abort_if(($filter || $reconcile) && ! $calendar, 403);
        $scope = $user->visibleEmployeeIds();
        if (! empty($filters['employee_id'])) {
            $scope = $scope === null || in_array($filters['employee_id'], $scope, true) ? [$filters['employee_id']] : [];
        }
        $rows = $this->summaries->summarise($scope, $from, $to, $filters['department_id'] ?? null, $filters['site_id'] ?? null);
        if ($calendar) {
            $rows = CalendarHistory::attach($rows, $pilot, $user, $from, $to, $filter);
            $rows = OutlookNotices::attach($rows, $pilot, $user, now(config('attendance.timezone')), $reconcile);
        }
        Audit::record(Audit::actorFor($request->user()), 'report.viewed', null,
            ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => count($rows)]);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $rows,
            'calendar' => $calendar,
            'totals' => $this->totals($rows),
        ];
    }

    /** Rows in one daily PDF. Larger reports: the CSV, or narrower filters. */
    public const PDF_MAX_ROWS = 3000;

    public function attendancePdf(Request $request)
    {
        $data = $this->report($request);
        if (count($data['days']) > self::PDF_MAX_ROWS) {
            return response('This report has '.number_format(count($data['days'])).' officer-days. A PDF holds at most '
                .number_format(self::PDF_MAX_ROWS).'. Use Export CSV, or choose fewer days, a unit or an officer.', 422, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        Audit::record(Audit::actorFor($request->user()), 'report.exported', null,
            ['from' => $data['from'], 'to' => $data['to'], 'rows' => count($data['days']), 'format' => 'pdf']);

        return response(SummaryPdf::daily($data), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="sig-attendance-'.$data['from'].'-to-'.$data['to'].'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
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
            fwrite($out, "\xEF\xBB\xBF");
            $columns = ['date', 'employee_id', 'name', 'department', 'status', 'first_in', 'last_out', 'worked_hours', 'scheduled_hours', 'shift', 'leave', 'absence_reason', 'holiday', 'flags', 'worked', 'scheduled'];
            if ($data['calendar']) {
                $columns[] = 'outlook_activity_and_dates';
                $columns[] = 'outlook_reconciliation';
            }
            fputcsv($out, $columns, escape: '');
            foreach ($data['days'] as $row) {
                $cells = [$row['date'], $row['employee_id'], $row['display_name'], $row['department'], $row['status'],
                    $row['first_in'], $row['last_out'], self::hours($row['worked_minutes']), self::hours($row['scheduled_minutes']), $row['shift'], $row['leave'],
                    $row['absence'] ? $row['absence']['label'].' ('.$row['absence']['status'].')' : null, $row['holiday'], implode(' ', $row['flags']),
                    self::hm($row['worked_minutes']), self::hm($row['scheduled_minutes'])];
                if ($data['calendar']) {
                    $cells[] = CalendarHistory::text($row);
                    $cells[] = OutlookNotices::text($row);
                }
                // Neutralise spreadsheet formulas in text cells.
                fputcsv($out, array_map(fn ($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'".$c : $c, $cells), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /**
     * GET /reports/summary: the Summary report for a month, quarter, year or range (from, to; or
     * year), optionally one unit. Per-person measures only with "performance" read permission.
     */
    public function summary(Request $request, PeriodSummaryService $periods)
    {
        $summary = $this->buildSummary($request, $periods);
        Audit::record(Audit::actorFor($request->user()), 'report.summary_viewed', null,
            ['from' => $summary['from'], 'to' => $summary['requested_to'], 'department_id' => $request->integer('department_id') ?: null]);

        return $summary;
    }

    /** GET /reports/summary.pdf: the same summary as a PDF. */
    public function summaryPdf(Request $request, PeriodSummaryService $periods)
    {
        $summary = $this->buildSummary($request, $periods);
        Audit::record(Audit::actorFor($request->user()), 'report.summary_exported', null,
            ['from' => $summary['from'], 'to' => $summary['requested_to'], 'department_id' => $request->integer('department_id') ?: null, 'format' => 'pdf']);

        return response(SummaryPdf::render($summary), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.self::summaryFileName($summary, 'pdf').'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * GET /reports/summary.csv: one row per person (with "performance" read permission) or per
     * unit, for Excel.
     */
    public function summaryCsv(Request $request, PeriodSummaryService $periods)
    {
        $summary = $this->buildSummary($request, $periods);
        Audit::record(Audit::actorFor($request->user()), 'report.summary_exported', null,
            ['from' => $summary['from'], 'to' => $summary['requested_to'], 'department_id' => $request->integer('department_id') ?: null, 'format' => 'csv']);
        $perPerson = $summary['per_person'];
        $rows = $perPerson ? $summary['people'] : $summary['units'];
        $pct = fn ($v) => $v === null ? '' : number_format((float) $v, 2, '.', '');

        return response()->streamDownload(function () use ($rows, $perPerson, $pct, $summary) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 for Excel
            $head = $perPerson ? ['Employee number', 'Name', 'Unit'] : ['Unit', 'Staff'];
            fputcsv($out, array_merge($head, ['Period', 'Overall band', 'Days due', 'Attended', 'Leave and duty', 'Explained absence', 'Unexplained absence', 'Unaccounted hours', 'Unaccounted (working days)',
                'Attendance rate %', 'Late arrivals', 'Late without a reason', 'Late % (without a reason)', 'Average minutes late', 'Early departures',
                'Days without a clock-out', 'No clock-out %', 'Hours worked', 'Hours expected', 'Hours %', 'Days left out of hours (no leaving time)', 'Usual first IN', 'Usual last OUT',
                'Kiosk card days', 'Wallet days', 'Computer sign-in days', 'Web days', 'Manual or correction days', 'Concerns']), escape: '');
            foreach ($rows as $r) {
                $who = $perPerson ? [$r['employee_id'], $r['name'], $r['unit']] : [$r['unit'], $r['staff']];
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v, array_merge($who, [
                    $summary['label'], $r['band'] ? ucfirst($r['band']) : 'Not enough days', $r['due'], $r['attended'], $r['leave'], $r['explained'], $r['unexplained'],
                    number_format((float) $r['unaccounted_hours'], 2, '.', ''), number_format((float) $r['unaccounted_days'], 1, '.', ''),
                    $pct($r['attendance_rate']), $r['late'], $r['late_unexplained'], $pct($r['late_unexplained_rate']), $r['average_late_minutes'] ?? '', $r['early_departure'],
                    $r['no_clock_out'], $pct($r['no_clock_out_rate']), self::hours($r['worked_minutes']), self::hours($r['expected_minutes']), $pct($r['hours_rate']), $r['hours_left_out'],
                    $r['usual_in'] ?? '', $r['usual_out'] ?? '', $r['methods']['card'], $r['methods']['wallet'], $r['methods']['computer'], $r['methods']['web'], $r['methods']['manual'],
                    implode('; ', $r['concerns']),
                ])), escape: '');
            }
            fclose($out);
        }, self::summaryFileName($summary, 'csv'), ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** GET /people/{employeeId}/performance: one person's snapshot (scope checked by in_scope). */
    public function person(Request $request, PeriodSummaryService $periods, string $employeeId)
    {
        $snapshot = $this->buildPerson($request, $periods, $employeeId);
        $this->auditPerson($request, 'person.performance_viewed', $snapshot);

        return $snapshot;
    }

    /** GET /people/{employeeId}/performance.pdf */
    public function personPdf(Request $request, PeriodSummaryService $periods, string $employeeId)
    {
        $snapshot = $this->buildPerson($request, $periods, $employeeId);
        $this->auditPerson($request, 'person.performance_exported', $snapshot);

        return self::personPdfResponse($snapshot);
    }

    /** GET /me/performance: the same snapshot of the signed-in person, with their own bands. */
    public function myPerformance(Request $request, PeriodSummaryService $periods)
    {
        abort_unless((bool) $request->user()->employee_id, 404);

        return $this->buildPerson($request, $periods, (string) $request->user()->employee_id);
    }

    /** GET /me/performance.pdf */
    public function myPerformancePdf(Request $request, PeriodSummaryService $periods)
    {
        return self::personPdfResponse($this->myPerformance($request, $periods));
    }

    private function buildPerson(Request $request, PeriodSummaryService $periods, string $employeeId): array
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'year' => 'nullable|integer',
        ]);
        $employee = Employee::with('department')->notDeleted()->findOrFail($employeeId);

        return $periods->person($employee, $request->user()->display_name, $data['from'] ?? null, $data['to'] ?? null,
            isset($data['year']) ? (int) $data['year'] : null);
    }

    private function auditPerson(Request $request, string $action, array $snapshot): void
    {
        Audit::record(Audit::actorFor($request->user()), $action, 'employee:'.$snapshot['employee']['employee_id'],
            ['from' => $snapshot['from'], 'to' => $snapshot['requested_to']]);
    }

    private static function personPdfResponse(array $snapshot)
    {
        $name = 'attendance-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $snapshot['employee']['employee_id'].'-'.$snapshot['label']).'.pdf';

        return response(PersonPdf::render($snapshot), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function buildSummary(Request $request, PeriodSummaryService $periods): array
    {
        @set_time_limit(180);
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'year' => 'nullable|integer',
            'department_id' => 'nullable|integer',
        ]);
        $user = $request->user();

        return $periods->build($user, $data['from'] ?? null, $data['to'] ?? null, isset($data['year']) ? (int) $data['year'] : null,
            isset($data['department_id']) ? (int) $data['department_id'] : null, $user->may('performance', 'read'));
    }

    private static function summaryFileName(array $summary, string $extension): string
    {
        $slug = fn (string $v) => trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($v)), '-');

        return 'summary-report-'.$slug($summary['label']).'-'.($slug($summary['organisation']) ?: 'all').'.'.$extension;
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
            'site_id' => 'required|integer|exists:sites,id,deleted_at,NULL',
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
