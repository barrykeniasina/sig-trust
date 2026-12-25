"""Test of approved leave in Outlook calendars (Microsoft Graph), against a fake Microsoft.

When a leave record is created (leave approved, or recorded by HR), SIG Workforce adds an all-day,
private, Out of office event to the person's own Outlook calendar; when the leave is
cancelled the event is removed. Only Microsoft 365 mailboxes on the allowed domains are used.
Failures are kept on the record and retried by `php artisan attendance:outlook-sync`.
Nothing leaves the machine: Laravel's HTTP fake stands in for Microsoft.

Uses the synthetic staff of test-absence.py (SIG-ABS-001 with account test-abs-officer).
"""
import importlib.util
import re

import siglib

spec = importlib.util.spec_from_file_location('absence_test', siglib.ROOT / 'scripts/test-absence.py')
ab = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ab)
check = ab.t.check

PHP = r"""
use Illuminate\Support\Facades\Http; use App\Models\LeaveRecord; use App\Services\Microsoft\GraphApp;
$u = App\Models\User::where('username','test-abs-officer')->first();
$u->forceFill(['email'=>'test-abs-officer@test.invalid','entra_object_id'=>null])->save();
$type = App\Models\LeaveType::where('code','annual')->first() ?? App\Models\LeaveType::first();
$base = ['employee_id'=>'SIG-ABS-001','category'=>$type->code,'leave_type_id'=>$type->id,'days'=>2,'approval_reference'=>'TEST outlook','created_by'=>$u->id];
$events = []; $fail = false;
Http::fake(function ($r) use (&$events, &$fail) {
  if (str_contains($r->url(), '/oauth2/v2.0/token')) return Http::response(['access_token'=>'fake-token'], 200);
  if ($r->method()==='POST' && str_contains($r->url(), '/events')) { if ($fail) return Http::response(['error'=>['code'=>'ServiceUnavailable']], 503); $events[] = $r; return Http::response(['id'=>'EV-'.count($events)], 201); }
  if ($r->method()==='DELETE') { $events[] = $r; return Http::response(null, 204); }
  return Http::response(null, 404);
});
GraphApp::forgetToken();
// Off: nothing happens
config(['attendance.calendar.driver'=>'off']);
$off = LeaveRecord::create($base + ['start_date'=>'2027-02-01','end_date'=>'2027-02-02']);
echo 'OFF '.count(Http::recorded()).' '.json_encode($off->fresh()->outlook_status).PHP_EOL;
config(['attendance.calendar.driver'=>'graph','attendance.calendar.domains'=>['test.invalid'],
  'attendance.mail.tenant_id'=>'tenant-1','attendance.mail.client_id'=>'client-1','attendance.mail.client_secret'=>'not-a-secret',
  'attendance.mail.authority'=>'https://login.microsoftonline.com','attendance.mail.graph_url'=>'https://graph.microsoft.com/v1.0']);
// Approved leave -> event
$r = LeaveRecord::create($base + ['start_date'=>'2027-03-01','end_date'=>'2027-03-03']);
$r = $r->fresh(); $e = $events[0] ?? null;
echo 'STATUS '.$r->outlook_status.' '.$r->outlook_event_id.' '.$r->outlook_mailbox.PHP_EOL;
echo 'URL '.($e ? $e->url() : '').PHP_EOL;
echo 'BODY '.json_encode($e ? ['allday'=>$e['isAllDay'],'showAs'=>$e['showAs'],'sens'=>$e['sensitivity'],'start'=>$e['start'],'end'=>$e['end'],'subject'=>$e['subject'],'tx'=>$e['transactionId']] : null).PHP_EOL;
// Cancelled -> removed
$r->fill(['cancelled_by'=>$u->id,'cancelled_at'=>now()])->save();
$d = end($events);
echo 'CANCEL '.$r->fresh()->outlook_status.' '.$d->method().' '.$d->url().PHP_EOL;
// Not on an allowed domain -> skipped, nothing sent
config(['attendance.calendar.domains'=>['sig.gov.sb']]); $before = count($events);
$s = LeaveRecord::create($base + ['start_date'=>'2027-04-05','end_date'=>'2027-04-05']);
echo 'SKIP '.$s->fresh()->outlook_status.' '.(count($events)-$before).PHP_EOL;
// Microsoft unavailable -> failed, then the sync command retries
config(['attendance.calendar.domains'=>['test.invalid']]); $fail = true;
$f = LeaveRecord::create($base + ['start_date'=>'2027-05-10','end_date'=>'2027-05-11']);
echo 'FAIL '.$f->fresh()->outlook_status.' '.$f->fresh()->outlook_error.PHP_EOL;
$fail = false;
Artisan::call('attendance:outlook-sync', ['--employee'=>'SIG-ABS-001']);
echo 'RETRY '.$f->fresh()->outlook_status.' '.$s->fresh()->outlook_status.' | '.trim(Artisan::output()).PHP_EOL;
LeaveRecord::whereIn('id', [$off->id, $r->id, $s->id, $f->id])->delete();
GraphApp::forgetToken();
"""


def main():
    out = ab.tinker(PHP)
    got = {}
    for line in out.splitlines():
        key, _, rest = line.partition(' ')
        if key in ('OFF', 'STATUS', 'URL', 'BODY', 'CANCEL', 'SKIP', 'FAIL', 'RETRY'):
            got[key] = rest
    check('calendar off: nothing is sent to Microsoft', got.get('OFF') == '0 null', got.get('OFF', out[-500:]))
    status = got.get('STATUS', '').split(' ')
    check('approved leave: an event is created in the Outlook calendar', status[:2] == ['created', 'EV-1'], got.get('STATUS', out[-500:]))
    check("… in the person's own mailbox", got.get('URL', '').endswith('/users/test-abs-officer%40test.invalid/events'), got.get('URL'))
    body = got.get('BODY', '')
    check('… all day, shown as Out of office, private', '"allday":true' in body and '"showAs":"oof"' in body and '"sens":"private"' in body, body)
    check('… covering the leave days (end is the morning after the last day), Solomon Islands time',
          '"dateTime":"2027-03-01T00:00:00"' in body and '"dateTime":"2027-03-04T00:00:00"' in body and 'Central Pacific Standard Time' in body, body)
    check('… with a fixed transaction id, so a retry never makes a duplicate', re.search(r'"tx":"sigtime-leave-\d+"', body) is not None, body)
    check('cancelled leave: the event is removed from Outlook', bool(re.match(r'removed DELETE https://graph\.microsoft\.com/v1\.0/users/test-abs-officer%40test\.invalid/events/EV-1$', got.get('CANCEL', ''))), got.get('CANCEL'))
    check('no Microsoft 365 mailbox on an allowed domain: skipped, nothing sent', got.get('SKIP') == 'skipped 0', got.get('SKIP'))
    check('Microsoft unavailable: marked failed, with the reason', (got.get('FAIL') or '').startswith('failed Graph HTTP 503'), got.get('FAIL'))
    check('the sync command retries failed and skipped leave once a mailbox can be used (both created)', (got.get('RETRY') or '').startswith('created created'), got.get('RETRY'))

    print(f'\n{"All checks passed" if not ab.t.failures else f"{len(ab.t.failures)} check(s) failed"}')
    raise SystemExit(1 if ab.t.failures else 0)


if __name__ == '__main__':
    main()
