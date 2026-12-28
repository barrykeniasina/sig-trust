<?php
// Run on the isolated upgrade database. Use fake Graph responses and roll back test entries.
use App\Http\Controllers\Api\SigApplicationController;
use App\Models\User;
use App\Services\Organisation\MyTeam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
function verifyPortal(bool $ok, string $name): void
{
    if (! $ok) {
        throw new RuntimeException("FAIL $name");
    }
    echo "PASS $name\n";
}

Http::preventStrayRequests();
$tenant = (string) Str::uuid();
$oid = (string) Str::uuid();
$groups = [(string) Str::uuid(), (string) Str::uuid()];
config(['attendance.entra.tenant_id' => $tenant, 'attendance.entra.client_id' => $tenant,
    'attendance.entra.client_secret' => 'simulated', 'cache.default' => 'array']);
Cache::put('entra:app-token', 'simulated');
$memberships = [$groups[0]];
Http::fake(function ($request) use (&$memberships, $oid, $groups) {
    $path = parse_url($request->url(), PHP_URL_PATH);
    if (str_ends_with($path, '/memberOf')) {
        return Http::response(['value' => array_map(fn ($id) => ['id' => $id, '@odata.type' => '#microsoft.graph.group'], $memberships)]);
    }
    if (in_array(basename($path), $groups, true)) {
        return Http::response(['id' => basename($path), 'displayName' => 'Test group']);
    }
    return Http::response(['id' => $oid, 'accountEnabled' => true]);
});
DB::beginTransaction();
try {
    $admin = User::where('role', 'super_admin')->where('active', true)->firstOrFail();
    $supervisor = User::where('username', 'supervisor1')->firstOrFail();
    verifyPortal(MyTeam::allowed($supervisor) && ! MyTeam::allowed($admin), 'Team scope');
    $team = app(MyTeam::class);
    $today = now(config('attendance.timezone'));
    $summary = $team->today($supervisor, $today);
    verifyPortal($summary['total'] === array_sum($summary['categories']), 'Team attendance counts');
    $calendar = $team->calendar($supervisor, $today->copy()->startOfMonth(), ['unit' => null, 'away' => false]);
    verifyPortal(count($calendar['dates']) === $today->daysInMonth && isset($calendar['outlook_enabled']), 'Team calendar');

    $controller = app(SigApplicationController::class);
    $request = Request::create('/sig-applications', 'POST', [
        'name' => 'Test '.$oid, 'category' => 'Test', 'owner' => 'Test', 'icon' => 'apps',
        'url' => 'https://example.org/', 'status' => 'published', 'featured' => true,
        'display_order' => 5, 'group_match' => 'all', 'group_ids' => $groups,
    ]);
    $request->setUserResolver(fn () => $admin);
    verifyPortal($controller->save($request)->getStatusCode() === 204, 'Publish to two groups');
    $supervisor->entra_object_id = $oid;
    $request->setUserResolver(fn () => $supervisor);
    $request->setLaravelSession(session()->driver());
    session()->put('sig_apps_oid', $oid);
    $matches = fn () => collect($controller->mine($request)->getData(true))->firstWhere('name', 'Test '.$oid);
    verifyPortal(! $matches(), 'Hidden for one group');
    $memberships = $groups;
    Cache::forget("sig-apps:$tenant:$oid");
    $visible = $matches();
    verifyPortal($visible && $visible['featured'] && ! isset($visible['access_groups']), 'Visible for both groups without directory details');
    session()->forget('sig_apps_oid');
    verifyPortal(! $supervisor->applicationIdentity(), 'UAT requires Microsoft session');
} finally {
    DB::rollBack();
}
