<?php
// Entra ID self-test, run inside the attendance-api container (scripts/test-identity.py
// pipes it to `php`). No tenant needed: a self-signed RSA key stands in for Microsoft's
// signing keys and Microsoft Graph is faked. Database changes are rolled back.

use App\Http\Controllers\Api\EntraAuthController;
use App\Models\Employee;
use App\Models\User;
use App\Services\Credentials\CredentialOfferService;
use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraDirectorySync;
use App\Services\Identity\EntraException;
use App\Support\Jose;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenant = '11111111-2222-3333-4444-555555555555';
$client = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
config([
    'cache.default' => 'array',
    'attendance.entra.tenant_id' => $tenant,
    'attendance.entra.client_id' => $client,
    'attendance.entra.client_secret' => 'test-secret',
    'attendance.entra.sync_group_id' => null,
    'attendance.entra.employee_id_attribute' => 'employeeId',
    'attendance.entra.auto_provision' => true,
]);
app('cache')->setDefaultDriver('array');

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL')." $name".($ok || $detail === '' ? '' : " ($detail)")."\n";
    $failures += $ok ? 0 : 1;
}

function rsaKeyAndCert(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => 'entra-test'], $key);
    $cert = openssl_csr_sign($csr, null, $key, 1);
    openssl_x509_export($cert, $pem);

    return [$key, preg_replace('/-----[^-]+-----|\s/', '', $pem)];
}

[$key, $x5c] = rsaKeyAndCert();
[$otherKey] = rsaKeyAndCert();
$issuer = "https://login.microsoftonline.com/$tenant/v2.0";
Cache::put('entra:discovery', [
    'issuer' => $issuer,
    'authorization_endpoint' => "https://login.microsoftonline.com/$tenant/oauth2/v2.0/authorize",
    'token_endpoint' => "https://login.microsoftonline.com/$tenant/oauth2/v2.0/token",
    'jwks_uri' => "https://login.microsoftonline.com/$tenant/discovery/v2.0/keys",
]);
$jwks = [['kty' => 'RSA', 'kid' => 'k1', 'x5c' => [$x5c]]];
Cache::put('entra:jwks', $jwks);

function idToken(array $claims, $key, array $header = ['alg' => 'RS256', 'kid' => 'k1']): string
{
    $input = Jose::b64url(json_encode($header)).'.'.Jose::b64url(json_encode($claims));
    openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256);

    return $input.'.'.Jose::b64url($signature);
}

// Directory: a mutable fake of Microsoft Graph.
$directory = [];
Http::fake(function ($request) use (&$directory, $tenant, $jwks) {
    $url = $request->url();
    if (str_contains($url, '/oauth2/v2.0/token')) {
        return Http::response(['access_token' => 'graph-token', 'expires_in' => 3600]);
    }
    if (str_contains($url, '/discovery/v2.0/keys')) {
        return Http::response(['keys' => $jwks]);
    }
    if (preg_match('#/v1\.0/users/([0-9a-f-]{36})#', $url, $m)) {
        foreach ($directory as $user) {
            if ($user['id'] === $m[1]) {
                return Http::response($user);
            }
        }

        return Http::response(['error' => ['code' => 'Request_ResourceNotFound']], 404);
    }
    if (str_contains($url, '/v1.0/users')) {
        return Http::response(['value' => array_values($directory)]);
    }

    return Http::response('unexpected '.$url, 500);
});

$entra = app(EntraClient::class);
$now = time();
$valid = ['iss' => $issuer, 'aud' => $client, 'exp' => $now + 600, 'nbf' => $now - 5, 'iat' => $now - 5,
    'nonce' => 'n-123', 'oid' => '00000000-0000-0000-0000-00000000aaaa', 'tid' => $tenant,
    'name' => 'Entra Officer', 'preferred_username' => 'entra.officer@example.gov.sb'];

check('Entra enabled when tenant, client and secret are set', EntraClient::enabled());
$url = $entra->authorizeUrl('state-1', 'n-123', str_repeat('v', 64));
check('authorize URL uses PKCE S256, state and nonce',
    str_contains($url, 'code_challenge_method=S256') && str_contains($url, 'state=state-1') && str_contains($url, 'nonce=n-123'));

$claims = $entra->validateIdToken(idToken($valid, $key), 'n-123');
check('valid ID token accepted', ($claims['oid'] ?? null) === $valid['oid']);

$refusals = [
    'wrong audience' => [idToken(['aud' => 'someone-else'] + $valid, $key), 'n-123'],
    'wrong issuer (other tenant)' => [idToken(['iss' => 'https://login.microsoftonline.com/other/v2.0'] + $valid, $key), 'n-123'],
    'wrong nonce (replayed token)' => [idToken($valid, $key), 'n-other'],
    'expired' => [idToken(['exp' => $now - 600] + $valid, $key), 'n-123'],
    'signed by another key' => [idToken($valid, $otherKey), 'n-123'],
    'unknown key id' => [idToken($valid, $key, ['alg' => 'RS256', 'kid' => 'nope']), 'n-123'],
    'alg none' => [Jose::b64url('{"alg":"none","kid":"k1"}').'.'.Jose::b64url(json_encode($valid)).'.', 'n-123'],
    'missing oid' => [idToken(array_diff_key($valid, ['oid' => 1]), $key), 'n-123'],
];
foreach ($refusals as $name => [$token, $nonce]) {
    try {
        $entra->validateIdToken($token, $nonce);
        check("ID token refused: $name", false, 'accepted');
    } catch (EntraException $e) {
        check("ID token refused: $name", $e->reason === 'ID_TOKEN_INVALID', $e->reason);
    }
}

