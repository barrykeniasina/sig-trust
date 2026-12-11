<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payroll\HeadcountCheck;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Payroll headcount check: upload a pay period's payroll list, see and review the findings. */
class PayrollCheckController extends Controller
{
    public const MAX_DAYS = 62;

    public function __construct(private readonly HeadcountCheck $check) {}

    /**
     * Payroll runs belong to the organisation of the person who uploaded them (null: uploaded
     * by someone who sees everyone). Users see the runs of their organisation and below.
     */
    private function runs(Request $request)
    {
        $units = $request->user()->unitIds();

        return DB::table('payroll_runs')->whereNull('payroll_runs.deleted_at')->when($units !== null, fn ($q) => $q->whereIn('payroll_runs.department_id', $units ?: [0]));
    }

    private function runOrFail(Request $request, int $id): object
    {
        $run = $this->runs($request)->leftJoin('users', 'users.id', '=', 'payroll_runs.created_by')
            ->where('payroll_runs.id', $id)->first(['payroll_runs.*', 'users.display_name as uploaded_by']);
        abort_unless($run, 404);

        return $run;
    }

    public function index(Request $request)
    {
        return ['runs' => $this->runs($request)->leftJoin('users', 'users.id', '=', 'payroll_runs.created_by')
            ->orderByDesc('payroll_runs.period_to')->orderByDesc('payroll_runs.id')->limit(100)
            ->get(['payroll_runs.*', 'users.display_name as uploaded_by'])
            ->map(fn ($r) => $this->runSummary($r))];
    }

