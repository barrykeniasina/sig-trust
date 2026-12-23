<?php
// "Get SIG Identity" (1.1.23): the public wallet-app API, the APK download (X-Accel-Redirect to
// the gateway) and the admin setting. Self-test, run inside the attendance-api container
// (docker exec -i <api> php < scripts/attendance/wallet-download-selftest.php).
// Changes are rolled back; the APK is a temporary file.

use App\Services\Wallet\WalletDownload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$get = function (string $path) use ($http) {
    $request = Request::create('/attendance/api/v1/'.$path, 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.'.random_int(2, 250), 'HTTP_ACCEPT' => 'application/json']);

    return $http->handle($request);
};

$dir = sys_get_temp_dir().'/wallet-selftest-'.bin2hex(random_bytes(4));
mkdir($dir);
config(['attendance.wallet.dir' => $dir]);
$wallet = app(WalletDownload::class);
$sha = hash('sha256', 'apk');

DB::beginTransaction();
try {
    DB::table('settings')->where('key', WalletDownload::KEY)->delete();
    check('the download is on by default', $wallet->enabled());

    check('no APK: none described', $wallet->apk() === null);
    $r = $get('wallet-app');
    $body = json_decode($r->getContent(), true);
    check('no APK: the page API answers without sign-in', $r->getStatusCode() === 200 && $body['enabled'] === true && $body['available'] === false, $r->getContent());
    check('no APK: no download', $get('wallet-app/SIG-Identity.apk')->getStatusCode() === 404);

    file_put_contents("$dir/SIG-Identity.apk", 'apk');
    file_put_contents("$dir/wallet.json", '{"version": "bad version!", "sha256": "'.$sha.'"}');
    check('an unreadable description is not offered', $wallet->apk() === null);

    file_put_contents("$dir/wallet.json", json_encode(['version' => '0.22.1-sig.6', 'size' => 1, 'sha256' => strtoupper($sha), 'date' => '2026-12-23']));
    $apk = $wallet->apk();
    check('the APK is described from wallet.json and the file', $apk === ['version' => '0.22.1-sig.6', 'size' => 3, 'sha256' => $sha, 'date' => '2026-12-23'], json_encode($apk));

    $body = json_decode($get('wallet-app')->getContent(), true);
    check('the page API offers the download', $body['available'] === true && $body['download_url'] === '/attendance/api/v1/wallet-app/SIG-Identity.apk', json_encode($body));
    $r = $get('wallet-app/SIG-Identity.apk');
    check('the download goes to the gateway', $r->getStatusCode() === 200 && $r->headers->get('X-Accel-Redirect') === '/_sig-wallet/SIG-Identity.apk', $r->getStatusCode().' '.$r->headers->get('X-Accel-Redirect'));
    check('the download is an Android app', $r->headers->get('Content-Type') === 'application/vnd.android.package-archive', (string) $r->headers->get('Content-Type'));

    $wallet->setEnabled(false, 'selftest');
    check('the setting turns the download off', ! $wallet->enabled());
    $body = json_decode($get('wallet-app')->getContent(), true);
    check('off: the page says so, with no download address', $body['enabled'] === false && $body['available'] === false && $body['download_url'] === null, json_encode($body));
    check('off: the APK is not sent', $get('wallet-app/SIG-Identity.apk')->getStatusCode() === 404);
    check('the change is in the audit trail', DB::table('audit_events')->where('action', 'settings.wallet_download')->where('actor', 'selftest')->exists());

    $wallet->setEnabled(true, 'selftest');
    check('the setting turns it on again', $wallet->enabled() && $get('wallet-app/SIG-Identity.apk')->getStatusCode() === 200);

    check('changing the setting needs a signed-in administrator', in_array($http->handle(Request::create('/attendance/api/v1/settings/wallet-download', 'PUT', ['enabled' => false], [], [], ['HTTP_ACCEPT' => 'application/json']))->getStatusCode(), [401, 403, 419], true));
    check('the setting is unchanged by that request', $wallet->enabled());
} catch (Throwable $e) {
    check('no error', false, $e->getMessage());
} finally {
    DB::rollBack();
    @unlink("$dir/SIG-Identity.apk");
    @unlink("$dir/wallet.json");
    @rmdir($dir);
}

exit($failures ? 1 : 0);
