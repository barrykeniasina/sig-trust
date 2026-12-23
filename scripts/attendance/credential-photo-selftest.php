<?php
// The photo on the SIG Identity card (1.1.22): which photo is used, the crop around the face,
// and the "face" claim in the credential offer. Self-test, run inside the attendance-api
// container (docker exec -i <api> php < scripts/attendance/credential-photo-selftest.php).
// Changes are rolled back; the face service and Certify are faked.

use App\Models\Employee;
use App\Models\EmployeePhoto;
use App\Services\Credentials\CredentialOfferService;
use App\Services\Credentials\CredentialPhoto;
use App\Services\Photos\PhotoStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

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

// A 600 x 800 photo, grey, with a red "face" at x 250-450, y 200-450 (photo pixels). The face
// service reports boxes on a 640 x 640 canvas with the photo scaled to fit: 800 -> 640, x 0.8.
$photoJpeg = function (): string {
    $im = imagecreatetruecolor(600, 800);
    imagefill($im, 0, 0, imagecolorallocate($im, 128, 128, 128));
    imagefilledrectangle($im, 250, 200, 450, 450, imagecolorallocate($im, 220, 20, 20));
    ob_start();
    imagejpeg($im, null, 90);

    return (string) ob_get_clean();
};
$faceMode = 'face';
$offers = [];
config(['attendance.face.url' => 'http://face.test', 'attendance.credential.certify_internal_url' => 'http://certify.test/v1/certify']);
Http::fake(function ($request) use (&$faceMode, &$offers) {
    if (str_contains($request->url(), 'face.test')) {
        return match ($faceMode) {
            'none' => Http::response(['face' => false], 422),
            'down' => Http::response('', 503),
            default => Http::response(['face' => true, 'template' => base64_encode(str_repeat("\0", 512)),
                'score' => 0.9, 'box' => [200, 160, 160, 200], 'model' => 'selftest']),
        };
    }
    $offers[] = $request->data();

    return Http::response(['credential_offer_uri' => 'openid-credential-offer://?credential_offer_uri=x']);
});

$store = app(PhotoStore::class);
$service = app(CredentialPhoto::class);
$addPhoto = function (string $id, string $source, bool $reviewed) use ($store, $photoJpeg) {
    EmployeePhoto::where('employee_id', $id)->delete();

    return EmployeePhoto::create($store->attributes($photoJpeg()) + [
        'employee_id' => $id, 'status' => 'approved', 'source' => $source, 'captured_by' => 'selftest',
        'captured_at' => now(), 'reviewed_by' => $reviewed ? 'hr' : null, 'reviewed_at' => $reviewed ? now() : null]);
};
$decode = function (?string $dataUrl) {
    if (! is_string($dataUrl) || ! str_starts_with($dataUrl, 'data:image/jpeg;base64,')) {
        return null;
    }

    return @imagecreatefromstring((string) base64_decode(substr($dataUrl, 23), true)) ?: null;
};

DB::beginTransaction();
try {
    $unit = DB::table('departments')->whereNotNull('name')->value('id');
    $employee = Employee::create(['employee_id' => 'SIG-CPH-1', 'hr_reference' => 'SIG-CPH-1', 'display_name' => 'Photo Officer',
        'source' => 'manual', 'employment_status' => 'active', 'department_id' => $unit]);

    check('no photo on record: no photo on the card', $service->for($employee) === null);

    $addPhoto('SIG-CPH-1', 'hr_capture', true);
    $face = $service->for($employee);
    $im = $decode($face);
    check('HR photo: a JPEG data URL', $im !== null, substr((string) $face, 0, 40));
    check('cropped to 240 x 320 (3:4)', $im && imagesx($im) === 240 && imagesy($im) === 320, $im ? imagesx($im).'x'.imagesy($im) : '');
    check('small enough for the credential (under 40 KB)', strlen((string) $face) < 40000, (string) strlen((string) $face));
    if ($im) {
        $rgb = imagecolorat($im, 120, 150);
        check('the face is in the middle of the crop', (($rgb >> 16) & 0xff) > 180 && (($rgb >> 8) & 0xff) < 80, dechex($rgb));
        $corner = imagecolorat($im, 3, 3);
        check('room around the face (the corner is background)', abs((($corner >> 16) & 0xff) - 128) < 30, dechex($corner));
    }

    $faceMode = 'none';
    check('no face found: no photo', $service->for($employee) === null);
    $faceMode = 'down';
    check('face service down: no photo', $service->for($employee) === null);
    $faceMode = 'face';

    $addPhoto('SIG-CPH-1', 'self_service', false);
    check('own photo not yet confirmed by HR: no photo', $service->for($employee) === null);
    EmployeePhoto::where('employee_id', 'SIG-CPH-1')->update(['reviewed_by' => 'hr', 'reviewed_at' => now()]);
    check('own photo confirmed by HR: used', $service->for($employee) !== null);

    // The credential offer carries the photo as "face", next to the usual claims.
    app(CredentialOfferService::class)->create($employee->fresh());
    $claims = end($offers)['claims'] ?? [];
    check('offer has the face claim', isset($claims['face']) && str_starts_with($claims['face'], 'data:image/jpeg;base64,'), json_encode(array_keys($claims)));
    check('offer keeps the usual claims', ($claims['employee_id'] ?? null) === 'SIG-CPH-1' && ($claims['full_name'] ?? null) === 'Photo Officer');
    EmployeePhoto::where('employee_id', 'SIG-CPH-1')->delete();
    app(CredentialOfferService::class)->create($employee->fresh());
    $claims = end($offers)['claims'] ?? [];
    check('no photo: offer without a face claim', ! array_key_exists('face', $claims) && ($claims['employee_id'] ?? null) === 'SIG-CPH-1', json_encode(array_keys($claims)));
    check('kiosks cannot ask for the photo', ! array_key_exists('face', App\Services\Settings\KioskShareFields::AVAILABLE));
} finally {
    DB::rollBack();
}
echo $failures ? "$failures FAILED\n" : "All credential photo checks passed\n";
exit($failures ? 1 : 0);
