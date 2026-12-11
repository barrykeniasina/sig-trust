<?php

namespace App\Services\Payroll;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Services\Attendance\WorkCalendar;
use App\Services\Organisation\OrgStructure;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Compares the people on a payroll list with the staff records and with attendance in the
 * pay period. Findings are leads for HR to check, never conclusions: someone can be paid
 * correctly without clocking in (field work, not yet enrolled, kiosk down).
 *
 * Per payroll line:
 * - duplicate        the employee number appears more than once on the list
 * - not_in_records   no staff record with this number
 * - other_organisation  the person works in another organisation (details not shown)
 * - inactive         the staff record is not active
 * - name_differs     the name on the list does not match the staff record
 * - not_enrolled     no card, no wallet credential and never clocked in: attendance cannot show anything yet
 * - no_attendance    expected at work in the period, on no leave, and never clocked in
 * - low_attendance   clocked in on less than half of the expected days
 * And active staff who are not on the list at all (not_on_payroll).
 */
class HeadcountCheck
{
    public const LOW_ATTENDANCE = 0.5;

    public const MAX_LINES = 20000;

    /** Column names accepted for each field (lower case, spaces and punctuation ignored). */
    private const COLUMNS = [
        'number' => ['employeeid', 'employeenumber', 'employeeno', 'empno', 'empid', 'staffid', 'staffnumber', 'staffno', 'payrollnumber', 'payrollno', 'number', 'id'],
        'name' => ['name', 'fullname', 'employeename', 'staffname', 'displayname'],
        'unit' => ['unit', 'department', 'ministry', 'division', 'costcentre', 'costcenter', 'organisation', 'organization'],
    ];

    public function __construct(private readonly OrgStructure $org) {}

