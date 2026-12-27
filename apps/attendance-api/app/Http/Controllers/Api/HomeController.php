<?php

namespace App\Http\Controllers\Api;

use App\Models\AbsenceReason;
use App\Models\CorrectionRequest;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Models\User;
use App\Services\Attendance\DailySummaryService;
use App\Services\Attendance\WebClock;
use App\Services\Identity\ApplicationAccess;
use App\Services\Leave\LeaveService;
use App\Support\Modules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class HomeController
{
    public function __construct(private readonly LeaveService $leave, private readonly DailySummaryService $days) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $now = now(config('attendance.timezone'));
        $id = $user->employee_id;
        $cards = [];
        if ($id && $user->may('self_service')) {
            $cards['webClock'] = fn () => WebClock::enabled();
            $cards['attendance'] = function () use ($id, $now) {
                $day = $this->days->summarise([$id], $now, $now, liveAt: $now, includeDaysOff: true)[0] ?? null;

                return $day ? array_intersect_key($day, array_flip(['category', 'first_in', 'last_out', 'holiday'])) : null;
            };
        }
        if ($id && $user->may('my_leave')) {
            $cards['balances'] = function () use ($id, $now) {
                $balances = $this->leave->balances([$id], $now->year)[$id] ?? [];

                return LeaveType::where('active', true)->whereIn('code', ['annual', 'sick'])
                    ->whereIn('id', array_keys($balances))->orderBy('code')->get()
                    ->map(fn ($type) => ['code' => $type->code, 'available' => $balances[$type->id]['available']]);
            };
            $cards['leave'] = fn () => $this->recentLeave($user);
        }
        if ($id && $user->may('self_service', 'create')) {
            foreach (['corrections' => CorrectionRequest::class, 'absence' => AbsenceReason::class] as $key => $model) {
                $cards[$key] = fn () => $model::where('employee_id', $id)->latest()->orderByDesc('id')
                    ->limit(5)->get(['id', 'created_at', 'status'])->map(fn ($row) => [
                        'id' => $row->id, 'at' => $row->created_at->timestamp, 'status' => $row->status,
                    ]);
            }
        }
        if ($user->may('leave_approval') || $user->may('leave_admin') || ($id && $user->takesApprovals()) || $user->actingFor()->isNotEmpty()) {
            $cards['leaveTasks'] = fn () => $this->leaveTasks($user);
        }
        foreach ([
            'correctionTasks' => ['attendance_review', CorrectionRequest::class, 'requested_by'],
            'absenceTasks' => ['absence', AbsenceReason::class, 'submitted_by'],
        ] as $key => [$module, $model, $actor]) {
            if ($user->may($module) && $user->may($module, 'update')) {
                $cards[$key] = fn () => $model::where('status', 'pending')->tap(fn ($q) => $user->limitToVisible($q))
                    ->when($id, fn ($q) => $q->where('employee_id', '<>', $id))
                    ->where($actor, '<>', $user->id)->count();
            }
        }
        if ($user->role === Modules::LOCKED_ROLE) {
            $cards['syncWarnings'] = fn () => app(ApplicationAccess::class)->syncWarnings();
            $cards['failedMail'] = fn () => Notification::where('mail_status', 'failed')
                ->where('mail_at', '>=', now('UTC')->subDay())->count();
        }
        if ($user->may('workflows') && $user->may('workflows', 'update')) {
            $cards['review'] = fn () => DB::table('approval_tasks as t')
                ->join('approval_requests as r', 'r.id', '=', 't.request_id')
                ->where('r.request_type', 'leave')->where('r.status', 'in_progress')->where('t.status', 'open')
                ->where(fn ($q) => $q->where('t.needs_review', true)->orWhere('t.late', true))
                ->pluck('r.unit_id')->filter(fn ($unit) => $user->coversUnit((int) $unit))->count();
        }

        $result = ['asOf' => $now->toIso8601String()];
        foreach ($cards as $key => $load) {
            try {
                $result[$key] = $load();
            } catch (\Throwable $e) {
                Log::warning('Home card unavailable', ['card' => $key, 'exception' => $e::class]);
                $result[$key] = null;
            }
        }

        return $result;
    }

    private function recentLeave(User $user)
    {
        return LeaveRequest::with('type')->where('employee_id', $user->employee_id)
            ->latest()->orderByDesc('id')->limit(5)->get(['id', 'leave_type_id', 'status', 'created_at'])
            ->map(function ($row) {
                $route = $row->isPending() ? $this->leave->workflow->route($row) : null;
                $stage = $route?->status === 'in_progress'
                    ? DB::table('approval_tasks as t')->join('approval_route_steps as s', 's.id', '=', 't.step_id')
                        ->where('t.request_id', $route->id)->where('t.status', 'open')->value('s.name') : null;

                return ['id' => $row->id, 'at' => $row->created_at->timestamp, 'name' => $row->type->name,
                    'status' => $route?->status === 'returned' ? 'returned' : $row->status, 'stage' => $stage];
            });
    }

    private function leaveTasks(User $user): int
    {
        $ids = $this->leave->workflow->assigned($user);
        $count = $ids ? LeaveRequest::whereIn('status', LeaveRequest::PENDING)->whereIntegerInRaw('id', $ids)->count() : 0;
        if ($user->may('leave_approval')) {
            // Only legacy requests use the supervisor/HR decision path.
            $count += LeaveRequest::whereIn('status', LeaveRequest::PENDING)
                ->tap(fn ($q) => $user->limitToVisible($q))
                ->whereNotExists(fn ($q) => $q->from('approval_requests')->where('request_type', 'leave')
                    ->whereColumn('subject_id', 'leave_requests.id'))
                ->get(['id', 'employee_id', 'status', 'supervisor_decided_by'])
                ->filter(fn ($row) => $this->leave->decisionFor($user, $row) !== null)->count();
        }

        return $count;
    }

    public function team(Request $request)
    {
        $user = $request->user();
        abort_if($user->scope() === 'own' && $user->actingFor()->isEmpty(), 403);
        $now = now(config('attendance.timezone'));
        $rows = $this->days->summarise($user->visibleEmployeeIds(), $now, $now, liveAt: $now, includeDaysOff: true);

        return ['total' => count($rows), 'categories' => array_count_values(array_column($rows, 'category'))];
    }
}
