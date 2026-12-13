"""End-to-end test of bell notifications for submissions and approvals.

When something is submitted, whoever may decide it (permission + the person in their scope,
never the person who sent it) gets a notification; when it is decided, the person it is
about (and whoever sent it) gets one. Covered here: absence reasons, correction requests,
leave requests (supervisor step, then HR), stand-ins; marking read; nobody outside the
ministry is told. Email copies via Microsoft Graph are checked with Laravel's HTTP fake (no
mail leaves the machine): token request, sendMail call, address, no repeat for folded
notices, nothing sent when email is off.

Uses the synthetic staff of test-absence.py (run that first; its reset is reused) and the
test HR officer of "TEST Ministry of Testing".
"""
import datetime
import importlib.util

import siglib

spec = importlib.util.spec_from_file_location('absence_test', siglib.ROOT / 'scripts/test-absence.py')
ab = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ab)
t = ab.t
check, Portal, ENV = t.check, t.Portal, t.ENV
TODAY = ab.TODAY


def bell(portal):
    status, body = portal.call('GET', '/notifications')
    return body if status == 200 else {'unread': -1, 'notifications': []}


def unread(portal, kind, text=''):
    return [n for n in bell(portal)['notifications'] if not n['read'] and n['kind'] == kind and text in n['title'] + (n['body'] or '')]


