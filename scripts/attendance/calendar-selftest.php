<?php
// Run inside attendance-api. No live Graph calls, cache writes or staff updates.
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\CalendarController;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\SummaryPdf;
use App\Services\Microsoft\CalendarHistory;
use App\Services\Microsoft\CalendarPilot;
use App\Services\Microsoft\CalendarReader;
use App\Services\Microsoft\GraphApp;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function check(string $name, bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('FAIL '.$name);
    }
    echo "PASS $name\n";
}

$id = 'SIG-CALENDAR-TEST';
$oid = 'd194e2bc-2f79-4ff0-8df3-fbdfdbe8e2da';
$now = Carbon::parse('2026-12-22 10:30', 'Pacific/Guadalcanal');
Carbon::setTestNow($now);
config(['attendance.calendar.pilot' => [$id, 'UNLINKED'], 'attendance.mail.tenant_id' => 'fake',
    'attendance.mail.client_id' => 'fake', 'attendance.mail.client_secret' => 'fake',
    'attendance.mail.graph_url' => 'https://graph.example/v1.0', 'attendance.timezone' => 'Pacific/Guadalcanal']);
app('cache')->setDefaultDriver('array');
Cache::put(GraphApp::TOKEN_CACHE, 'fake-token', 600);
Http::preventStrayRequests();

$time = fn ($when) => ['timeZone' => 'Central Pacific Standard Time', 'dateTime' => $when.'T00:00:00.0000000'];
$holiday = ['id' => 'occurrence-1', 'isCancelled' => false, 'isOrganizer' => true, 'isAllDay' => true,
    'sensitivity' => 'normal', 'categories' => ['SIG Holiday'], 'showAs' => 'oof',
    'start' => $time('2026-12-21'), 'end' => $time('2026-12-24')];
$meeting = ['id' => 'occurrence-2', 'showAs' => 'busy', 'isAllDay' => false, 'categories' => ['SIG Share Activity'],
    'start' => ['timeZone' => 'UTC', 'dateTime' => '2026-12-21T23:00:00.0000000'],
    'end' => ['timeZone' => 'UTC', 'dateTime' => '2026-12-22T00:00:00.0000000']] + $holiday;
$reader = new CalendarReader;
foreach (['private', 'personal', 'confidential', null] as $level) {
    $hidden = $reader->classify(['sensitivity' => $level, 'categories' => ['SIG Holiday', 'SIG Share Activity']] + $holiday);
    check('generic availability for '.($level ?? 'missing sensitivity'), $hidden['kind'] === 'busy' && ! $hidden['share']);
}
foreach ([['isCancelled' => true], ['showAs' => 'free'], ['responseStatus' => ['response' => 'declined']],
          ['categories' => ['SIG TIME']], ['showAs' => 'tentative']] as $ignore) {
    check('ignored '.json_encode($ignore), $reader->classify($ignore + $holiday) === null);
}
check('invitation cannot mark holiday', $reader->classify(['isOrganizer' => false] + $holiday)['kind'] === 'away');
check('partial-day holiday is generic', $reader->classify(['isAllDay' => false] + $holiday)['kind'] === 'away');
foreach (['SIG Training' => 'training', 'SIG Leave' => 'leave', 'SIG Official Duty' => 'duty',
          'SIG Remote Work' => 'remote', 'SIG Travel' => 'travel'] as $tag => $kind) {
    check($tag, $reader->classify(['categories' => [$tag]] + $holiday)['kind'] === $kind);
}

$mode = 'normal';
$requests = [];
$next = 'https://graph.example/v1.0/users/'.$oid.'/calendarView?$skiptoken=opaque';
Http::fake(function ($req) use (&$mode, &$requests, $holiday, $meeting, $next) {
    $requests[] = [$req->method(), urldecode($req->url())];
    if (str_contains($req->url(), '/events/')) {
        return Http::response(['subject' => 'Shared workshop', 'sensitivity' => $mode === 'private' ? 'private' : 'normal',
            'categories' => $mode === 'unshared' ? [] : ['SIG Share Activity']] + $meeting);
    }
    if ($mode === 'denied') {
        return Http::response(['error' => ['message' => 'private details']], 403);
    }
    if ($mode === 'cancelled') {
        return Http::response(['value' => []]);
    }
    if ($req->url() === $next) {
        return $mode === 'failed' ? Http::response([], 503) : Http::response(['value' => [$meeting, $holiday]]);
    }

    return Http::response(['value' => [$holiday], '@odata.nextLink' => $mode === 'foreign' ? 'https://outside.example/' : $next]);
});

