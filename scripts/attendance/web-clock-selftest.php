<?php
// Web clock-in and clock-out with photos (1.1.25, docs/web-clock-and-location.md, phase A):
// the face match, the head-turn prompt, on site / remote / unknown network, Card reviews, the
// day flags, the reminder to clock out and clearing photos after 90 days. Self-test, run inside
// the attendance-api container (docker exec -i <api> php < scripts/attendance/web-clock-selftest.php).
// The clock and the face service are faked; database changes are rolled back.

use App\Http\Controllers\Api\WebClockController;
use App\Models\AttendanceEvent;
use App\Models\CardClockIn;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeePhoto;
use App\Models\Shift;
use App\Models\Site;
use App\Models\User;
use App\Services\Attendance\DailySummaryService;
use App\Services\Attendance\WebClock;
use App\Services\Photos\PhotoStore;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config(['attendance.web_clock.enabled' => true, 'attendance.web_clock.onsite_networks' => ['10.20.0.0/16', '2001:db8:20::/48'],
    'attendance.web_clock.remote_networks' => ['10.99.0.0/16'], 'attendance.web_clock.site_id' => null,
    'attendance.web_clock.prompt' => true, 'attendance.web_clock.photo_days' => 90,
    'attendance.web_clock.reminder_minutes' => 15, 'attendance.mail.driver' => 'off', 'attendance.face.url' => 'http://face.test']);

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL')." $name".($ok || $detail === '' ? '' : " ($detail)")."\n";
    $failures += $ok ? 0 : 1;
}

/** Calls a controller action as $user from $ip; returns [status, body]. */
function call(User $user, string $ip, string $action, array $input = []): array
{
    $request = Request::create('/x', $action === 'state' ? 'GET' : 'POST', $input, [], [], ['REMOTE_ADDR' => $ip]);
    app()->instance('request', $request); // first: binding the request resets its user resolver
    $request->setUserResolver(fn () => $user);
    try {
        $response = app(WebClockController::class)->$action($request);
    } catch (Illuminate\Validation\ValidationException $e) {
        return [422, ['errors' => $e->errors()]];
    }
    if ($response instanceof Symfony\Component\HttpFoundation\Response) {
        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
    }

    return [200, $response];
}

// Photos are told apart by colour; the fake face service answers for each colour.
$jpeg = function (array $rgb): string {
    $im = imagecreatetruecolor(480, 480);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb));
    ob_start();
    imagejpeg($im, null, 90);

    return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
};
$FRONT = [220, 30, 30];    // the officer facing the camera
$LEFT = [30, 200, 30];     // the officer, head turned to their left
$RIGHT = [30, 30, 220];    // the officer, head turned to their right
$OTHER = [230, 220, 30];   // someone else facing the camera
$BLANK = [255, 255, 255];  // no face
$vector = function (int $axis): string {
    $v = array_fill(0, 128, 0.0);
    $v[$axis] = 1.0;

    return base64_encode(pack('g*', ...$v));
};
$me = $vector(0);
$someoneElse = $vector(1);
$faceMode = 'up';
Http::fake(function ($request) use (&$faceMode, $me, $someoneElse) {
    if ($faceMode === 'down') {
        return Http::response('', 503);
    }
    $im = imagecreatefromstring($request->body());
    $c = imagecolorat($im, 240, 240);
    [$r, $g, $b] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
    // Landmarks: right eye, left eye, nose tip (eyes 100 apart, so the nose offset is the yaw x 100).
    $face = fn (string $t, float $nose) => Http::response(['face' => true, 'template' => $t, 'score' => 0.9, 'box' => [180, 180, 160, 200],
        'landmarks' => [[200, 250], [300, 250], [$nose, 300], [215, 340], [285, 340]], 'model' => 'selftest']);

    return match (true) {
        $r > 200 && $g > 200 && $b > 200 => Http::response(['face' => false, 'model' => 'selftest']),
        $r > 200 && $g > 200 => $face($someoneElse, 250),
        $r > 200 => $face($me, 250),
        $g > 150 => $face($me, 290),  // +0.4: turned to the person's left
        default => $face($me, 210),   // -0.4: turned to the person's right
    };
});