def main():
    admin = Portal('admin', ENV['ATTENDANCE_ADMIN_PASSWORD'])
    hr = t.test_hr(admin)
    sup = Portal('test-abs-sup', t.DEMO_PASSWORD)
    officer = Portal('test-abs-officer', t.DEMO_PASSWORD)
    hr1 = Portal('hr1', ENV['ATTENDANCE_DEMO_PASSWORD'])
    check('test accounts sign in (run test-absence.py first)', sup.status == 200 and officer.status == 200, f'{sup.status} {officer.status}')
    check('reset: earlier absence reasons and clock-ins removed', ab.reset())
    status, body = hr.call('GET', '/leave-requests?status=all')
    for r in body.get('requests', []):
        if r.get('employee_id') == 'SIG-ABS-001' and r.get('status') in ('pending_supervisor', 'pending_hr', 'approved'):
            hr.call('POST', f'/leave-requests/{r["id"]}/cancel', {'note': 'test reset'})
    for p in (admin, hr, sup, officer, hr1):
        p.call('POST', '/notifications/read-all')
    check('the bell starts with nothing unread', bell(sup)['unread'] == 0 and bell(officer)['unread'] == 0, (bell(sup)['unread'], bell(officer)['unread']))

    # Absence reason: submitted -> supervisor and HR; accepted -> officer
    rows = ab.day_rows(sup, 'SIG-ABS-001', TODAY - datetime.timedelta(days=14), TODAY - datetime.timedelta(days=1))
    day = max(d for d, r in rows.items() if r['status'] == 'no_record')
    status, out, _ = ab.upload(officer, '/absence-reasons', {'start_date': day, 'end_date': day, 'reason': 'family', 'note': 'TEST bell'}, [])
    check('the officer gives an absence reason', status == 201, f'{status} {out}')
    reason_id = out.get('id') if isinstance(out, dict) else None
    got = unread(sup, 'absence.submitted', 'Test Absent Officer')
    check('the supervisor is told it waits for them', len(got) == 1 and got[0]['link'] == '/absence' and 'Family' in (got[0]['body'] or ''), bell(sup))
    check('HR of the ministry is told too', len(unread(hr, 'absence.submitted', 'Test Absent Officer')) == 1, bell(hr)['notifications'][:2])
    check('the officer is not told about their own submission', not unread(officer, 'absence.submitted'), bell(officer)['notifications'][:2])
    check('HR of another ministry is not told', not unread(hr1, 'absence.submitted', 'Test Absent Officer'), bell(hr1)['notifications'][:2])
    status, out = sup.call('POST', f'/absence-reasons/{reason_id}/decision', {'decision': 'accept'})
    check('the supervisor accepts it', status == 200, f'{status} {out}')
    got = unread(officer, 'absence.accepted')
    check('the officer is told it was accepted, and by whom', len(got) == 1 and 'Test Absence Supervisor' in got[0]['title'], bell(officer)['notifications'][:2])
    check('the decider is not told about their own decision', not unread(sup, 'absence.accepted'), bell(sup)['notifications'][:2])

    # Correction request: requested -> supervisor; rejected -> officer
    status, out = officer.call('POST', '/corrections', {'kind': 'add', 'proposed_event_type': 'IN', 'proposed_occurred_at': f'{day}T08:05', 'reason': 'TEST forgot to clock in'})
    check('the officer requests a correction', status == 201, f'{status} {out}')
    correction_id = (out or {}).get('id')
    check('the supervisor is told', len(unread(sup, 'correction.requested', 'Test Absent Officer')) == 1, bell(sup)['notifications'][:2])
    status, out = sup.call('POST', f'/corrections/{correction_id}/decision', {'decision': 'reject', 'note': 'TEST no evidence'})
    got = unread(officer, 'correction.rejected')
    check('the officer is told it was rejected, with the note', status == 200 and len(got) == 1 and 'TEST no evidence' in (got[0]['body'] or ''), bell(officer)['notifications'][:2])

    # Leave: request -> supervisor; supervisor approves -> HR (if the type needs HR) and the officer
    status, types = hr.call('GET', '/leave/types')
    unpaid = next((x for x in types.get('types', []) if not x['tracks_balance'] and x['active'] and x['hr_approval']), None)
    start = TODAY + datetime.timedelta(days=50)
    start += datetime.timedelta(days=(7 - start.weekday()) % 7)
    status, out = officer.call('POST', '/me/leave-requests', {'leave_type_id': unpaid['id'] if unpaid else 0, 'start_date': start.isoformat(),
                                                              'end_date': (start + datetime.timedelta(days=1)).isoformat(), 'reason': 'TEST bell'})
    check('the officer asks for leave (needs supervisor, then HR)', status == 201 and out.get('status') == 'pending_supervisor', f'{status} {out}')
    leave_id = (out or {}).get('id')
    check('the supervisor is told it waits for them', len(unread(sup, 'leave.pending_supervisor', 'Test Absent Officer')) == 1, bell(sup)['notifications'][:2])
    check('HR is not told yet (supervisor step first)', not unread(hr, 'leave.pending_hr', 'Test Absent Officer'), bell(hr)['notifications'][:2])
    status, out = sup.call('POST', f'/leave-requests/{leave_id}/decision', {'decision': 'approve'})
    check('the supervisor approves', status == 200 and out.get('status') == 'pending_hr', f'{status} {out}')
    check('now HR is told it waits for the HR decision', len(unread(hr, 'leave.pending_hr', 'Test Absent Officer')) == 1, bell(hr)['notifications'][:2])
    got = unread(officer, 'leave.pending_hr')
    check('the officer is told: approved by the supervisor, waiting for HR', len(got) == 1 and 'waiting for HR' in got[0]['title'], bell(officer)['notifications'][:2])
    status, out = hr.call('POST', f'/leave-requests/{leave_id}/decision', {'decision': 'approve'})
    got = unread(officer, 'leave.approved')
    check('after HR approves, the officer is told it is approved', status == 200 and len(got) == 1 and got[0]['link'] == '/my-leave', f'{status} {out}')
    status, out = hr.call('POST', f'/leave-requests/{leave_id}/cancel', {'note': 'TEST clean-up'})
    check('when HR cancels approved leave, the officer is told', status == 200 and len(unread(officer, 'leave.cancelled')) == 1, f'{status} {out}')

    # Marking read
    before = bell(officer)
    first = before['notifications'][0]
    officer.call('POST', f'/notifications/{first["id"]}/read')
    after = bell(officer)
    check('opening one marks it read', after['unread'] == before['unread'] - 1, (before['unread'], after['unread']))
    status, _ = sup.call('POST', f'/notifications/{first["id"]}/read')
    check("nobody can mark someone else's notification", bell(officer)['unread'] == after['unread'], status)
    officer.call('POST', '/notifications/read-all')
    check('mark all as read', bell(officer)['unread'] == 0, bell(officer)['unread'])
    status, _ = Portal(None, None).call('GET', '/notifications')
    check('signed out: no notifications (401)', status == 401, status)

    # Email copies (Microsoft Graph sendMail), against a fake Microsoft
    php = r"""
use Illuminate\Support\Facades\Http; use Illuminate\Support\Facades\Cache; use App\Models\Notification;
$u = App\Models\User::where('username','test-abs-sup')->first(); $u->forceFill(['email'=>'test-abs-sup@test.invalid'])->save();
$n = app(App\Services\Notifications\Notifier::class);
Http::fake(['login.microsoftonline.com/*'=>Http::response(['access_token'=>'fake-token'],200),'graph.microsoft.com/*'=>Http::response(null,202)]);
config(['attendance.mail.driver'=>'off']); $n->send([$u],'test.mail','TEST off','x','/absence');
echo 'OFF '.count(Http::recorded()).PHP_EOL;
config(['attendance.mail.driver'=>'graph','attendance.mail.sender'=>'attendance@test.invalid','attendance.mail.tenant_id'=>'tenant-1',
  'attendance.mail.client_id'=>'client-1','attendance.mail.client_secret'=>'not-a-secret','attendance.mail.authority'=>'https://login.microsoftonline.com',
  'attendance.mail.graph_url'=>'https://graph.microsoft.com/v1.0']);
Cache::forget(App\Services\Microsoft\GraphApp::TOKEN_CACHE);
$n->send([$u],'test.mail','TEST waiting for you','Family · Mon 7 Dec','/absence');
$n->send([$u],'test.group','TEST photo checks','one','/corrections','test-group');
$n->send([$u],'test.group','TEST photo checks','two','/corrections','test-group');
$calls = collect(Http::recorded())->map(fn($p)=>$p[0]);
$mails = $calls->filter(fn($r)=>str_contains($r->url(),'/sendMail'))->values();
echo 'TOKEN '.($calls->contains(fn($r)=>str_contains($r->url(),'/tenant-1/oauth2/v2.0/token') && $r['grant_type']==='client_credentials') ? 'yes':'no').PHP_EOL;
echo 'MAILS '.$mails->count().PHP_EOL;
$m = $mails->first();
echo 'URL '.($m && str_ends_with($m->url(),'/users/attendance%40test.invalid/sendMail') ? 'yes':'no').PHP_EOL;
echo 'AUTH '.($m && $m->hasHeader('Authorization','Bearer fake-token') ? 'yes':'no').PHP_EOL;
echo 'TO '.($m ? $m['message']['toRecipients'][0]['emailAddress']['address'] : '').PHP_EOL;
echo 'LINK '.($m && str_contains($m['message']['body']['content'],'https://trust-attendance.support-si.quest/attendance/absence') ? 'yes':'no').PHP_EOL;
echo 'STAMPED '.Notification::where('user_id',$u->id)->where('kind','test.mail')->whereNotNull('emailed_at')->count().PHP_EOL;
Notification::where('user_id',$u->id)->where('kind','like','test.%')->delete(); Cache::forget(App\Services\Microsoft\GraphApp::TOKEN_CACHE);
"""
    out = ab.tinker(php)
    got = dict(line.split(' ', 1) for line in out.splitlines() if line.split(' ', 1)[0] in ('OFF', 'TOKEN', 'MAILS', 'URL', 'AUTH', 'TO', 'LINK', 'STAMPED'))
    check('email off: nothing is sent', got.get('OFF') == '0', out[-400:])
    check('email on: the app gets a Microsoft token (client credentials)', got.get('TOKEN') == 'yes', got)
    check('… and sends with Graph sendMail from the sender mailbox, with that token', got.get('URL') == 'yes' and got.get('AUTH') == 'yes', got)
    check("… to the user's address, with a link to the page", got.get('TO') == 'test-abs-sup@test.invalid' and got.get('LINK') == 'yes', got)
    check('folded repeats are not emailed again (2 emails for 3 notices)', got.get('MAILS') == '2', got)
    check('the notification records when it was emailed', got.get('STAMPED') == '1', got)

    print(f'\n{"All checks passed" if not t.failures else f"{len(t.failures)} check(s) failed"}')
    raise SystemExit(1 if t.failures else 0)


if __name__ == '__main__':
    main()
