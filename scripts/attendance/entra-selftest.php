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
    if (str_ends_with($url, '/v1.0/$batch')) {
        // Manager lookups: GET /users/{id}/manager; 'manager' in the fake holds the object ID.
        $responses = [];
        foreach ($request->data()['requests'] ?? [] as $r) {
            preg_match('#/users/([0-9a-f-]{36})/manager#', $r['url'], $m);
            $user = collect($directory)->firstWhere('id', $m[1] ?? '');
            $responses[] = ($user['manager'] ?? null)
                ? ['id' => $r['id'], 'status' => 200, 'body' => ['id' => $user['manager']]]
                : ['id' => $r['id'], 'status' => 404, 'body' => ['error' => ['code' => 'Request_ResourceNotFound']]];
        }

        return Http::response(['responses' => $responses]);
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
    $mgr = '00000000-0000-0000-0000-00000000eeee';
    $mgr2 = '00000000-0000-0000-0000-000000009999';
    // HR chose SIG-TEST-001's supervisor in the app: the sync must leave it alone.
    Employee::whereKey('SIG-TEST-001')->update(['supervisor_id' => null, 'supervisor_source' => 'manual']);
    $directory = [
        ['id' => '00000000-0000-0000-0000-00000000aaaa', 'displayName' => 'Entra Officer', 'mail' => 'entra.officer@example.gov.sb',
            'userPrincipalName' => 'entra.officer@example.gov.sb', 'accountEnabled' => true, 'department' => 'Information Systems',
            'companyName' => null, 'employeeId' => 'SIG-ENTRA-T01', 'manager' => $mgr],
        ['id' => $mgr, 'displayName' => 'Entra Manager', 'userPrincipalName' => 'entra.manager@example.gov.sb', 'accountEnabled' => true,
            'department' => 'Information Systems', 'employeeId' => 'SIG-ENTRA-T03', 'manager' => '00000000-0000-0000-0000-00000000ffff'],
        ['id' => $mgr2, 'displayName' => 'Second Manager', 'userPrincipalName' => 'second.manager@example.gov.sb', 'accountEnabled' => true,
            'department' => 'Information Systems', 'employeeId' => 'SIG-ENTRA-T04'],
        ['id' => '00000000-0000-0000-0000-00000000bbbb', 'displayName' => 'Different Name In Entra', 'mail' => 'one@example.gov.sb',
            'userPrincipalName' => 'one@example.gov.sb', 'accountEnabled' => true, 'department' => 'Other Department',
            'employeeId' => 'SIG-TEST-001', 'manager' => $mgr],
        ['id' => '00000000-0000-0000-0000-00000000cccc', 'displayName' => 'Service Account', 'accountEnabled' => true,
            'userPrincipalName' => 'svc@example.gov.sb'],
        ['id' => '00000000-0000-0000-0000-00000000dddd', 'displayName' => 'Disabled Officer', 'accountEnabled' => false,
            'userPrincipalName' => 'gone@example.gov.sb', 'department' => 'Information Systems', 'employeeId' => 'SIG-ENTRA-T02'],
    ];
    $counts = $sync->syncAll('system:selftest');
    check('sync counts: 4 created, 1 linked, 1 skipped',
        $counts['created'] === 4 && $counts['linked'] === 1 && $counts['skipped'] === 1, json_encode($counts));
    $t01 = Employee::find('SIG-ENTRA-T01');
    check('Entra manager becomes the supervisor', $t01->supervisor_id === 'SIG-ENTRA-T03' && $t01->supervisor_source === 'entra',
        $t01->supervisor_id.'/'.$t01->supervisor_source);
    $r1 = Employee::find('SIG-TEST-001');
    check('supervisor chosen by HR is kept', $r1->supervisor_id === null && $r1->supervisor_source === 'manual' && $counts['supervisors_kept'] === 1);
    check('manager who is not an employee here leaves no supervisor',
        Employee::find('SIG-ENTRA-T03')->supervisor_id === null && $counts['managers_unknown'] === 1, json_encode($counts));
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
    $manager = $resolve->invoke($controller, ['oid' => $mgr, 'preferred_username' => 'entra.manager@example.gov.sb'] + $valid);
    check('first sign-in of an Entra manager provisions a supervisor account', $manager->role === 'supervisor', $manager->role);

    // An officer account becomes a supervisor account once the person has reports in Entra ID.
    $second = User::create(['username' => 'entra-selftest-mgr2', 'display_name' => 'Second Manager', 'role' => 'officer',
        'employee_id' => 'SIG-ENTRA-T04', 'active' => true, 'auth_source' => 'entra', 'password' => null]);
    $directory[0]['manager'] = $mgr2;
    $counts = $sync->syncAll('system:selftest');
    check('changed manager in Entra moves the supervisor', Employee::find('SIG-ENTRA-T01')->supervisor_id === 'SIG-ENTRA-T04');
    check('officer account of a new manager becomes supervisor',
        $second->fresh()->role === 'supervisor' && $counts['supervisor_roles_given'] === 1, json_encode($counts));
    $counts = $sync->syncAll('system:selftest');
    check('repeat sync changes no supervisor', $counts['supervisors_set'] === 0 && $counts['supervisors_cleared'] === 0, json_encode($counts));

    // A manager chain that comes back round (Entra data error) is refused.
    $directory[2]['manager'] = '00000000-0000-0000-0000-00000000aaaa';
    $counts = $sync->syncAll('system:selftest');
    check('manager loop refused', $counts['supervisor_loops'] === 1 && Employee::find('SIG-ENTRA-T04')->supervisor_id === null, json_encode($counts));

    // No manager in Entra any more: the supervisor is cleared (the loop then resolves).
    unset($directory[0]['manager']);
    $counts = $sync->syncAll('system:selftest');
    check('manager removed in Entra clears the supervisor',
        Employee::find('SIG-ENTRA-T01')->supervisor_id === null && Employee::find('SIG-ENTRA-T04')->supervisor_id === 'SIG-ENTRA-T01', json_encode($counts));

    // HR hands the supervisor back to Entra ID: it is taken from Entra straight away.
    $directory[0]['manager'] = $mgr;
    Employee::whereKey('SIG-ENTRA-T01')->update(['supervisor_id' => null, 'supervisor_source' => 'manual']);
    $sync->syncAll('system:selftest');
    check('sync keeps a supervisor HR chose (none)', Employee::find('SIG-ENTRA-T01')->supervisor_id === null);
    Employee::whereKey('SIG-ENTRA-T01')->update(['supervisor_source' => 'entra']);
    $sync->followManager(Employee::find('SIG-ENTRA-T01'));
    check('follow Entra ID again takes the manager now', Employee::find('SIG-ENTRA-T01')->supervisor_id === 'SIG-ENTRA-T03');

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

    // Email matching: an Entra account without an employee number links to the one HR-controlled
    // employee with the same email (case ignored), never to a self-registered one.
    $unit = Employee::find('SIG-TEST-001')->department_id;
    $mk = fn ($id, $email, $source) => Employee::create(['employee_id' => $id, 'hr_reference' => $id, 'display_name' => "Email Test $id",
        'department_id' => $unit, 'employment_status' => 'active', 'source' => $source, 'email' => $email]);
    $mk('SIG-MAIL-T01', 'Mail.Only@Example.gov.sb', 'manual');
    $mk('SIG-MAIL-T02', 'dup@example.gov.sb', 'manual');
    $mk('SIG-MAIL-T03', 'DUP@example.gov.sb', 'registry');
    $mk('SIG-MAIL-T04', 'self.typed@example.gov.sb', 'self');
    $oMail = '00000000-0000-0000-0000-0000000a0001';
    $oDup = '00000000-0000-0000-0000-0000000a0002';
    $oSelf = '00000000-0000-0000-0000-0000000a0003';
    $oNone = '00000000-0000-0000-0000-0000000a0004';
    $directory[] = ['id' => $oMail, 'displayName' => 'Name In Entra', 'mail' => null, 'userPrincipalName' => 'mail.only@example.gov.sb',
        'accountEnabled' => true, 'department' => 'Somewhere Else', 'manager' => $mgr];
    $directory[] = ['id' => $oDup, 'displayName' => 'Duplicate', 'mail' => 'dup@example.gov.sb', 'userPrincipalName' => 'dup@example.gov.sb', 'accountEnabled' => true];
    $directory[] = ['id' => $oSelf, 'displayName' => 'Self Typed', 'mail' => 'self.typed@example.gov.sb', 'userPrincipalName' => 'st@example.gov.sb', 'accountEnabled' => true];
    $directory[] = ['id' => $oNone, 'displayName' => 'Nobody', 'mail' => 'nobody@example.gov.sb', 'userPrincipalName' => 'nobody@example.gov.sb', 'accountEnabled' => true];
    $before = Employee::count();
    $counts = $sync->syncAll('system:selftest');
    $m1 = Employee::find('SIG-MAIL-T01');
    check('email match links an HR employee (sign-in name, case ignored)', $m1->entra_object_id === $oMail, json_encode($counts));
    check('email match keeps HR data (name, unit, source)',
        $m1->display_name === 'Email Test SIG-MAIL-T01' && $m1->department_id === $unit && $m1->source === 'manual');
    check('email match takes the Entra manager as supervisor', $m1->supervisor_id === 'SIG-ENTRA-T03' && $m1->supervisor_source === 'entra',
        $m1->supervisor_id.'/'.$m1->supervisor_source);
    check('email matching several employees links none',
        Employee::find('SIG-MAIL-T02')->entra_object_id === null && Employee::find('SIG-MAIL-T03')->entra_object_id === null);
    check('self-registered email is never matched', Employee::find('SIG-MAIL-T04')->entra_object_id === null);
    check('email matching creates no employee', Employee::count() === $before);
    check('conflict of a shared email is in the audit log',
        DB::table('audit_events')->where('action', 'entra.conflict')->where('metadata', 'like', '%several employees%')->exists());
    check('email link is in the audit log', DB::table('audit_events')->where('action', 'entra.linked_by_email')->where('object_ref', 'employee:SIG-MAIL-T01')->exists());
    $counts = $sync->syncAll('system:selftest');
    check('repeat sync keeps the email link', Employee::find('SIG-MAIL-T01')->entra_object_id === $oMail && Employee::find('SIG-MAIL-T01')->source === 'manual');

    $mailUser = $resolve->invoke($controller, ['oid' => $oMail, 'preferred_username' => 'mail.only@example.gov.sb', 'name' => 'Name In Entra'] + $valid);
    check('Microsoft sign-in of an email-linked person gets their employee', $mailUser->employee_id === 'SIG-MAIL-T01' && $mailUser->auth_source === 'entra');
    // A person signs in before any sync: the link is made at sign-in.
    $mk('SIG-MAIL-T05', 'first.signin@example.gov.sb', 'registry');
    $oFirst = '00000000-0000-0000-0000-0000000a0005';
    $directory[] = ['id' => $oFirst, 'displayName' => 'First', 'mail' => 'FIRST.signin@example.gov.sb', 'userPrincipalName' => 'fs@example.gov.sb', 'accountEnabled' => true];
    $firstUser = $resolve->invoke($controller, ['oid' => $oFirst, 'preferred_username' => 'fs@example.gov.sb'] + $valid);
    check('first Microsoft sign-in links by email without a sync', $firstUser->employee_id === 'SIG-MAIL-T05'
        && Employee::find('SIG-MAIL-T05')->entra_object_id === $oFirst);
    foreach (['shared email' => $oDup, 'self-registered email' => $oSelf, 'unknown email' => $oNone] as $label => $oid) {
        try {
            $resolve->invoke($controller, ['oid' => $oid, 'preferred_username' => "x$oid@example.gov.sb"] + $valid);
            check("Microsoft sign-in refused: $label", false, 'accepted');
        } catch (EntraException $e) {
            check("Microsoft sign-in refused: $label", $e->reason === 'ENTRA_NOT_EMPLOYEE', $e->reason);
        }
    }

    // HR sets an email in the app: an email of another employee is refused, case ignored.
    $hr = User::where('role', 'hr')->where('active', true)->first() ?? User::where('role', 'admin')->first();
    $people = app(\App\Http\Controllers\Api\PeopleController::class);
    $request = fn ($email) => tap(\Illuminate\Http\Request::create('/x', 'PUT', ['email' => $email]), fn ($r) => $r->setUserResolver(fn () => $hr));
    $result = $people->updateEmail($request('New.Address@Example.gov.sb'), 'SIG-MAIL-T04');
    check('HR changes an email (stored in lower case)', Employee::find('SIG-MAIL-T04')->email === 'new.address@example.gov.sb');
    $result = $people->updateEmail($request('MAIL.ONLY@example.gov.sb'), 'SIG-MAIL-T04');
    check('HR cannot give an email of another employee', $result instanceof \Illuminate\Http\JsonResponse && $result->status() === 422
        && Employee::find('SIG-MAIL-T04')->email === 'new.address@example.gov.sb');
    $result = $people->updateEmail($request('x@example.gov.sb'), 'SIG-ENTRA-T03');
    check('email of an Entra employee is changed in Entra only', $result instanceof \Illuminate\Http\JsonResponse && $result->status() === 422);
    check('email change is in the audit log', DB::table('audit_events')->where('action', 'employee.email_changed')->where('object_ref', 'employee:SIG-MAIL-T04')->exists());
    $directory = array_values(array_filter($directory, fn ($u) => ! in_array($u['id'], [$oMail, $oDup, $oSelf, $oNone, $oFirst], true)));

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