$tz = config('attendance.timezone');
$at = fn (string $time) => Carbon::parse("2026-12-16 $time", $tz); // a Wednesday
$office = '10.20.5.7';
$vpn = '10.99.1.4';
$other = '172.20.1.1';

DB::beginTransaction();
try {
    DB::table('public_holidays')->whereDate('holiday_date', '2026-12-16')->delete();
    $shift = Shift::create(['name' => 'Web clock test', 'start_local' => '08:00:00', 'end_local' => '16:30:00', 'grace_minutes' => 10,
        'break_minutes' => 0, 'work_days' => '1,2,3,4,5,6,7', 'is_default' => false, 'active' => true, 'auto_clock_out' => false]);
    $unit = Department::create(['name' => 'Web clock unit', 'kind' => 'ministry', 'active' => true, 'shift_id' => $shift->id]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    $site = Site::where('active', true)->orderBy('id')->first() ?? Site::create(['name' => 'Web clock site', 'time_zone' => $tz, 'active' => true]);
    $person = fn (string $id) => Employee::create(['employee_id' => $id, 'hr_reference' => $id, 'display_name' => "Officer $id",
        'department_id' => $unit->id, 'employment_status' => 'active', 'source' => 'manual', 'email' => strtolower($id).'@test.invalid']);
    $account = fn (string $username, ?string $employeeId) => User::create(['username' => $username, 'display_name' => $username,
        'role' => 'officer', 'employee_id' => $employeeId, 'active' => true, 'password' => null]);
    $store = app(PhotoStore::class);
    $hrPhoto = function (string $id, bool $confirmed = true) use ($store, $jpeg, $FRONT, $me) {
        $photo = EmployeePhoto::create($store->attributes($store->normalise($jpeg($FRONT))) + ['employee_id' => $id, 'status' => 'approved',
            'source' => $confirmed ? 'hr_capture' : 'self_service', 'captured_by' => 'selftest', 'captured_at' => now(),
            'reviewed_by' => $confirmed ? 'hr' : null, 'reviewed_at' => $confirmed ? now() : null]);
        $photo->forceFill(['face_template' => PhotoStore::encrypt(base64_decode($me)), 'face_model' => 'selftest'])->saveQuietly();
    };
    // A clock-in: [status, body, the review row]. $turn: 'asked', 'other' (the wrong side) or a colour.
    $clock = function (User $user, string $ip, string $type, array $front, string|array|null $turn = 'asked') use ($jpeg, $LEFT, $RIGHT) {
        [, $s] = call($user, $ip, 'state');
        $prompt = $s['prompt'];
        $side = $turn === 'asked' ? $prompt['direction'] : ($turn === 'other' ? ($prompt['direction'] === 'left' ? 'right' : 'left') : null);
        $turnPhoto = $side ? $jpeg($side === 'left' ? $LEFT : $RIGHT) : (is_array($turn) ? $jpeg($turn) : null);
        [$status, $body] = call($user, $ip, 'store', ['type' => $type, 'photo' => $jpeg($front), 'turn_photo' => $turnPhoto,
            'prompt_id' => $prompt['id'] ?? null]);
        $row = isset($body['id']) ? CardClockIn::where('event_id', $body['id'])->first() : null;

        return [$status, $body, $row];
    };

    $person('SIG-WEB-01');
    $hrPhoto('SIG-WEB-01');
    $one = $account('web-one', 'SIG-WEB-01');

    // Head-turn arithmetic.
    check('yaw: facing the camera is 0, turned left is positive', WebClock::yaw([[200, 250], [300, 250], [250, 300]]) === 0.0
        && WebClock::yaw([[200, 250], [300, 250], [290, 300]]) > 0.3 && WebClock::yaw([[200, 250], [300, 250], [210, 300]]) < -0.3);
    check('yaw: no landmarks, no answer', WebClock::yaw(null) === null && WebClock::yaw([[1, 1], [1.5, 1], [1, 1]]) === null);

    Carbon::setTestNow($at('07:50'));
    config(['attendance.web_clock.enabled' => false]);
    [, $s] = call($one, $office, 'state');
    [$status, $body] = call($one, $office, 'store', ['type' => 'IN', 'photo' => $jpeg($FRONT)]);
    check('off: not allowed, nothing recorded', ! $s['enabled'] && $status === 403 && $body['error'] === 'WEB_CLOCK_OFF');
    config(['attendance.web_clock.enabled' => true]);

    [, $s] = call($one, $office, 'state');
    check('office: on site, allowed, a left or right prompt, a photo on record', $s['allowed'] && $s['network'] === 'onsite'
        && in_array($s['prompt']['direction'] ?? null, ['left', 'right'], true) && $s['has_reference_photo'] && $s['next'] === 'IN', json_encode($s));
    check('networks: VPN is remote, another address unknown, IPv6 office on site',
        WebClock::networkType($vpn) === 'remote' && WebClock::networkType($other) === 'unknown' && WebClock::networkType('2001:db8:20:1::5') === 'onsite');
    [$status] = call($one, $office, 'store', ['type' => 'LUNCH', 'photo' => $jpeg($FRONT)]);
    check('only IN or OUT', $status === 422);
    [$status] = call($one, $office, 'store', ['type' => 'IN']);
    check('a photo is required', $status === 422);
    [$status, $body] = call($one, $office, 'store', ['type' => 'IN', 'photo' => $jpeg($FRONT), 'turn_photo' => $jpeg($LEFT), 'prompt_id' => 'notarealpromptid0000']);
    check('an unknown prompt is refused (try again)', $status === 409 && $body['error'] === 'PROMPT_EXPIRED' && isset($body['prompt']['id']), "$status ".json_encode($body));

    [$status, $body, $row] = $clock($one, $office, 'IN', $FRONT);
    $event = AttendanceEvent::find($body['id'] ?? 0);
    check('clock in: recorded now, source web, on site', $status === 201 && $body['time'] === '07:50' && $event?->source === 'web'
        && $event->event_type === 'IN' && (int) $event->site_id === $site->id && str_contains((string) $event->note, 'on site'), "$status ".json_encode($body));
    check('clear match and head turn seen: no review', $row?->channel === 'web' && $row->face_result === 'match' && $row->prompt_result === 'passed'
        && $row->review === 'none' && $row->network_type === 'onsite' && $row->terminal_id === null && $body['review'] === 'none', json_encode($row?->toArray()));
    check('both photos kept, encrypted', $row && str_starts_with((string) $row->getRawOriginal('photo'), 'p1:')
        && str_starts_with((string) $row->getRawOriginal('turn_photo'), 'p1:'));
    check('audited, with the network type but not the address', ($a = DB::table('audit_events')->where('action', 'event.web_clock')->latest('id')->first())
        && str_contains((string) $a->metadata, 'onsite') && ! str_contains((string) $a->metadata, $office));
    Carbon::setTestNow($at('07:51'));
    [$status, $body] = $clock($one, $office, 'IN', $FRONT);
    check('pressed again within a minute: the same clock-in, no second row', $status === 200 && $body['duplicate'] === true
        && AttendanceEvent::where('employee_id', 'SIG-WEB-01')->count() === 1 && CardClockIn::where('employee_id', 'SIG-WEB-01')->count() === 1);

    $row = collect(app(DailySummaryService::class)->summarise(['SIG-WEB-01'], $at('00:00'), $at('00:00')))->first();
    check('day: counts like the kiosk, "clocked on the web", not manual, no photo check', $row['first_in'] === '07:50'
        && in_array('web_clock', $row['flags'], true) && ! in_array('manual_or_corrected', $row['flags'], true)
        && ! in_array('photo_check', $row['flags'], true), json_encode($row['flags']));

    // Doubtful clock-ins: they count, and go to Card reviews.
    $person('SIG-WEB-02');
    $hrPhoto('SIG-WEB-02');
    $two = $account('web-two', 'SIG-WEB-02');
    Carbon::setTestNow($at('08:00'));
    [$status, $body, $row] = $clock($two, $office, 'IN', $OTHER);
    check('someone else\'s face: recorded, needs review', $status === 201 && $row?->face_result === 'no_match' && $row->review === 'needs_review'
        && $body['review'] === 'needs_review', json_encode($row?->toArray()));
    $day = collect(app(DailySummaryService::class)->summarise(['SIG-WEB-02'], $at('00:00'), $at('00:00')))->first();
    check('day: photo check pending', in_array('photo_check', $day['flags'], true), json_encode($day['flags']));
    Carbon::setTestNow($at('12:00'));
    [, , $row] = $clock($two, $office, 'OUT', $FRONT, 'other');
    check('head turned to the wrong side: needs review', $row?->face_result === 'match' && $row->prompt_result === 'failed' && $row->review === 'needs_review');
    Carbon::setTestNow($at('13:00'));
    [, , $row] = $clock($two, $office, 'IN', $FRONT, $FRONT);
    check('head not turned: needs review', $row?->prompt_result === 'failed' && $row->review === 'needs_review');
    Carbon::setTestNow($at('14:00'));
    [, , $row] = $clock($two, $office, 'OUT', $FRONT, $BLANK);
    check('no face in the turned photo: needs review', $row?->prompt_result === 'no_face' && $row->review === 'needs_review');
    Carbon::setTestNow($at('15:00'));
    [, , $row] = $clock($two, $office, 'IN', $BLANK);
    check('no face at all: needs review', $row?->face_result === 'no_face' && $row->review === 'needs_review');
    Carbon::setTestNow($at('16:00'));
    $faceMode = 'down';
    [$status, , $row] = $clock($two, $office, 'OUT', $FRONT);
    check('face service down: still recorded, a person checks it', $status === 201 && $row?->face_result === 'not_checked' && $row->review === 'needs_review');
    $faceMode = 'up';

    // Remote and unknown networks: allowed, marked.
    $person('SIG-WEB-03');
    $hrPhoto('SIG-WEB-03');
    $three = $account('web-three', 'SIG-WEB-03');
    Carbon::setTestNow($at('08:05'));
    [$status, , $row] = $clock($three, $vpn, 'IN', $FRONT);
    check('over the VPN: allowed, recorded as remote', $status === 201 && $row?->network_type === 'remote' && $row->review === 'none'
        && str_contains((string) AttendanceEvent::find($row->event_id)?->note, 'remote'));
    Carbon::setTestNow($at('16:35'));
    [, , $row] = $clock($three, $other, 'OUT', $FRONT);
    check('another network: allowed in phase A, recorded as unknown', $row?->network_type === 'unknown');
    $day = collect(app(DailySummaryService::class)->summarise(['SIG-WEB-03'], $at('00:00'), $at('00:00')))->first();
    check('day: "Remote" and "network not known" shown, not an exception', in_array('web_remote', $day['flags'], true)
        && in_array('web_network_unknown', $day['flags'], true) && $day['status'] === 'recorded', $day['status'].' '.json_encode($day['flags']));

    // No HR-confirmed photo: every web clock-in is checked by a person.
    $person('SIG-WEB-04');
    $four = $account('web-four', 'SIG-WEB-04');
    Carbon::setTestNow($at('08:10'));
    [, $s] = call($four, $office, 'state');
    [, , $row] = $clock($four, $office, 'IN', $FRONT);
    check('no photo on record: told, recorded, needs review', ! $s['has_reference_photo'] && $row?->face_result === 'not_checked'
        && $row->review === 'needs_review');
    $person('SIG-WEB-05');
    $hrPhoto('SIG-WEB-05', false);
    $five = $account('web-five', 'SIG-WEB-05');
    [, , $row] = $clock($five, $office, 'IN', $FRONT);
    check('own photo not yet confirmed by HR: needs review even when it matches', $row?->face_result === 'match' && $row->review === 'needs_review');

    // Without the prompt (turned off): one photo.
    config(['attendance.web_clock.prompt' => false]);
    $person('SIG-WEB-06');
    $hrPhoto('SIG-WEB-06');
    $six = $account('web-six', 'SIG-WEB-06');
    [, $s] = call($six, $office, 'state');
    [$status, $body] = call($six, $office, 'store', ['type' => 'IN', 'photo' => $jpeg($FRONT)]);
    $row = CardClockIn::where('event_id', $body['id'] ?? 0)->first();
    check('prompt off: no prompt, one photo, a match counts without review', $s['prompt'] === null && $status === 201
        && $row?->prompt === null && $row->turn_photo === null && $row->review === 'none', "$status ".json_encode($body));
    config(['attendance.web_clock.prompt' => true]);

    // Card reviews shows web clock-ins with both photos.
    $hr = User::where('username', 'admin')->firstOrFail();
    $request = Request::create('/x', 'GET', ['status' => 'needs_review']);
    app()->instance('request', $request);
    $request->setUserResolver(fn () => $hr);
    $list = collect(app(App\Http\Controllers\Api\CardReviewController::class)->index($request)['clock_ins'])->where('employee_id', 'SIG-WEB-02');
    $web = $list->first();
    check('Card reviews: web clock-ins listed with channel, network, prompt and the turned photo', $list->count() === 6
        && $web['channel'] === 'web' && $web['terminal'] === 'Web clock-in' && $web['network_type'] === 'onsite'
        && $list->contains(fn ($c) => $c['prompt_result'] === 'failed' && $c['has_turn_photo']), json_encode($web));
    $id = $list->firstWhere('prompt_result', 'failed')['id'];
    $photo = app(App\Http\Controllers\Api\CardReviewController::class)->turnPhoto($request, $id);
    check('Card reviews: the turned photo is served', $photo->getStatusCode() === 200 && $photo->headers->get('Content-Type') === 'image/jpeg');

    // Reminder to clock out (from the draft): from 15 minutes before the end (16:15), once.
    $reminders = fn () => DB::table('notifications')->where('kind', 'clock_out_reminder')->where('user_id', $one->id);
    $run = function (string $time) use ($at) {
        Carbon::setTestNow($at($time));
        Artisan::call('attendance:clockout-reminders');

        return trim(Artisan::output());
    };
    $out = $run('16:00');
    check('reminder: not yet at 16:00', $reminders()->count() === 0, $out);
    $out = $run('16:16');
    $n = $reminders()->first();
    check('reminder: at 16:16, once, with the end time and My attendance', $reminders()->count() === 1 && str_contains((string) $n->body, '16:30')
        && str_contains((string) $n->body, 'My attendance') && $n->link === '/me', $out);
    $run('16:21');
    check('reminder: not again', $reminders()->count() === 1);

    // Photos are cleared after 90 days, unless the clock-in still waits for review.
    $kept = CardClockIn::where('employee_id', 'SIG-WEB-01')->first();
    Carbon::setTestNow($at('08:00')->addDays(91));
    Artisan::call('attendance:web-clock-photos');
    $kept->refresh();
    $waiting = CardClockIn::where('employee_id', 'SIG-WEB-02')->where('review', 'needs_review')->first();
    check('after 90 days: photos cleared, the result stays', $kept->getRawOriginal('photo') === null && $kept->getRawOriginal('turn_photo') === null
        && $kept->photo_deleted_at !== null && $kept->face_result === 'match');
    check('after 90 days: a clock-in still under review keeps its photos', $waiting->getRawOriginal('photo') !== null && $waiting->photo_deleted_at === null);
    check('kiosk photos are not touched', ! CardClockIn::where('channel', 'kiosk')->whereNotNull('photo_deleted_at')->exists());

    // Who may not clock in.
    Carbon::setTestNow($at('09:00'));
    Employee::whereKey('SIG-WEB-01')->update(['status_hold' => 'disabled']);
    [, $s] = call($one, $office, 'state');
    check('disabled staff record: not allowed, no prompt', $s['reason'] === 'EMPLOYEE_DISABLED' && $s['prompt'] === null);
    [, $s] = call($account('web-none', null), $office, 'state');
    check('account without a staff record: not allowed', $s['reason'] === 'NO_EMPLOYEE_RECORD');
} catch (Throwable $e) {
    check('no error', false, $e->getMessage().' at '.basename($e->getFile()).':'.$e->getLine());
} finally {
    Carbon::setTestNow();
    DB::rollBack();
}

echo $failures === 0 ? "All web clock checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