    /**
     * @return array{lines: list<array{line_no: int, employee_number: string, name: ?string, unit: ?string}>, ignored: list<string>}|array{error: string, message: string}
     */
    public function parse(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), preg_split('/\r\n|\n|\r/', trim($csv)));
        $header = array_map(fn ($h) => preg_replace('/[^a-z0-9]/', '', strtolower((string) $h)), $rows[0] ?? []);
        $at = [];
        foreach (self::COLUMNS as $field => $names) {
            foreach ($names as $name) {
                $i = array_search($name, $header, true);
                if ($i !== false) {
                    $at[$field] = $i;
                    break;
                }
            }
        }
        if (! isset($at['number'])) {
            return ['error' => 'PAYROLL_NO_NUMBER_COLUMN', 'message' => 'The file needs a column with the employee number (e.g. "Employee number").'];
        }
        if (count($rows) - 1 > self::MAX_LINES) {
            return ['error' => 'PAYROLL_TOO_LARGE', 'message' => 'At most '.self::MAX_LINES.' lines per file.'];
        }
        $lines = [];
        foreach (array_slice($rows, 1) as $i => $row) {
            $number = trim((string) ($row[$at['number']] ?? ''));
            if ($number === '') {
                continue;
            }
            $cell = fn ($field) => isset($at[$field]) && trim((string) ($row[$at[$field]] ?? '')) !== '' ? mb_substr(trim($row[$at[$field]]), 0, 200) : null;
            $lines[] = ['line_no' => $i + 2, 'employee_number' => mb_substr($number, 0, 50), 'name' => $cell('name'), 'unit' => $cell('unit')];
        }
        if (! $lines) {
            return ['error' => 'PAYROLL_EMPTY', 'message' => 'The file has no lines with an employee number.'];
        }
        $used = array_values($at);
        $ignored = array_values(array_filter($rows[0], fn ($h, $i) => ! in_array($i, $used, true) && trim((string) $h) !== '', ARRAY_FILTER_USE_BOTH));

        return ['lines' => $lines, 'ignored' => $ignored];
    }

    /**
     * @param  iterable<object>  $lines  payroll_lines rows
     * @return array{lines: list<array>, not_on_payroll: list<array>, summary: array<string, int>}
     */
    public function compare(iterable $lines, string $from, string $to, ?array $scope = null): array
    {
        // $scope: employee ids the viewer may see (null: everyone). A payroll line for someone
        // in another organisation is flagged as such, without their details or attendance.
        $inScope = $scope === null ? null : array_flip(array_map('strval', $scope));
        $tz = config('attendance.timezone');
        $employees = Employee::all();
        $byNumber = [];
        foreach ($employees as $e) {
            $byNumber[strtoupper((string) $e->employee_id)] = $e;
            if ($e->hr_reference) {
                $byNumber[strtoupper((string) $e->hr_reference)] ??= $e;
            }
        }
        $ids = $employees->pluck('employee_id')->map(fn ($id) => (string) $id)->all();
        $calendar = new WorkCalendar($this->org, $ids, $from, $to);
        $days = array_map(fn ($d) => $d->toDateString(), iterator_to_array(CarbonPeriod::create($from, $to)));

        // Days with a clock-in or clock-out, per person (by date range: no long ID lists).
        $attended = [];
        AttendanceEvent::effective()
            ->where('occurred_at', '>=', Carbon::parse($from, $tz)->startOfDay()->utc())
            ->where('occurred_at', '<', Carbon::parse($to, $tz)->addDay()->startOfDay()->utc())
            ->get(['employee_id', 'occurred_at'])
            ->each(function ($e) use (&$attended, $tz) {
                $attended[(string) $e->employee_id][$e->occurred_at->copy()->setTimezone($tz)->toDateString()] = true;
            });
        $leave = LeaveRecord::current()->where('start_date', '<=', $to)->where('end_date', '>=', $from)->get()->groupBy(fn ($l) => (string) $l->employee_id);
        $enrolled = array_flip(array_map('strval', array_merge(
            DB::table('attendance_events')->distinct()->pluck('employee_id')->all(),
            DB::table('employee_cards')->where('status', 'active')->distinct()->pluck('employee_id')->all(),
            DB::table('credential_references')->distinct()->pluck('employee_id')->all(),
        )));

        $stats = function (Employee $e) use ($calendar, $days, $attended, $leave) {
            $id = (string) $e->employee_id;
            $scheduled = $onLeave = $present = 0;
            foreach ($days as $date) {
                if (! $calendar->isWorkDay($e, $date)) {
                    continue;
                }
                $scheduled++;
                $away = ($leave->get($id) ?? collect())->contains(fn ($l) => $l->start_date->toDateString() <= $date && $l->end_date->toDateString() >= $date);
                if ($away) {
                    $onLeave++;
                } elseif (isset($attended[$id][$date])) {
                    $present++;
                }
            }
            $expected = $scheduled - $onLeave;

            return ['scheduled_days' => $scheduled, 'leave_days' => $onLeave, 'expected_days' => $expected, 'attended_days' => $present,
                'rate' => $expected > 0 ? round($present / $expected, 2) : null];
        };

        $counts = [];
        foreach ($lines as $line) {
            $counts[strtoupper($line->employee_number)] = ($counts[strtoupper($line->employee_number)] ?? 0) + 1;
        }
        $onPayroll = [];
        $out = [];
        foreach ($lines as $line) {
            $employee = $byNumber[strtoupper($line->employee_number)] ?? null;
            $findings = [];
            $stat = null;
            if ($counts[strtoupper($line->employee_number)] > 1) {
                $findings[] = 'duplicate';
            }
            if ($employee && $inScope !== null && ! isset($inScope[(string) $employee->employee_id])) {
                $findings[] = 'other_organisation';
                $employee = null;
            } elseif (! $employee) {
                $findings[] = 'not_in_records';
            } else {
                $onPayroll[(string) $employee->employee_id] = true;
                if (! $employee->isActive()) {
                    $findings[] = 'inactive';
                }
                if ($line->name && ! self::sameName($line->name, $employee->display_name)) {
                    $findings[] = 'name_differs';
                }
                $stat = $stats($employee);
                if (! isset($enrolled[(string) $employee->employee_id])) {
                    $findings[] = 'not_enrolled';
                } elseif ($stat['expected_days'] > 0 && $stat['attended_days'] === 0) {
                    $findings[] = 'no_attendance';
                } elseif ($stat['rate'] !== null && $stat['rate'] < self::LOW_ATTENDANCE) {
                    $findings[] = 'low_attendance';
                }
            }
            $out[] = [
                'id' => (int) $line->id,
                'line_no' => (int) $line->line_no,
                'employee_number' => $line->employee_number,
                'name' => $line->name,
                'unit' => $line->unit,
                'employee' => $employee ? [
                    'employee_id' => $employee->employee_id,
                    'display_name' => $employee->display_name,
                    'status' => $employee->employment_status,
                    'unit' => $this->org->units()->get($employee->department_id)?->name,
                ] : null,
                'stats' => $stat,
                'findings' => $findings,
                'review' => $line->review_status ? [
                    'status' => $line->review_status, 'note' => $line->review_note,
                    'by' => $line->reviewer_name ?? null,
                    'at' => $line->reviewed_at ? Carbon::parse($line->reviewed_at, 'UTC')->setTimezone($tz)->format('Y-m-d H:i') : null,
                ] : null,
            ];
        }

        $missing = [];
        foreach ($employees as $e) {
            if ($e->isActive() && ! isset($onPayroll[(string) $e->employee_id])
                && ($inScope === null || isset($inScope[(string) $e->employee_id]))) {
                $missing[] = [
                    'employee_id' => $e->employee_id,
                    'display_name' => $e->display_name,
                    'unit' => $this->org->units()->get($e->department_id)?->name,
                    'source' => $e->source,
                    'enrolled' => isset($enrolled[(string) $e->employee_id]),
                    'stats' => $stats($e),
                ];
            }
        }

        $summary = ['lines' => count($out), 'matched' => count(array_filter($out, fn ($l) => $l['employee'])), 'clear' => 0, 'not_on_payroll' => count($missing)];
        foreach (['duplicate', 'not_in_records', 'other_organisation', 'inactive', 'name_differs', 'not_enrolled', 'no_attendance', 'low_attendance'] as $f) {
            $summary[$f] = count(array_filter($out, fn ($l) => in_array($f, $l['findings'], true)));
        }
        $summary['clear'] = count(array_filter($out, fn ($l) => ! $l['findings']));
        $summary['open'] = count(array_filter($out, fn ($l) => $l['findings'] && ! $l['review']));

        return ['lines' => $out, 'not_on_payroll' => $missing, 'summary' => $summary];
    }

    /** Same person if most name words match, in any order, ignoring case, dots and commas. */
    public static function sameName(string $a, string $b): bool
    {
        $words = fn ($s) => array_values(array_unique(array_filter(preg_split('/[^a-z]+/', strtolower($s)), fn ($w) => strlen($w) > 1)));
        [$x, $y] = [$words($a), $words($b)];
        if (! $x || ! $y) {
            return true;
        }

        return count(array_intersect($x, $y)) / min(count($x), count($y)) >= 0.5;
    }
}
