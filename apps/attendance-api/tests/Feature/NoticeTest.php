<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Illuminate\Support\Facades\Http;
use App\Services\Notifications\NoticeMail;
use Tests\WorkforceTables;

class NoticeTest extends TestCase
{
    use WorkforceTables;

    private const URL = '/attendance/api/v1/notices';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['app.key' => str_repeat('a', 32), 'attendance.timezone' => 'Pacific/Guadalcanal']);
        $this->travelTo('2026-12-27 01:00:00');
        DB::statement('CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE employees(employee_id TEXT PRIMARY KEY, department_id INTEGER)');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, role TEXT, employee_id TEXT, department_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE audit_events(actor TEXT, action TEXT, object_ref TEXT, metadata TEXT, correlation_id TEXT, occurred_at TEXT)');
        DB::statement('CREATE TABLE directory_group_approvals(tenant TEXT, group_id TEXT, unit_id INTEGER)');
        $this->permissions();
        $this->role('publisher', 'organisation', ['notices' => 'CRU']);
        $this->role('officer', 'own', []);
        $this->role('writer', 'organisation', ['notices' => 'CR']);
        (require database_path('migrations/2026_12_27_000190_workforce_notices.php'))->up();
        (require database_path('migrations/2026_12_27_000191_notice_email.php'))->up();
        (require database_path('migrations/2026_12_27_000192_notice_permissions.php'))->up();
        DB::statement("INSERT INTO departments VALUES (1,'Ministry',NULL,1),(2,'ICT',1,1),(3,'Other',NULL,1)");
        DB::statement("INSERT INTO employees VALUES ('E',2)");
        DB::statement("INSERT INTO users VALUES (1,'admin','super_admin',NULL,NULL,1),(2,'publisher','publisher',NULL,1,1),
            (3,'reader','officer','E',3,1),(4,'other','publisher',NULL,3,1),(5,'writer','writer',NULL,1,1)");
        DB::statement('ALTER TABLE users ADD COLUMN email TEXT');
        DB::statement('ALTER TABLE employees ADD COLUMN email TEXT');
    }

    private function form(): array
    {
        return ['kind' => 'circular', 'title' => 'Office hours', 'body' => 'New timetable', 'reference' => 'TEST',
            'unit_id' => 1, 'pinned' => true, 'starts_on' => '2026-12-27', 'ends_on' => '2026-12-28'];
    }

    public function test_publication_scopes_and_withdrawal(): void
    {
        $url = self::URL;
        $this->actingAs(User::find(3))->postJson($url, $this->form())->assertForbidden();
        $this->getJson($url.'?manage=1')->assertForbidden();
        $this->actingAs(User::find(5))->postJson($url, ['reference' => ''] + $this->form())->assertUnprocessable();
        $id = $this->postJson($url, $this->form())->assertCreated()->json('id');
        $this->getJson($url)->assertJsonCount(0, 'notices');
        $this->postJson("$url/$id/publish", ['revision' => 1])->assertForbidden();
        $this->putJson("$url/$id", ['revision' => 1, 'unit_id' => 3] + $this->form())->assertForbidden();
        $this->putJson("$url/$id", ['revision' => 1] + $this->form())->assertNoContent();
        $this->actingAs(User::find(4))->postJson("$url/$id/publish", ['revision' => 2])->assertForbidden();
        $this->getJson($url.'?manage=1')->assertJsonCount(0, 'notices');
        $this->actingAs(User::find(2))->postJson("$url/$id/publish", ['revision' => 1])->assertConflict();
        $this->postJson("$url/$id/publish", ['revision' => 2])->assertNoContent();
        $this->putJson("$url/$id", ['revision' => 3] + $this->form())->assertConflict();
        $this->actingAs(User::find(4))->getJson($url)->assertJsonCount(0, 'notices');
        $this->getJson("$url/$id/document")->assertNotFound();
        $this->actingAs(User::find(3))->getJson($url.'?feed=1')->assertJsonPath('notices.0.id', $id)->assertJsonMissingPath('notices.0.body');
        $this->get("$url/$id/document")->assertOk()->assertDownload("workforce-circular-$id.pdf");
        $this->actingAs(User::find(2))->postJson("$url/$id/archive", ['revision' => 3])->assertNoContent();
        $this->getJson("$url/$id/document")->assertNotFound();
        $this->assertDatabaseHas('audit_events', ['action' => 'notice.archive']);
    }

    public function test_central_notices_and_solomon_islands_dates(): void
    {
        $url = self::URL;
        $form = ['unit_id' => null, 'starts_on' => '2026-12-28'] + $this->form();
        $this->actingAs(User::find(2))->postJson($url, $form)->assertForbidden();
        $id = $this->actingAs(User::find(1))->postJson($url, $form)->assertCreated()->json('id');
        $this->postJson("$url/$id/publish", ['revision' => 1])->assertNoContent();
        $this->getJson($url.'?manage=1')->assertJsonPath('notices.0.status', 'scheduled');
        $this->actingAs(User::find(4))->getJson($url)->assertJsonCount(0, 'notices');
        $this->travelTo('2026-12-27 13:00:00');
        $this->getJson($url)->assertJsonCount(1, 'notices');
        $this->travelTo('2026-12-28 13:00:00');
        $this->getJson("$url/$id/document")->assertNotFound();
        $this->getJson($url)->assertJsonCount(0, 'notices');
    }
    public function test_scheduled_distribution_rechecks_audience_deduplicates_and_retries_only_failures(): void
    {
        config(['attendance.mail.driver'=>'graph','attendance.mail.sender'=>'sender@example.org',
            'attendance.mail.tenant_id'=>'tenant','attendance.mail.client_id'=>'client',
            'attendance.mail.client_secret'=>'fake','attendance.mail.test_to'=>'']);
        Http::fake(['*/token'=>Http::response(['access_token'=>'test']),
            '*/sendMail'=>Http::sequence()->push([], 429)->push([], 202)]);
        DB::statement("UPDATE users SET email = CASE id WHEN 3 THEN 'reader@example.org' WHEN 2 THEN 'team@example.org'
            WHEN 5 THEN 'TEAM@example.org' ELSE 'outside@example.org' END");
        $url = self::URL;
        $id = $this->actingAs(User::find(2))->postJson($url, ['starts_on'=>'2026-12-28'] + $this->form())->json('id');
        $this->actingAs(User::find(4))->getJson("$url/$id/distribution")->assertForbidden();
        $plan = $this->actingAs(User::find(2))->getJson("$url/$id/distribution")->assertOk()->assertJsonPath('count', 2)
            ->assertJsonMissingPath('addresses')->json();
        $data = ['revision'=>1,'email'=>true,'attach_pdf'=>true,'token'=>$plan['token']];
        $this->postJson("$url/$id/publish", ['token'=>'stale'] + $data)->assertConflict();
        $this->postJson("$url/$id/publish", $data)->assertNoContent();
        $mail = app(NoticeMail::class);
        $mail->deliver();
        Http::assertNothingSent();
        $this->travelTo('2026-12-27 13:00:00');
        DB::table('employees')->update(['department_id'=>3]);
        $mail->deliver();
        $this->assertDatabaseHas('notice_deliveries',['status'=>'cancelled','user_id'=>3]);
        $this->assertDatabaseHas('notice_deliveries',['status'=>'failed','user_id'=>2]);
        $this->postJson("$url/$id/retry", ['revision'=>2])->assertNoContent();
        $mail->deliver();
        $mail->deliver();
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMail')
            && $r['message']['toRecipients'][0]['emailAddress']['address'] === 'team@example.org'
            && str_starts_with(base64_decode($r['message']['attachments'][1]['contentBytes']), '%PDF')
            && str_contains($r['message']['body']['content'], '/announcements?notice='.$id));
        $this->assertDatabaseHas('notice_deliveries',['status'=>'sent','attempts'=>2]);
        $this->getJson($url.'?manage=1')->assertJsonCount(2,'notices.0.delivery');
    }

    public function test_preview_is_one_simulation_and_withdrawal_cancels_queue(): void
    {
        Http::fake();
        config(['attendance.mail.driver'=>'preview']);
        $url = self::URL;
        $this->actingAs(User::find(2));
        foreach ([false,true] as $archive) {
            $id = $this->postJson($url,$this->form())->json('id');
            $token = $this->getJson("$url/$id/distribution")->assertJsonPath('mode','preview')->json('token');
            $this->postJson("$url/$id/publish",['revision'=>1,'email'=>true,'token'=>$token])->assertNoContent();
            if ($archive) {
                $this->postJson("$url/$id/archive",['revision'=>2])->assertNoContent();
            }
            app(NoticeMail::class)->deliver();
            $this->assertDatabaseHas('notice_deliveries',['notice_id'=>$id,'status'=>$archive ? 'cancelled' : 'preview']);
        }
        Http::assertNothingSent();
    }
    public function test_test_mode_redirects_whole_audience_to_one_mailbox(): void
    {
        config(['attendance.mail.driver'=>'graph','attendance.mail.sender'=>'sender@example.org',
            'attendance.mail.tenant_id'=>'tenant','attendance.mail.client_id'=>'client',
            'attendance.mail.client_secret'=>'fake','attendance.mail.test_to'=>'test@example.org']);
        Http::fake(['*/token'=>Http::response(['access_token'=>'test']), '*/sendMail'=>Http::response([],202)]);
        DB::statement("UPDATE users SET email = username || '@example.org'");
        $url = self::URL;
        $id = $this->actingAs(User::find(1))->postJson($url,['unit_id'=>null,'kind'=>'announcement'] + $this->form())->json('id');
        $token = $this->getJson("$url/$id/distribution")->assertJsonPath('mode','test')->assertJsonPath('count',5)->json('token');
        $data = ['revision'=>1,'email'=>true,'token'=>$token];
        $this->postJson("$url/$id/publish",['attach_pdf'=>true]+$data)->assertUnprocessable();
        $this->postJson("$url/$id/publish",$data)->assertNoContent();
        app(NoticeMail::class)->deliver();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMail')
            && $r['message']['toRecipients'] === [['emailAddress'=>['address'=>'test@example.org']]]
            && count($r['message']['attachments']) === 1);
    }
    public function test_board_and_email_permissions_are_independent_from_publication(): void
    {
        $url = self::URL;
        $this->actingAs(User::find(2));
        $id = $this->postJson($url, $this->form())->json('id');
        DB::table('role_permissions')->where('module', 'notice_email')->delete();
        $this->actingAs(User::find(2))->getJson("$url/$id/distribution")->assertForbidden();
        $this->postJson("$url/$id/publish", ['revision'=>1,'email'=>true])->assertForbidden();
        $this->postJson("$url/$id/publish", ['revision'=>1])->assertNoContent();
        $this->postJson("$url/$id/retry", ['revision'=>2])->assertForbidden();
        DB::table('users')->where('id',3)->update(['email'=>'reader@example.org']);
        $this->assertSame(1, app(NoticeMail::class)->plan(DB::table('workforce_notices')->find($id))['count']);
        DB::table('role_permissions')->where('module','notice_board')->delete();
        $this->actingAs(User::find(3))->getJson($url)->assertForbidden();
        $this->getJson($url.'?feed=1')->assertForbidden();
        $this->getJson("$url/$id/document")->assertForbidden();
        $this->assertSame(0, app(NoticeMail::class)->plan(DB::table('workforce_notices')->find($id))['count']);
        $this->actingAs(User::find(2))->getJson($url.'?manage=1')->assertOk();
    }
}
