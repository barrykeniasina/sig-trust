<?php

namespace App\Http\Controllers\Api;

use App\Models\LeaveType;
use App\Models\Notification;
use App\Services\Attendance\DailySummaryService;
use App\Services\Attendance\WebClock;
use App\Services\Identity\ApplicationAccess;
use App\Services\Leave\LeaveService;
use App\Services\Requests\MyApprovals;
use App\Services\Requests\MyRequests;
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
        }
        if (MyRequests::sources($user)) {
            $cards['requests'] = fn () => app(MyRequests::class)->all($user)->take(5)->values();
        }
        foreach (MyApprovals::sources($user) as $source) {
            $cards[$source.'Tasks'] = fn () => app(MyApprovals::class)->of($user, $source)->count();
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

    public function team(Request $request)
    {
        $user = $request->user();
        abort_if($user->scope() === 'own' && $user->actingFor()->isEmpty(), 403);
        $now = now(config('attendance.timezone'));
        $rows = $this->days->summarise($user->visibleEmployeeIds(), $now, $now, liveAt: $now, includeDaysOff: true);

        return ['total' => count($rows), 'categories' => array_count_values(array_column($rows, 'category'))];
    }
}