    /** POST /payroll/runs {label, period_from, period_to, file_name, csv} */
    public function store(Request $request)
    {
        $today = Carbon::now(config('attendance.timezone'))->toDateString();
        $data = $request->validate([
            'label' => 'required|string|max:100',
            'period_from' => 'required|date_format:Y-m-d',
            'period_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_from', 'before_or_equal:'.$today],
            'file_name' => 'nullable|string|max:200',
            'csv' => 'required|string|max:5000000',
        ], ['period_to.before_or_equal' => 'The pay period must have ended: attendance is compared over the whole period.']);
        if (Carbon::parse($data['period_from'])->diffInDays(Carbon::parse($data['period_to'])) >= self::MAX_DAYS) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['period_from' => ['A pay period can be at most '.self::MAX_DAYS.' days.']]], 422);
        }
        $parsed = $this->check->parse($data['csv']);
        if (isset($parsed['error'])) {
            return response()->json(['error' => $parsed['error'], 'errors' => ['csv' => [$parsed['message']]]], 422);
        }
        $sha = hash('sha256', $data['csv']);
        if ($this->runs($request)->where('file_sha256', $sha)->where('period_from', $data['period_from'])->where('period_to', $data['period_to'])->exists()) {
            return response()->json(['error' => 'PAYROLL_DUPLICATE'], 409);
        }
        $user = $request->user();
        $id = DB::transaction(function () use ($data, $parsed, $sha, $user) {
            $id = DB::table('payroll_runs')->insertGetId([
                'label' => trim($data['label']), 'period_from' => $data['period_from'], 'period_to' => $data['period_to'],
                'file_name' => $data['file_name'] ?? null, 'file_sha256' => $sha, 'line_count' => count($parsed['lines']),
                'created_by' => $user->id, 'created_at' => now()->format('Y-m-d H:i:s.v'),
                'department_id' => $user->scope() === 'all' ? null : $user->department_id,
            ]);
            foreach (array_chunk($parsed['lines'], 300) as $chunk) {
                DB::table('payroll_lines')->insert(array_map(fn ($l) => $l + ['payroll_run_id' => $id], $chunk));
            }

            return $id;
        });
        // No names or numbers in the audit trail: the run id and counts only.
        Audit::record(Audit::actorFor($user), 'payroll.uploaded', 'payroll-run:'.$id, [
            'period' => $data['period_from'].'..'.$data['period_to'], 'lines' => count($parsed['lines']), 'sha256' => $sha,
        ]);

        return response()->json(['id' => $id, 'lines' => count($parsed['lines']), 'ignored_columns' => $parsed['ignored']], 201);
    }

    public function show(Request $request, int $id)
    {
        $run = $this->runOrFail($request, $id);
        $lines = DB::table('payroll_lines')->leftJoin('users', 'users.id', '=', 'payroll_lines.reviewed_by')
            ->where('payroll_run_id', $id)->orderBy('line_no')->get(['payroll_lines.*', 'users.display_name as reviewer_name']);
        $result = $this->check->compare($lines, substr((string) $run->period_from, 0, 10), substr((string) $run->period_to, 0, 10),
            $request->user()->visibleEmployeeIds());

        return ['run' => $this->runSummary($run)] + $result + ['low_attendance_below' => HeadcountCheck::LOW_ATTENDANCE];
    }

    /** POST /payroll/runs/{id}/reviews {line_id, status: explained|investigate|clear, note} */
    public function review(Request $request, int $id)
    {
        $data = $request->validate([
            'line_id' => 'required|integer',
            'status' => 'required|in:explained,investigate,clear',
            'note' => 'required_unless:status,clear|nullable|string|min:3|max:1000',
        ]);
        $this->runOrFail($request, $id);
        $line = DB::table('payroll_lines')->where('payroll_run_id', $id)->where('id', $data['line_id'])->first();
        abort_unless($line, 404);
        $user = $request->user();
        if ($user->employee_id !== null && strcasecmp((string) $user->employee_id, (string) $line->employee_number) === 0) {
            return response()->json(['error' => 'OWN_RECORD_NOT_ALLOWED'], 403);
        }
        $clear = $data['status'] === 'clear';
        DB::table('payroll_lines')->where('id', $line->id)->update([
            'review_status' => $clear ? null : $data['status'],
            'review_note' => $clear ? null : $data['note'],
            'reviewed_by' => $clear ? null : $user->id,
            'reviewed_at' => $clear ? null : now()->format('Y-m-d H:i:s.v'),
        ]);
        Audit::record(Audit::actorFor($user), 'payroll.reviewed', 'payroll-run:'.$id, ['line' => (int) $line->line_no, 'status' => $data['status']]);

        return ['status' => $clear ? null : $data['status']];
    }

    public function destroy(Request $request, int $id)
    {
        $run = $this->runOrFail($request, $id);
        // Soft: the run and its lines stay, hidden (Administration → Deleted items restores it).
        DB::table('payroll_runs')->where('id', $id)->update(['deleted_at' => now()->format('Y-m-d H:i:s.v'), 'deleted_by' => $request->user()->id]);
        Audit::record(Audit::actorFor($request->user()), 'payroll.removed', 'payroll-run:'.$id, ['lines' => (int) $run->line_count]);

        return response()->noContent();
    }

    public function exportCsv(Request $request, int $id)
    {
        $data = $this->show($request, $id);
        Audit::record(Audit::actorFor($request->user()), 'payroll.exported', 'payroll-run:'.$id);
        $safe = fn ($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'".$c : $c;

        return response()->streamDownload(function () use ($data, $safe) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['line', 'employee_number', 'payroll_name', 'record_name', 'record_status', 'expected_days', 'attended_days',
                'leave_days', 'findings', 'review', 'review_note'], escape: '');
            foreach ($data['lines'] as $l) {
                fputcsv($out, array_map($safe, [$l['line_no'], $l['employee_number'], $l['name'], $l['employee']['display_name'] ?? null,
                    $l['employee']['status'] ?? null, $l['stats']['expected_days'] ?? null, $l['stats']['attended_days'] ?? null,
                    $l['stats']['leave_days'] ?? null, implode(' ', $l['findings']), $l['review']['status'] ?? null, $l['review']['note'] ?? null]), escape: '');
            }
            foreach ($data['not_on_payroll'] as $m) {
                fputcsv($out, array_map($safe, [null, $m['employee_id'], null, $m['display_name'], 'active', $m['stats']['expected_days'],
                    $m['stats']['attended_days'], $m['stats']['leave_days'], 'not_on_payroll', null, null]), escape: '');
            }
            fclose($out);
        }, "payroll-check-{$id}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function runSummary(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'label' => $r->label,
            'period_from' => substr((string) $r->period_from, 0, 10),
            'period_to' => substr((string) $r->period_to, 0, 10),
            'file_name' => $r->file_name,
            'lines' => (int) $r->line_count,
            'uploaded_by' => $r->uploaded_by ?? null,
            'uploaded_at' => Carbon::parse($r->created_at, 'UTC')->setTimezone(config('attendance.timezone'))->format('Y-m-d H:i'),
        ];
    }
}
