<?php
// Run inside attendance-api. Outlook leave reconciliation (1.1.18). Fake Graph, rolled back.
use App\Http\Controllers\Api\AttendanceController;
use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\Attendance\SummaryPdf;
use App\Services\Leave\LeaveService;
use App\Services\Microsoft\CalendarPilot;
use App\Services\Microsoft\GraphApp;
use App\Services\Microsoft\OutlookCalendar;
use App\Services\Microsoft\OutlookNotices;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

function refused(int $code, callable $fn): bool
{
    try {
        $fn();

        return false;
    } catch (HttpException $e) {
        return $e->getStatusCode() === $code;
    }
}

$id = 'SIG-RECON-TEST';
$oid = '5d0c7a51-8f3e-4c43-9a51-1f3b0c6e2a11';
$tz = 'Pacific/Guadalcanal';
$now = Carbon::parse('2026-12-22 10:30', $tz);
Carbon::setTestNow($now);
config(['attendance.entra.tenant_id' => 'fake', 'attendance.mail.tenant_id' => 'fake',
    'attendance.mail.client_id' => 'fake', 'attendance.mail.client_secret' => 'fake',
    'attendance.mail.graph_url' => 'https://graph.example/v1.0', 'attendance.timezone' => $tz,
    'attendance.calendar.driver' => 'off']);
app('cache')->setDefaultDriver('array');
Cache::put(GraphApp::TOKEN_CACHE, 'fake-token', 600);
Http::preventStrayRequests();

$at = fn ($when) => ['timeZone' => 'Central Pacific Standard Time', 'dateTime' => $when.'.0000000'];
$event = fn ($id, $from, $to, $category, $showAs = 'oof') => ['id' => $id, 'isCancelled' => false, 'isOrganizer' => true,
    'isAllDay' => true, 'sensitivity' => 'normal', 'categories' => $category ? [$category] : [], 'showAs' => $showAs,
    'start' => $at($from.'T00:00:00'), 'end' => $at($to.'T00:00:00')];
$events = [
    $event('graph-holiday-1', '2026-12-21', '2026-12-24', 'SIG Holiday'),
    $event('graph-away-1', '2027-02-01', '2027-02-03', null),
];
$reply = ['status' => 'scheduled', 'scheduledStartDateTime' => $at('2026-12-21T07:00:00'),
    'scheduledEndDateTime' => $at('2027-01-19T16:00:00'), 'internalReplyMessage' => 'Private reply text'];
$fail = false;
Http::fake(function ($req) use (&$events, &$reply, &$fail) {
    if ($fail) {
        return Http::response([], 503);
    }
    if (str_contains($req->url(), '/mailboxSettings/')) {
        return Http::response($reply);
    }

    return Http::response(['value' => $events]);
});

