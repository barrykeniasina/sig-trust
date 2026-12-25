<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Organisation\ReportingSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportingSnapshotTest extends TestCase
{
    private const URL = '/attendance/api/v1/org/reporting-lines';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => str_repeat('a', 32), 'reporting.demo' => true]);
        Http::preventStrayRequests();
    }

    private function account(string $role): User
    {
        $user = new User(['role' => $role, 'username' => 'test', 'active' => true, 'auth_source' => 'local']);
        $user->id = 7;

        return $user;
    }

    public function test_access_and_synthetic_refresh(): void
    {
        DB::shouldReceive('table')->with('audit_events')->twice()->andReturnSelf();
        DB::shouldReceive('insert')->twice()->andReturnTrue();
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs($this->account('hr'))->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL.'/refresh')->assertForbidden();
        $this->actingAs($this->account('super_admin'))->postJson(self::URL.'/refresh')
            ->assertOk()->assertJsonPath('demo', true)->assertJsonCount(11, 'chart.connected')->assertJsonCount(5, 'chart.unresolved');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('chart.director', 'demo-0');
        config(['reporting.demo' => false, 'reporting.enabled' => false]);
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL.'/refresh')->assertForbidden();
    }

    public function test_live_scope_refresh_failures_and_revocation(): void
    {
        $id = 'aaaaaaaa-0000-4000-8000-000000000001';
        $group = 'bbbbbbbb-0000-4000-8000-000000000002';
        config(['reporting.demo' => false, 'reporting.enabled' => true, 'reporting.groups' => [$group],
            'reporting.director' => $id, 'reporting.reviewers' => ['7'], 'attendance.entra.tenant_id' => $group,
            'attendance.entra.graph_url' => 'https://graph.example/v1.0']);
        Cache::put('entra:app-token', 'fake');
        DB::shouldReceive('table')->with('audit_events')->times(4)->andReturnSelf();
        DB::shouldReceive('insert')->times(4)->andReturnTrue();
        Http::fakeSequence()
            ->push(['value' => [['id' => $id, 'accountEnabled' => true, 'displayName' => 'Test']]])
            ->push(['responses' => [['id' => '0', 'status' => 404]]])
            ->push([], 503)
            ->push([], 403);
        $snapshot = app(ReportingSnapshot::class);
        $ok = $snapshot->refresh('scheduler', true);
        $this->assertSame($id, $ok['chart']['director']);
        $this->assertNull($snapshot->refresh('scheduler', true));
        $this->actingAs($this->account('officer'))->getJson(self::URL)->assertOk();
        $this->postJson(self::URL.'/refresh')->assertForbidden();
        $this->travel(31)->minutes();
        $failed = $snapshot->refresh('scheduler', true);
        $this->assertSame('GRAPH_UNAVAILABLE', $failed['failure']);
        $this->assertSame($ok['success'], $failed['success']);
        $this->assertSame($ok['chart'], $failed['chart']);
        config(['reporting.groups' => [$id]]);
        $this->assertNull($snapshot->current()['chart']);
        config(['reporting.groups' => [$group]]);
        $this->assertNull($snapshot->refresh('scheduler')['chart']);
        $this->assertNull($snapshot->current()['chart']);
    }
}
