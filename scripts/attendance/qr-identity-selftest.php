<?php
// Clock in with QR (1.1.19): the officer's own photo and QR card, HR confirmation, and the
// kiosk review rule. Self-test, run inside the attendance-api container
// (docker exec -i <api> php < scripts/attendance/qr-identity-selftest.php). Changes are rolled back.

use App\Http\Controllers\Api\CardReviewController;
use App\Http\Controllers\Api\MyIdentityController;
use App\Http\Controllers\Api\PeopleController;
use App\Http\Controllers\Api\PhotoController;
use App\Models\CardClockIn;
use App\Models\Employee;
use App\Models\EmployeeCard;
use App\Models\EmployeePhoto;
use App\Models\Terminal;
use App\Models\User;
use App\Services\Attendance\CardClockInService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL')." $name".($ok || $detail === '' ? '' : " ($detail)")."\n";
    $failures += $ok ? 0 : 1;
}

// A fake face service: every face gives the same template (so it matches), or none at all.
$faceMode = 'face';
$template = base64_encode(pack('g*', ...array_fill(0, 128, 0.088)));
config(['attendance.face.url' => 'http://face.test']);
Http::fake(function () use (&$faceMode, $template) {
    return match ($faceMode) {
        'none' => Http::response(['face' => false], 422),
        'down' => Http::response('', 503),
        default => Http::response(['face' => true, 'template' => $template, 'model' => 'selftest']),
    };
});

$jpeg = function (): string {
    $im = imagecreatetruecolor(320, 320);
    imagefill($im, 0, 0, imagecolorallocate($im, random_int(0, 255), 120, 90));
    ob_start();
    imagejpeg($im);
    imagedestroy($im);

    return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
};
$result = fn ($r) => is_array($r) ? [200, $r] : [$r->getStatusCode(), json_decode((string) $r->getContent(), true)];