DB::beginTransaction();
try {
    DB::table('settings')->where('key', 'outlook.pilot')->delete();
    $employee = Employee::create(['employee_id' => $id, 'source' => 'manual', 'display_name' => 'Recon Test',
        'hr_reference' => $id, 'employment_status' => 'active', 'entra_object_id' => $oid]);
    $officer = User::create(['username' => 'recon-officer', 'display_name' => 'Recon Officer', 'role' => 'officer',
        'active' => true, 'password' => null, 'employee_id' => $id]);
    $pilot = app(CalendarPilot::class);
    $pilot->configure(true, 15, 'test');
    check('sync records notices', $pilot->sync($id, true));
    $rows = DB::table('outlook_notices')->where('employee_id', $id)->get();
    check('reply and eligible all-day events only', $rows->count() === 3
        && $rows->pluck('source')->sort()->values()->all() === ['automatic_reply', 'calendar', 'calendar']);
    check('no Graph ids, reply text or mailbox stored', ! preg_match('/graph-|Private reply|'.$oid.'/', json_encode($rows)));
    check('repeat sync adds nothing', $pilot->sync($id, true) && DB::table('outlook_notices')->where('employee_id', $id)->count() === 3);

    $notices = collect(OutlookNotices::forOfficer($id, $now))->keyBy('kind');
    $replyNotice = $notices['automatic_reply'];
    $holiday = $notices['holiday'];
    $away = $notices['away'];
    $leave = app(LeaveService::class);
    check('reply dates in local time, return day excluded', $replyNotice['start'] === '2026-12-21 07:00'
        && $replyNotice['start_date'] === '2026-12-21' && $replyNotice['end_date'] === '2027-01-19');
    check('working days from the schedule and holidays', $replyNotice['working_days']
        === $leave->workingDays($employee, '2026-12-21', '2027-01-19') && $replyNotice['working_days'] > 0);
    check('no request: needs clarification', $replyNotice['status'] === 'clarify' && $holiday['status'] === 'clarify');
    check('midnight end adds no day', $holiday['end_date'] === '2026-12-23');

    $annual = LeaveType::where('code', 'annual')->first();
    $duty = LeaveType::where('kind', 'duty')->where('code', 'official_duty')->first();
    foreach ([2026, 2027] as $year) {
        \App\Models\LeaveEntitlement::create(['employee_id' => $id, 'leave_type_id' => $annual->id, 'year' => $year,
            'entitled_days' => 30, 'carried_over_days' => 0, 'adjusted_days' => 0, 'updated_by' => $officer->id]);
    }
    $before = $leave->balances([$id], 2026)[$id][$annual->id]['available'];
    // Cross-year: one request per year, both linked to the same notice.
    $december = $leave->submit($officer, $employee, $annual, '2026-12-21', '2026-12-31', null,
        fn ($r) => OutlookNotices::linkSubmitted($officer, $replyNotice['id'], $r));
    check('December request linked', $december instanceof LeaveRequest
        && DB::table('outlook_notice_links')->where('notice_id', $replyNotice['id'])->count() === 1);
    $again = $leave->submit($officer, $employee, $annual, '2026-12-21', '2026-12-23', null,
        fn ($r) => OutlookNotices::linkSubmitted($officer, $holiday['id'], $r));
    check('holiday on the same dates: no second request or reservation', is_array($again) && $again['error'] === 'LEAVE_OVERLAP'
        && LeaveRequest::where('employee_id', $id)->count() === 1
        && ! DB::table('outlook_notice_links')->where('notice_id', $holiday['id'])->exists());
    check('one reservation', $leave->balances([$id], 2026)[$id][$annual->id]['available'] === $before - $december->days);
    $notices = collect(OutlookNotices::forOfficer($id, $now))->keyBy('kind');
    check('partial coverage lists January', $notices['automatic_reply']['status'] === 'partial'
        && in_array('2027-01-04', $notices['automatic_reply']['uncovered'], true)
        && ! in_array('2026-12-28', $notices['automatic_reply']['uncovered'], true));
    check('holiday matched by dates and type', in_array($notices['holiday']['status'], ['pending_supervisor', 'pending_hr'], true));
    $january = $leave->submit($officer, $employee, $annual, '2027-01-01', '2027-01-19', null,
        fn ($r) => OutlookNotices::linkSubmitted($officer, $replyNotice['id'], $r));
    $notices = collect(OutlookNotices::forOfficer($id, $now))->keyBy('kind');
    check('two requests cover one notice', $january instanceof LeaveRequest && $notices['automatic_reply']['group'] === 'pending'
        && $notices['automatic_reply']['requests']->all() === [$december->id, $january->id]);
    check('return day not charged', $january->days === (float) $leave->workingDays($employee, '2027-01-01', '2027-01-19')
        && LeaveRequest::where('employee_id', $id)->max('end_date') < '2027-01-20');
    check('duplicate link refused', refused(409, fn () => OutlookNotices::link($officer, $replyNotice['id'], $january->id)));
    check('request outside notice cannot be linked', refused(422, fn () => OutlookNotices::link($officer, $away['id'], $january->id)));

    // Reviewer: scope, no self-service, one clarification and its resolution.
    $reviewer = new class extends User {
        protected $table = 'users';
        public array $scope = ['SIG-RECON-TEST'];
        public function may(string $module, string $action = 'read'): bool { return true; }
        public function coversEmployee(string $employeeId): bool { return in_array($employeeId, $this->scope, true); }
        public function visibleEmployeeIds(): ?array { return $this->scope; }
    };
    $reviewer->forceFill(['username' => 'recon-reviewer', 'display_name' => 'Recon Reviewer', 'role' => 'supervisor', 'active' => true, 'password' => null])->save();
    $notified = fn () => DB::table('notifications')->where('kind', 'outlook.clarification')->count();
    $sent = $notified();
    check('outside scope denied', refused(403, fn () => OutlookNotices::requestClarification($reviewer, 'OUTSIDE', $away['id'], 'Please explain')));
    $reviewer->scope = [];
    check('scope enforced for an existing officer', refused(403, fn () => OutlookNotices::requestClarification($reviewer, $id, $away['id'], 'Please explain')));
    $reviewer->scope = [$id];
    $reviewer->employee_id = $id;
    check('no clarification of own absence', refused(403, fn () => OutlookNotices::requestClarification($reviewer, $id, $away['id'], 'Please explain')));
    $reviewer->employee_id = null;
    OutlookNotices::requestClarification($reviewer, $id, $away['id'], 'Were you on duty in Auki?');
    check('one notification, without the note', $notified() === $sent + 1
        && ! DB::table('notifications')->where('kind', 'outlook.clarification')->where('body', 'like', '%Auki%')->exists());
    check('second open clarification refused', refused(409, fn () => OutlookNotices::requestClarification($reviewer, $id, $away['id'], 'Again')));
    check('cannot hide an open clarification', refused(409, fn () => OutlookNotices::dismiss($officer, $away['id'])));
    $other = User::create(['username' => 'recon-other', 'display_name' => 'Other', 'role' => 'officer', 'active' => true, 'password' => null]);
    check('another officer cannot answer', refused(403, fn () => OutlookNotices::classify($other, $away['id'], 'Not me')));
    $notices = collect(OutlookNotices::forOfficer($id, $now))->keyBy('kind');
    check('officer sees the request and note', $notices['away']['status'] === 'clarification_requested'
        && $notices['away']['clarification']['note'] === 'Were you on duty in Auki?');
    OutlookNotices::classify($officer, $away['id'], 'Working at the office, reply left on');
    $notices = collect(OutlookNotices::forOfficer($id, $now))->keyBy('kind');
    check('answer resolves the clarification', $notices['away']['status'] === 'not_leave' && ! $notices['away']['clarification']['open']
        // The reviewer's notification is sent after commit; this test rolls back, so check the record.
        && DB::table('outlook_notices')->where('id', $away['id'])->value('clarification_outcome') === 'explained'
        && DB::table('audit_events')->where('action', 'outlook.clarification_resolved')->where('object_ref', 'employee:'.$id)->exists());

    // Reports: per day status, filters, exports without notes.
    $report = function (string $date, ?string $filter, ?string $firstIn = null) use ($pilot, $reviewer, $id, $now) {
        $row = ['employee_id' => $id, 'date' => $date, 'display_name' => 'Recon Test', 'status' => 'no_record', 'flags' => [],
            'leave' => null, 'work_day' => true, 'first_in' => $firstIn];

        return OutlookNotices::attach([$row], $pilot, $reviewer, $now, $filter);
    };
    $day = $report('2026-12-22', 'pending');
    check('reply and holiday both pending on one day', count($day) === 1 && count($day[0]['reconciliation']) === 2);
    check('explained filter', count($report('2027-02-01', 'explained')) === 1 && ! $report('2027-02-01', 'unresolved'));
    check('export text has status and dates only', str_contains(OutlookNotices::text($report('2027-02-01', null)[0]), 'Officer: not leave or duty')
        && ! str_contains(OutlookNotices::text($report('2027-02-01', null)[0]), 'reply left on'));
    $record = LeaveRecord::create(['employee_id' => $id, 'start_date' => '2027-02-01', 'end_date' => '2027-02-02', 'category' => 'annual',
        'leave_type_id' => $annual->id, 'days' => 2, 'approval_reference' => 'recon-test', 'created_by' => $reviewer->id]);
    check('approved record covers the day', $report('2027-02-01', 'approved')[0]['reconciliation'][0]['status'] === 'approved_leave');
    check('clock-in during approved leave is a conflict', $report('2027-02-01', 'conflicting', '07:55')[0]['reconciliation'][0]['status'] === 'attendance_conflict');
    $record->forceFill(['category' => 'official_duty', 'leave_type_id' => $duty->id])->save();
    check('out of office accepts approved duty', $report('2027-02-01', 'approved')[0]['reconciliation'][0]['status'] === 'approved_duty');
    DB::table('leave_requests')->where('id', $december->id)->update(['leave_type_id' => $duty->id]);
    check('duty request against a holiday notice conflicts', collect($report('2026-12-22', 'conflicting')[0]['reconciliation'])
        ->firstWhere('kind', 'holiday')['status'] === 'conflict');
    DB::table('leave_requests')->where('id', $december->id)->update(['leave_type_id' => $annual->id]);
    $record->forceFill(['cancelled_at' => now(), 'cancelled_by' => $reviewer->id])->save();

    $controller = app(AttendanceController::class);
    $request = Request::create('/reports/attendance', 'GET', ['from' => '2026-12-22', 'to' => '2026-12-22', 'employee_id' => $id, 'reconciliation' => 'pending']);
    $request->setUserResolver(fn () => $reviewer);
    $daily = $controller->report($request);
    check('report filter', count($daily['days']) === 1 && count($daily['days'][0]['reconciliation']) === 2);
    ob_start();
    $controller->exportCsv($request)->sendContent();
    $csv = ob_get_clean();
    check('CSV column', str_contains($csv, 'outlook_reconciliation') && str_contains($csv, 'Pending')
        && ! preg_match('/Auki|reply left|graph-/', $csv));
    check('daily PDF', str_starts_with(SummaryPdf::daily($daily), '%PDF-'));

    // Source changes and outages.
    $fail = true;
    check('failed scan changes nothing', ! $pilot->sync($id, true)
        && DB::table('outlook_notices')->where('employee_id', $id)->whereNotNull('gone_at')->doesntExist());
    $fail = false;
    $reply['scheduledEndDateTime'] = $at('2027-01-15T16:00:00');
    check('changed reply keeps links and is flagged', $pilot->sync($id, true)
        && DB::table('outlook_notices')->where('employee_id', $id)->where('source', 'automatic_reply')->count() === 1
        && in_array('changed', collect(OutlookNotices::forOfficer($id, $now))->firstWhere('kind', 'automatic_reply')['flags'], true)
        && DB::table('outlook_notice_links')->where('notice_id', $replyNotice['id'])->count() === 2);
    $entry = collect($report('2026-12-22', 'conflicting')[0]['reconciliation'])->firstWhere('kind', 'automatic_reply');
    check('changed notice listed for review', $entry['can_acknowledge']);
    OutlookNotices::acknowledgeChange($reviewer, $id, $replyNotice['id']);
    check('change reviewed', ! collect(OutlookNotices::forOfficer($id, $now))->firstWhere('kind', 'automatic_reply')['flags']
        && refused(409, fn () => OutlookNotices::acknowledgeChange($reviewer, $id, $replyNotice['id'])));
    $events = [$event('graph-away-1', '2027-02-01', '2027-02-03', null)];
    $reply = ['status' => 'disabled'];
    check('removed notices: undecided hidden, decided flagged', $pilot->sync($id, true)
        && ! collect(OutlookNotices::forOfficer($id, $now))->firstWhere('kind', 'holiday')
        && in_array('removed', collect(OutlookNotices::forOfficer($id, $now))->firstWhere('kind', 'automatic_reply')['flags'], true));
    check('official requests unchanged by Outlook', LeaveRequest::where('employee_id', $id)->whereIn('status', LeaveRequest::PENDING)->count() === 2);
    $events[] = $event('graph-holiday-1', '2026-12-21', '2026-12-24', 'SIG Holiday');
    check('reappearing event reuses its notice', $pilot->sync($id, true)
        && DB::table('outlook_notices')->where('employee_id', $id)->where('kind', 'holiday')->whereNull('gone_at')->count() === 1
        && DB::table('outlook_notices')->where('employee_id', $id)->count() === 3);

    // Officer actions.
    OutlookNotices::dismiss($officer, $away['id']);
    check('dismiss hides only from the officer', ! collect(OutlookNotices::forOfficer($id, $now))->firstWhere('kind', 'away')
        && $report('2027-02-01', null)[0]['reconciliation']);
    check('cancelling a request reopens the days', $leave->cancel($officer, $january, null)['status'] === 'cancelled'
        && collect($report('2027-01-05', null)[0]['reconciliation'])->firstWhere('kind', 'automatic_reply')['status'] === 'clarify');

    // A whole year in one daily report (1.1.18), and the PDF size guard.
    $year = Request::create('/reports/attendance', 'GET', ['from' => '2026-01-01', 'to' => '2026-12-31', 'employee_id' => $id]);
    $year->setUserResolver(fn () => $reviewer);
    check('a whole year accepted', is_array($controller->report($year)['days']));
    $tooLong = Request::create('/reports/attendance', 'GET', ['from' => '2025-12-30', 'to' => '2026-12-31', 'employee_id' => $id]);
    $tooLong->setUserResolver(fn () => $reviewer);
    try {
        $controller->report($tooLong);
        check('367 days refused', false);
    } catch (Illuminate\Validation\ValidationException $e) {
        check('367 days refused', str_contains(json_encode($e->errors()), '366'));
    }
    check('PDF guard limit set', AttendanceController::PDF_MAX_ROWS === 3000);

    // Writer guard: an overlapping run does nothing.
    $lock = Cache::lock('outlook-writer:999999', 120);
    $lock->get();
    check('writer runs once per record', app(OutlookCalendar::class)->sync(999999) === 'locked');
    $lock->release();
    DB::table('employees')->where('employee_id', $id)->update(['entra_object_id'=>'5d0c7a51-8f3e-4c43-9a51-1f3b0c6e2a12']);
    check('replacement mailbox cannot see previous notices', ! OutlookNotices::forOfficer($id, $now));
    check('old notice cannot be answered after relinking', refused(404, fn () => OutlookNotices::ownNotice($officer, $away['id'])));
    DB::table('employees')->where('employee_id', $id)->update(['entra_object_id'=>null]);
    check('unlink hides the calendar and notices', app(CalendarPilot::class)->view($id, $now) === null
        && ! OutlookNotices::forOfficer($id, $now));
} finally {
    DB::rollBack();
    Carbon::setTestNow();
}