DB::beginTransaction();
try {
    $sync = app(EntraDirectorySync::class);
    $directory = [
        ['id' => '00000000-0000-0000-0000-00000000aaaa', 'displayName' => 'Entra Officer', 'mail' => 'entra.officer@example.gov.sb',
            'userPrincipalName' => 'entra.officer@example.gov.sb', 'accountEnabled' => true, 'department' => 'Information Systems',
            'companyName' => null, 'employeeId' => 'SIG-ENTRA-T01'],
        ['id' => '00000000-0000-0000-0000-00000000bbbb', 'displayName' => 'Different Name In Entra', 'mail' => 'one@example.gov.sb',
            'userPrincipalName' => 'one@example.gov.sb', 'accountEnabled' => true, 'department' => 'Other Department',
            'employeeId' => 'SIG-TEST-001'],
        ['id' => '00000000-0000-0000-0000-00000000cccc', 'displayName' => 'Service Account', 'accountEnabled' => true,
            'userPrincipalName' => 'svc@example.gov.sb'],
        ['id' => '00000000-0000-0000-0000-00000000dddd', 'displayName' => 'Disabled Officer', 'accountEnabled' => false,
            'userPrincipalName' => 'gone@example.gov.sb', 'department' => 'Information Systems', 'employeeId' => 'SIG-ENTRA-T02'],
    ];
    $counts = $sync->syncAll('system:selftest');
    check('sync counts: 2 created, 1 linked, 1 skipped',
        $counts['created'] === 2 && $counts['linked'] === 1 && $counts['skipped'] === 1, json_encode($counts));
    $e1 = Employee::find('SIG-ENTRA-T01');
    check('Entra employee created active with department', $e1?->source === 'entra' && $e1->isActive() && $e1->department?->name === 'Information Systems');
    check('disabled Entra account is inactive', Employee::find('SIG-ENTRA-T02')?->employment_status === 'inactive');
    $r1 = Employee::find('SIG-TEST-001');
    check('registry employee linked, registry data kept',
        $r1->source === 'registry' && $r1->entra_object_id === '00000000-0000-0000-0000-00000000bbbb' && $r1->display_name === 'Example Officer One');

    $claims = app(CredentialOfferService::class)->claimsFor($e1);
    check('credential claims for Entra employee (default organisation, division = department)',
        $claims['organisation'] === config('attendance.credential.default_organisation') && $claims['division'] === 'Information Systems'
        && $claims['employee_id'] === 'SIG-ENTRA-T01');

    $resolve = new ReflectionMethod(EntraAuthController::class, 'resolveUser');
    $controller = app(EntraAuthController::class);
    $user = $resolve->invoke($controller, $valid);
    check('first Microsoft sign-in provisions an officer account',
        $user->role === 'officer' && $user->employee_id === 'SIG-ENTRA-T01' && $user->auth_source === 'entra' && $user->password === null);
    $again = $resolve->invoke($controller, $valid);
    check('second sign-in reuses the same account', $again->id === $user->id && User::where('employee_id', 'SIG-ENTRA-T01')->count() === 1);

    try {
        $resolve->invoke($controller, ['oid' => '00000000-0000-0000-0000-00000000cccc', 'preferred_username' => 'svc@example.gov.sb'] + $valid);
        check('Microsoft account without employee number refused', false, 'accepted');
    } catch (EntraException $e) {
        check('Microsoft account without employee number refused', $e->reason === 'ENTRA_NOT_EMPLOYEE', $e->reason);
    }
    try {
        $resolve->invoke($controller, ['oid' => '00000000-0000-0000-0000-00000000dddd', 'preferred_username' => 'gone@example.gov.sb'] + $valid);
        check('disabled Entra employee cannot sign in', false, 'accepted');
    } catch (EntraException $e) {
        check('disabled Entra employee cannot sign in', $e->reason === 'EMPLOYEE_INACTIVE', $e->reason);
    }

    // The officer leaves the attendance scope: the next sync marks them removed, and sign-in stops.
    $directory = array_values(array_filter($directory, fn ($u) => $u['id'] !== '00000000-0000-0000-0000-00000000aaaa'));
    $counts = $sync->syncAll('system:selftest');
    check('employee missing from Entra is marked removed', Employee::find('SIG-ENTRA-T01')->employment_status === 'removed', json_encode($counts));
    check('registry employee is never removed by the Entra sync', Employee::find('SIG-TEST-001')->employment_status !== 'removed');
    try {
        $resolve->invoke($controller, $valid);
        check('removed employee cannot sign in', false, 'accepted');
    } catch (EntraException $e) {
        check('removed employee cannot sign in', $e->reason === 'EMPLOYEE_INACTIVE', $e->reason);
    }
} finally {
    DB::rollBack();
}
check('test data rolled back', Employee::find('SIG-ENTRA-T01') === null);

exit($failures ? 1 : 0);