DB::beginTransaction();
try {
    $unit = DB::table('departments')->value('id');
    foreach (['SIG-QRT-1' => 'Quinn Officer', 'SIG-QRT-2' => 'Rita Confirmed'] as $id => $name) {
        Employee::create(['employee_id' => $id, 'hr_reference' => $id, 'display_name' => $name, 'source' => 'manual',
            'employment_status' => 'active', 'department_id' => $unit]);
    }
    // Signed in as the officer (the account is not saved: only the link to the record changes).
    $officer = User::query()->first()->replicate();
    $officer->username = 'qr.selftest';
    $officer->employee_id = 'SIG-QRT-1';
    $hr = User::all()->first(fn ($u) => $u->scope() === 'all' && $u->may('people', 'update'));
    $as = function (User $u, array $body = [], string $method = 'POST') {
        $request = Request::create('/x', $method, $body);
        $request->setUserResolver(fn () => $u);

        return $request;
    };
    $me = app(MyIdentityController::class);

    // Nothing yet.
    [, $state] = $result($me->show($as($officer, [], 'GET')));
    check('no photo, no card', $state['photo']['state'] === 'none' && $state['card'] === null, json_encode($state));
    [$code, $body] = $result($me->storeCard($as($officer)));
    check('no QR without a photo', $code === 409 && $body['error'] === 'PHOTO_REQUIRED', "$code ".json_encode($body));

    // A photo without a face is refused and nothing is kept.
    $faceMode = 'none';
    [$code, $body] = $result($me->storePhoto($as($officer, ['photo' => $jpeg()])));
    check('a photo with no face is refused', $code === 422 && $body['error'] === 'NO_FACE_FOUND' && ! EmployeePhoto::where('employee_id', 'SIG-QRT-1')->exists(), "$code");

    // The officer's own photo: used at once, not confirmed.
    $faceMode = 'face';
    [$code, $body] = $result($me->storePhoto($as($officer, ['photo' => $jpeg()])));
    $photo = EmployeePhoto::where('employee_id', 'SIG-QRT-1')->where('status', 'approved')->first();
    check('own photo saved', $code === 201 && $body['status'] === 'self', "$code ".json_encode($body));
    check('own photo: self_service, approved, not reviewed, with a face template',
        $photo && $photo->source === 'self_service' && $photo->reviewed_at === null && $photo->face_model === 'selftest' && $photo->face_template !== null);
    [, $state] = $result($me->show($as($officer, [], 'GET')));
    check('state: taken by the officer', $state['photo']['state'] === 'self' && $state['photo']['face'] === 'found', json_encode($state['photo']));
    check('own photo can be viewed', $me->photo($as($officer, [], 'GET'))->getStatusCode() === 200);

    // Cannot change it afterwards.
    [$code, $body] = $result($me->storePhoto($as($officer, ['photo' => $jpeg()])));
    check('a second photo is refused', $code === 409 && $body['error'] === 'PHOTO_ON_RECORD', "$code");
    check('still one photo', EmployeePhoto::where('employee_id', 'SIG-QRT-1')->count() === 1);

    // Someone HR already photographed cannot add one.
    EmployeePhoto::create(app(App\Services\Photos\PhotoStore::class)->attributes(app(App\Services\Photos\PhotoStore::class)->normalise($jpeg())) + [
        'employee_id' => 'SIG-QRT-2', 'status' => 'approved', 'source' => 'hr_capture', 'captured_by' => 'hr', 'captured_at' => now(),
        'reviewed_by' => 'hr', 'reviewed_at' => now()]);
    $rita = (clone $officer);
    $rita->employee_id = 'SIG-QRT-2';
    [$code, $body] = $result($me->storePhoto($as($rita, ['photo' => $jpeg()])));
    check('HR photo on record: officer cannot replace it', $code === 409 && $body['error'] === 'PHOTO_ON_RECORD', "$code");
    [, $state] = $result($me->show($as($rita, [], 'GET')));
    check('state: confirmed by HR', $state['photo']['state'] === 'confirmed', json_encode($state['photo']));

    // A pending registration photo is replaced by the officer's own one.
    EmployeePhoto::where('employee_id', 'SIG-QRT-1')->update(['status' => 'replaced', 'image' => null]);
    EmployeePhoto::create(app(App\Services\Photos\PhotoStore::class)->attributes(app(App\Services\Photos\PhotoStore::class)->normalise($jpeg())) + [
        'employee_id' => 'SIG-QRT-1', 'status' => 'pending', 'source' => 'self_registration', 'captured_by' => 'reg', 'captured_at' => now()]);
    [, $state] = $result($me->show($as($officer, [], 'GET')));
    check('state: waiting registration photo', $state['photo']['state'] === 'pending');
    $faceMode = 'down';
    [$code, $body] = $result($me->storePhoto($as($officer, ['photo' => $jpeg()])));
    check('face service down: photo kept, check later', $code === 201 && $body['face'] === 'unavailable', "$code ".json_encode($body));
    check('the registration photo was replaced', ! EmployeePhoto::where('employee_id', 'SIG-QRT-1')->where('status', 'pending')->exists()
        && EmployeePhoto::where('employee_id', 'SIG-QRT-1')->where('status', 'approved')->where('source', 'self_service')->whereNull('face_model')->exists());
    $faceMode = 'face';
    app(App\Services\Faces\FaceService::class)->refresh(EmployeePhoto::where('employee_id', 'SIG-QRT-1')->where('status', 'approved')->first());

    // QR card.
    [$code, $card] = $result($me->storeCard($as($officer)));
    check('QR created', $code === 201 && str_contains($card['token'] ?? '', '.') && $card['employee_id'] === 'SIG-QRT-1', "$code ".json_encode($card));
    [$code, $body] = $result($me->storeCard($as($officer)));
    check('only one QR: a second is refused', $code === 409 && $body['error'] === 'CARD_EXISTS', "$code");
    check('one active card', EmployeeCard::where('employee_id', 'SIG-QRT-1')->where('status', 'active')->count() === 1);
    [$code, $shown] = $result($me->card($as($officer, [], 'GET')));
    check('Show my QR gives the same code', $code === 200 && $shown['token'] === $card['token']);
    check('shown and created are in the audit log', DB::table('audit_events')->where('action', 'card.shown_own')->exists()
        && DB::table('audit_events')->where('action', 'card.self_issued')->exists() && DB::table('audit_events')->where('action', 'photo.self_captured')->exists());
    [$code] = $result($me->card($as($rita, [], 'GET')));
    check('no card: 404', $code === 404);
    // An inactive record cannot create a card.
    Employee::whereKey('SIG-QRT-2')->update(['employment_status' => 'inactive']);
    [$code, $body] = $result($me->storeCard($as($rita)));
    check('inactive record: no QR', $code === 409 && $body['error'] === 'EMPLOYEE_INACTIVE', "$code");
    Employee::whereKey('SIG-QRT-2')->update(['employment_status' => 'active']);

    // People page shows the photo as taken by the officer.
    $people = collect(app(PeopleController::class)->employees($as($hr, [], 'GET'))['employees'] ?? [])->keyBy('employee_id');
    check('People: taken by officer', ($people['SIG-QRT-1']['photo']['self_provided'] ?? null) === true
        && ($people['SIG-QRT-2']['photo']['self_provided'] ?? null) === false, json_encode($people['SIG-QRT-1']['photo'] ?? null));

    // Kiosk: a matching face still goes to review while the photo is unconfirmed.
    $site = DB::table('sites')->value('id');
    $terminalId = (string) Str::uuid();
    DB::table('terminals')->insert(['id' => $terminalId, 'site_id' => $site, 'name' => 'QR self-test kiosk', 'token_hash' => hash('sha256', $terminalId),
        'status' => 'active', 'created_at' => now()->format('Y-m-d H:i:s.v')]);
    $terminal = Terminal::find($terminalId);
    $kiosk = app(CardClockInService::class);
    $clock = fn (string $action, string $at) => $kiosk->record($terminal, ['id' => (string) Str::uuid(), 'token' => $card['token'], 'action' => $action,
        'occurred_at' => $at, 'photo' => $jpeg(), 'face_result' => 'match', 'face_score' => 0.9, 'offline' => false], 0);
    $first = $clock('IN', now()->addMinute()->toIso8601ZuluString());
    $row = CardClockIn::find($first['id']);
    check('kiosk: face matched', $row?->server_face_result === 'match', (string) $row?->server_face_result);
    check('kiosk: unconfirmed own photo -> needs review', $row?->outcome === 'recorded' && $row?->review === 'needs_review', json_encode($first));
    $list = collect(app(CardReviewController::class)->index($as($hr, [], 'GET'))['clock_ins'])->firstWhere('employee_id', 'SIG-QRT-1');
    check('review list says the photo is the officer\'s own', ($list['reference_self_provided'] ?? null) === true, json_encode($list));

    // HR confirms with the officer in front of them.
    $decide = fn (User $u, string $id, string $d) => $result(app(PhotoController::class)->decide($as($u, ['decision' => $d]), $id));
    [$code, $body] = $decide($hr, 'SIG-QRT-1', 'approve');
    $photo = EmployeePhoto::where('employee_id', 'SIG-QRT-1')->where('status', 'approved')->first();
    check('HR confirms the own photo', $code === 200 && $body['status'] === 'approved' && $photo->reviewed_at !== null && $photo->source === 'self_service', "$code ".json_encode($body));
    check('the same photo, nothing replaced', EmployeePhoto::where('employee_id', 'SIG-QRT-1')->where('status', 'approved')->count() === 1);
    [, $state] = $result($me->show($as($officer, [], 'GET')));
    check('state now: confirmed', $state['photo']['state'] === 'confirmed');
    $second = $clock('OUT', now()->addMinutes(20)->toIso8601ZuluString());
    check('kiosk after HR confirms: no review', CardClockIn::find($second['id'])?->review === 'none', json_encode($second));
    [$code] = $decide($hr, 'SIG-QRT-1', 'approve');
    check('nothing left to confirm: 404', $code === 404);

    // HR can reject an own photo: it is removed and the officer may take a new one.
    $hrOwn = (clone $hr);
    EmployeePhoto::where('employee_id', 'SIG-QRT-1')->update(['reviewed_at' => null, 'reviewed_by' => null]);
    $hrOwn->employee_id = 'SIG-QRT-1';
    [$code, $body] = $decide($hrOwn, 'SIG-QRT-1', 'approve');
    check('HR cannot confirm their own photo', $code === 403 && $body['error'] === 'OWN_PHOTO_NOT_ALLOWED', "$code");
    [$code, $body] = $decide($hr, 'SIG-QRT-1', 'reject');
    check('HR rejects the own photo', $code === 200 && $body['status'] === 'rejected' && ! EmployeePhoto::where('employee_id', 'SIG-QRT-1')->where('status', 'approved')->exists(), "$code");
    [$code] = $result($me->storePhoto($as($officer, ['photo' => $jpeg()])));
    check('after a rejection the officer can take a new one', $code === 201, "$code");

    // Routes: officers reach these with self-service only.
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'me/identity'));
    check('five /me/identity routes', $routes->count() === 5, (string) $routes->count());
    check('behind self-service permission', $routes->every(fn ($r) => collect($r->gatherMiddleware())->contains(fn ($m) => str_starts_with($m, 'perm:self_service'))),
        json_encode($routes->map(fn ($r) => $r->gatherMiddleware())->values()));
} finally {
    DB::rollBack();
}
echo $failures ? "$failures FAILED\n" : "All QR identity checks passed\n";
exit($failures ? 1 : 0);