DB::beginTransaction();
try {
    DB::table('settings')->where('key', 'outlook.pilot')->delete();
    Employee::create(['employee_id' => $id, 'source' => 'manual', 'display_name' => 'Calendar Test',
        'hr_reference' => $id, 'employment_status' => 'active', 'entra_object_id' => $oid]);
    $pilot = app(CalendarPilot::class);
    check('default off', ! $pilot->sync($id) && ! $requests);
    $req = Request::create('/settings/calendar');
    $req->setUserResolver(fn () => new User(['role' => 'hr']));
    try {
        app(CalendarController::class)->settings($req, $pilot);
        check('HR settings denied', false);
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        check('HR settings denied', $e->getStatusCode() === 403);
    }
    $pilot->configure(true, 15, 'test');
    check('only linked pilot staff', ! $pilot->sync('OUTSIDE') && ! $pilot->sync('UNLINKED') && ! $requests);
    check('read all pages', $pilot->sync($id) && count($requests) === 2);
    check('bounded minimal query', str_contains($requests[0][1], '2026-12-15T00:00:00+11:00')
        && str_contains($requests[0][1], '2027-03-23T00:00:00+11:00') && ! preg_match('/subject|body|attendees|location/', $requests[0][1]));
    check('interval respected', $pilot->sync($id) && count($requests) === 2);
    $view = $pilot->view($id, $now);
    check('deduplicated overlapping events', count($view['events']) === 2 && ! $view['stale']);
    [$leave, $busy] = $view['events'];
    check('inclusive dates', $leave['kind'] === 'holiday' && $leave['end'] === '2026-12-23 23:59');
    check('UTC converted to local time', $busy['start'] === '2026-12-22 10:00' && $busy['end'] === '2026-12-22 11:00');
    check('no raw ids or subject', ! str_contains(json_encode($view), 'occurrence') && ! str_contains(json_encode($view), $oid));
    check('approved leave not repeated', count($pilot->view($id, $now, false, 'leave')['events']) === 1);
    check('title only for explicitly shared event', $pilot->title($id, $leave['key']) === null
        && $pilot->title($id, $busy['key']) === 'Shared workshop');
    foreach (['private', 'unshared'] as $mode) {
        check('title withheld after '.$mode, $pilot->title($id, $busy['key']) === null);
    }
    check('stale data hidden', $pilot->view($id, $now->copy()->addMinutes(21))['events'] === []);
    check('personal all-day only', count($pilot->suggestions($id, $now)['events']) === 1);
    $reviewer = new class extends User {
        public bool $allowed = true;
        public function visibleEmployeeIds(): ?array { return ['SIG-CALENDAR-TEST']; }
        public function may(string $module, string $action = 'read'): bool { return $this->allowed; }
        public function coversEmployee(string $employeeId): bool { return $employeeId === 'SIG-CALENDAR-TEST'; }
    };
    $reviewer->id = 123;
    $reviewer->username = 'calendar-test';
    $date = $now->toDateString();
    $rows = array_map(fn ($day) => ['employee_id' => $id, 'date' => $day, 'display_name' => 'Test',
        'status' => 'no_record', 'flags' => [], 'leave' => null],
        ['2026-12-14', '2026-12-20', '2026-12-21', $date, '2026-12-23', '2026-12-24']);
    $report = fn ($filter) => CalendarHistory::attach($rows, $pilot, $reviewer,
        $now->copy()->subDays(8), $now->copy()->addDays(2), $filter);
    $pending = $report('pending');
    check('multi-day holiday and exclusive end', count($pending) === 3 && ! $pending[2]['outlook'][0]['can_review']
        && str_contains(CalendarHistory::text($pending[1]), '2026-12-21 – 2026-12-23'));
    check('history gap distinct from empty', count($report('unavailable')) === 1 && count($report('none')) === 2);
    check('busy filter', count($report('busy')) === 1);
    check('redacted history', ! preg_match('/occurrence|Shared workshop/', json_encode(DB::table('outlook_report_days')->where('employee_id', $id)->get())));
    check('daily PDF', str_starts_with(SummaryPdf::daily(['calendar' => true, 'from' => $date, 'to' => $date,
        'days' => [$pending[1]]]), '%PDF-'));
    $controller = app(AttendanceController::class);
    $request = Request::create('/reports/attendance', 'GET', ['from' => $date, 'to' => $date, 'outlook' => 'holiday']);
    $request->setUserResolver(fn () => $reviewer);
    $daily = $controller->report($request);
    check('daily report preserves official totals', count($daily['days']) === 1 && $daily['totals']['leave'] === 0
        && $daily['totals']['no_record'] === 1);
    ob_start();
    $controller->exportCsv($request)->sendContent();
    $csv = ob_get_clean();
    check('filtered CSV contains dates without event IDs', str_contains($csv, 'outlook_activity_and_dates')
        && str_contains($csv, 'Holiday reported · awaiting confirmation (2026-12-21 – 2026-12-23)')
        && ! str_contains($csv, 'occurrence'));
    $reviewer->allowed = false;
    $plain = Request::create('/reports/attendance', 'GET', ['from' => $date, 'to' => $date]);
    $plain->setUserResolver(fn () => $reviewer);
    $restricted = $controller->report($plain);
    check('calendar hidden without reviewer permission', ! $restricted['calendar'] && ! array_key_exists('outlook', $restricted['days'][0]));
    $reviewer->allowed = true;
    $key = $pending[1]['outlook'][0]['key'];
    $reject = function ($code, $target) use ($reviewer, $pilot, $date, $key) {
        try {
            CalendarHistory::review($reviewer, $pilot, $target, $date, $key, true);
            return false;
        } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return $e->getStatusCode() === $code;
        }
    };
    check('outside scope denied', $reject(403, 'OUTSIDE'));
    $reviewer->employee_id = $id;
    check('self confirmation denied', $reject(403, $id));
    $reviewer->employee_id = null;
    $reviewer->allowed = false;
    check('permission required', $reject(403, $id));
    $reviewer->allowed = true;
    CalendarHistory::review($reviewer, $pilot, $id, $date, $key, true);
    check('duplicate confirmation rejected', $reject(409, $id));
    $mode = 'normal';
    check('per-day confirmation survives refresh', $pilot->sync($id, true) && count($report('confirmed')) === 1
        && count($report('pending')) === 2 && $report('confirmed')[0]['status'] === 'no_record');
    CalendarHistory::review($reviewer, $pilot, $id, $date, $key, false);
    check('reopen audited', ! $report('confirmed') && DB::table('audit_events')->where('object_ref', 'employee:'.$id)
        ->whereIn('action', ['calendar.confirmed', 'calendar.reopened'])->count() === 2);
    DB::beginTransaction();
    \App\Models\LeaveRecord::withoutEvents(fn () => \App\Models\LeaveRecord::create([
        'employee_id' => $id, 'start_date' => '2026-12-21', 'end_date' => '2026-12-23',
        'created_by' => DB::table('users')->value('id'), 'category' => 'annual', 'approval_reference' => 'calendar-test', 'days' => 2,
    ]));
    check('approved days cannot be confirmed', $reject(409, $id));
    check('overlapping approved dates not suggested', ! $pilot->suggestions($id, $now)['events']);
    DB::rollBack();
    $pilot->dismiss($id, $leave['key']);
    check('dismiss only affects own list', ! $pilot->suggestions($id, $now)['events'] && count($pilot->view($id, $now)['events']) === 2);
    $mode = 'failed';
    check('failed second page marks stale', ! $pilot->sync($id, true) && $pilot->view($id, $now)['stale']
        && $pilot->status()['staff'][0]['success'] === '2026-12-22 10:30');
    $mode = 'foreign';
    check('reject foreign next link', ! $pilot->sync($id, true) && ! str_contains(json_encode($requests), 'outside.example'));
    $mode = 'denied';
    check('safe denial', ! $pilot->sync($id, true) && $pilot->status()['staff'][0]['error'] === 'Calendar access denied');
    $mode = 'normal';
    check('recovery', $pilot->sync($id, true) && ! $pilot->view($id, $now)['stale']);
    check('ignore exported ids', count($reader->read($oid, $now, ['occurrence-1'])) === 1);
    Carbon::setTestNow($now->copy()->addDays(12));
    check('history beyond refresh window', count($report('holiday')) === 2);
    Carbon::setTestNow($now);
    Cache::put(GraphApp::TOKEN_CACHE, 'fake-token', 600);
    $mode = 'cancelled';
    check('cancellation clears activity', $pilot->sync($id, true) && $pilot->view($id, $now)['events'] === []);
    check('cancelled report cannot be confirmed', ! $report('holiday') && $reject(409, $id));
    $pilot->configure(false, 15, 'test');
    check('disable immediately hides data', $pilot->view($id, $now) === null);
    check('read only', array_unique(array_column($requests, 0)) === ['GET']);
} finally {
    DB::rollBack();
    Carbon::setTestNow();
}
