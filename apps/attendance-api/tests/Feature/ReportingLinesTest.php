<?php

namespace Tests\Feature;

use App\Services\Identity\EntraException;
use App\Services\Organisation\ReportingLines;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportingLinesTest extends TestCase
{
    private const GRAPH = 'https://graph.example/v1.0';

    private function id(int $n): string
    {
        return sprintf('aaaaaaaa-0000-4000-8000-%012d', $n);
    }

    private function preview(): array
    {
        $links = array_map(fn ($group) => ['group_id' => $group], config('reporting.groups'));

        return app(ReportingLines::class)->preview($links, true);
    }

    private function member(int $n): array
    {
        return ['id' => $this->id($n), 'displayName' => 'Officer', 'department' => 'ICTS',
            'jobTitle' => $n === 2 ? null : 'Analyst', 'accountEnabled' => $n !== 10];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['attendance.entra.tenant_id' => $this->id(100), 'attendance.entra.graph_url' => self::GRAPH,
            'reporting.enabled' => true, 'reporting.groups' => [$this->id(101)], 'reporting.director' => $this->id(1)]);
        Http::preventStrayRequests();
        Cache::put('entra:app-token', 'test');
    }

    public function test_report_credentials_are_isolated_from_operational_sign_in_and_sync(): void
    {
        config(['reporting.tenant_id' => $this->id(300), 'reporting.client_id' => $this->id(301),
            'reporting.client_secret' => 'synthetic', 'attendance.entra.client_secret' => null]);
        Http::fakeSequence()
            ->push(['access_token' => 'report-only'])
            ->push(['value' => [$this->member(1)]])
            ->push(['responses' => [['id' => '0', 'status' => 404]]]);
        $chart = $this->preview();
        $this->assertSame($this->id(300), $chart['tenant']);
        $this->assertFalse(\App\Services\Identity\EntraClient::enabled());
        $this->assertSame('test', Cache::get('entra:app-token'));
        Http::assertSent(fn ($request) => $request->url() === 'https://login.microsoftonline.com/'.$this->id(300).'/oauth2/v2.0/token'
            && $request['client_id'] === $this->id(301) && $request['client_secret'] === 'synthetic');
        $this->assertCount(2, Http::recorded(fn ($request) => $request->hasHeader('Authorization', 'Bearer report-only')));
    }

    public function test_scoped_paged_membership_and_reporting_paths(): void
    {
        config(['reporting.groups' => [$this->id(101), $this->id(102)]]);
        $group = fn ($n) => self::GRAPH.'/groups/'.$this->id($n).'/transitiveMembers/microsoft.graph.user';
        $next = $group(101).'?page=2';
        $duplicate = ['id' => strtoupper($this->id(2)), 'department' => 'Other', 'displayName' => 'Changed'] + $this->member(2);
        Http::fake([
            $next => Http::response(['value' => array_map($this->member(...), range(3, 9))]),
            $group(101).'?*' => Http::response(['value' => [$this->member(1), $this->member(2)], '@odata.nextLink' => $next]),
            $group(102).'?*' => Http::response(['value' => [$duplicate, $this->member(10)]]),
            self::GRAPH.'/$batch' => function ($request) {
                $this->assertCount(9, $request['requests']);
                $answers = [];
                foreach ([99, 1, 2, null, 99, 7, 6, 6, 9] as $i => $manager) {
                    $this->assertSame('/users/'.$this->id($i + 1).'/manager?$select=id', $request['requests'][$i]['url']);
                    $answers[] = ['id' => (string) $i, 'status' => $manager ? 200 : 404,
                        'body' => $manager ? ['id' => $this->id($manager)] : []];
                }

                return Http::response(['responses' => array_reverse($answers)]);
            },
        ]);
        $result = $this->preview();
        Http::assertSentCount(4);
        $this->assertCount(3, $result['connected']);
        $this->assertCount(6, $result['unresolved']);
        $this->assertTrue($result['directory'][$this->id(10)]['disabled']);
        $this->assertStringNotContainsString($this->id(99), json_encode($result));
        $second = $result['connected'][$this->id(2)];
        $this->assertSame([$this->id(3)], $second['reports']);
        $this->assertArrayNotHasKey('department', $second);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'companyName') || str_contains($request->url(), 'department'));
        $this->assertSame('missing', $second['issues']['jobTitle']);
        $this->assertSame('conflicting_records', $second['issues']['displayName']);
        foreach ([4 => 'not_set', 5 => 'outside_scope', 6 => 'cycle', 7 => 'cycle', 8 => 'broken_chain', 9 => 'cycle'] as $n => $issue) {
            $this->assertSame($issue, $result['unresolved'][$this->id($n)]['issues']['manager']);
        }
    }

    public function test_group_only_discovers_distinct_branches_without_guessing_a_director(): void
    {
        config(['reporting.director' => '']);
        $answers = [];
        foreach ([99, 1, null, 3, null, 7, 6, 6] as $i => $manager) {
            $answers[] = ['id' => (string) $i, 'status' => $manager ? 200 : 404,
                'body' => $manager ? ['id' => $this->id($manager)] : []];
        }
        $members = array_map($this->member(...), range(1, 8));
        $members[1]['jobTitle'] = 'Director';
        Http::fakeSequence()->push(['value' => $members])->push(['responses' => $answers]);
        $chart = $this->preview();
        $this->assertNull($chart['director']);
        $this->assertSame([$this->id(1), $this->id(3)], $chart['roots']);
        $this->assertCount(4, $chart['connected']);
        $this->assertSame([$this->id(2)], $chart['connected'][$this->id(1)]['reports']);
        $this->assertSame('outside_scope', $chart['connected'][$this->id(1)]['issues']['manager']);
        $this->assertSame('not_set', $chart['connected'][$this->id(3)]['issues']['manager']);
        $this->assertCount(4, $chart['unresolved']);
        $this->assertSame('not_set', $chart['unresolved'][$this->id(5)]['issues']['manager']);
        $this->assertSame('cycle', $chart['unresolved'][$this->id(6)]['issues']['manager']);
        $this->assertSame('broken_chain', $chart['unresolved'][$this->id(8)]['issues']['manager']);
        $this->assertStringNotContainsString($this->id(99), json_encode($chart));
    }

    public function test_discovery_with_no_valid_root_keeps_people_in_review(): void
    {
        config(['reporting.director' => null]);
        Http::fakeSequence()->push(['value' => [$this->member(1)]])
            ->push(['responses' => [['id' => '0', 'status' => 200, 'body' => ['id' => $this->id(1)]]]]);
        $chart = $this->preview();
        $this->assertSame([], $chart['roots']);
        $this->assertSame([], $chart['connected']);
        $this->assertCount(1, $chart['unresolved']);
    }

    public function test_disabled_feature_makes_no_requests(): void
    {
        config(['reporting.enabled' => false]);
        Http::fake();
        $this->expectExceptionMessage('REPORTING_DISABLED');
        try {
            $this->preview();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_second_batch_failure_discards_the_first_batch(): void
    {
        $members = array_map($this->member(...), range(1, 22));
        $answers = array_map(fn ($n) => ['id' => (string) $n, 'status' => 404], range(0, 19));
        Http::fakeSequence()
            ->push(['value' => $members])
            ->push(['responses' => $answers])
            ->push([], 429);
        $this->expectExceptionMessage('GRAPH_UNAVAILABLE');
        try {
            $this->preview();
        } finally {
            Http::assertSentCount(3);
        }
    }

    public function test_invalid_scope_never_calls_graph(): void
    {
        Http::fake();
        foreach ([[], [''], [$this->id(101), 'invalid']] as $groups) {
            config(['reporting.groups' => $groups]);
            try {
                $this->preview();
                $this->fail('Expected invalid scope');
            } catch (EntraException $e) {
                $this->assertSame('REPORTING_SCOPE_INVALID', $e->reason);
            }
        }
        Http::assertNothingSent();
    }

    public static function failures(): array
    {
        return [
            'empty' => [['value' => []], null, 'REPORTING_DIRECTOR_MISSING'],
            'malformed page' => [[], null, 'GRAPH_UNAVAILABLE'],
            'wrong scope' => [['value' => [], '@odata.nextLink' => self::GRAPH.'/users'], null, 'GRAPH_UNAVAILABLE'],
            'missing answer' => [null, [], 'GRAPH_UNAVAILABLE'],
            'denied' => [null, [['id' => '0', 'status' => 403]], 'GRAPH_UNAVAILABLE'],
            'malformed answer' => [null, [['id' => '0', 'status' => 200]], 'GRAPH_UNAVAILABLE'],
        ];
    }

    #[DataProvider('failures')]
    public function test_no_partial_preview(?array $page, ?array $answers, string $reason): void
    {
        Http::fake([
            self::GRAPH.'/groups/*' => Http::response($page ?? ['value' => [$this->member(1)]]),
            self::GRAPH.'/$batch' => Http::response(['responses' => $answers]),
        ]);
        $this->expectException(EntraException::class);
        $this->expectExceptionMessage($reason);
        $this->preview();
    }
}
