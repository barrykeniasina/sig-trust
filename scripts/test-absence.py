"""End-to-end test of absence and lateness reasons and the Director / PS summary.

An officer gives the reason for working days with no clock-in (here: sick, with a doctor's
report attached); a supervisor or HR accepts or rejects it, never their own and never one
they recorded. Only PNG and JPG are accepted, checked from the content; images are shrunk
to at most 1600 pixels and stored as JPEG. Accepted reasons turn "no record" days into
"explained" days in reports. Reports give hours with 2 decimal places. The one-page year
summary is available as JSON and as a one-page PDF. Lateness reasons: for one day flagged
"late" only; an accepted one marks the day "late_explained", which needs no review.

Synthetic data in "TEST Ministry of Testing": unit "TEST Absence Unit", staff SIG-ABS-001
(officer, account test-abs-officer) and SIG-ABS-002 (supervisor, account test-abs-sup).
Absence reasons and clock-ins of earlier runs for SIG-ABS-* are removed at the start, and the two are marked
as added to the system 30 days ago (test data only).
"""
import datetime
import importlib.util
import re
import struct
import subprocess
import uuid
import zlib

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
check, Portal, ENV = t.check, t.Portal, t.ENV
UNIT = 'TEST Absence Unit'
TODAY = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=11)).date()
CONTAINER = 'sig-digital-trust-attendance-api-1'


def tinker(php):
    out = subprocess.run(['docker', 'exec', '-e', 'HOME=/tmp', CONTAINER, 'php', 'artisan', 'tinker', '--execute', php],
                         capture_output=True, text=True, timeout=120)
    return out.stdout


def reset():
    """Removes absence reasons (and documents) and clock-ins of earlier runs for the synthetic staff."""
    php = ("$ids = DB::table('absence_reasons')->where('employee_id','like','SIG-ABS-%')->pluck('id')->all();"
           "if ($ids) { DB::table('absence_documents')->whereIn('absence_reason_id',$ids)->delete();"
           " DB::table('absence_reasons')->whereIn('id',$ids)->delete(); }"
           "$ev = DB::table('attendance_events')->where('employee_id','like','SIG-ABS-%')->pluck('id')->all();"
           "if ($ev) { DB::table('attendance_event_voids')->whereIn('event_id',$ev)->delete();"
           " DB::table('attendance_events')->whereIn('id',$ev)->delete(); }"
           # Added to the system 30 days ago, so the summary counts the days used here.
           "DB::table('employees')->where('employee_id','like','SIG-ABS-%')->update(['created_at'=>now('UTC')->subDays(30)->format('Y-m-d H:i:s.v')]);"
           "echo 'reset '.count($ids);")
    return 'reset' in tinker(php)


def png(width, height):
    """A plain PNG (light grey page with dark lines), large enough to need shrinking."""
    rows = b''.join(b'\x00' + (b'\x20\x20\x20' if y % 40 < 3 else b'\xf0\xf0\xf0') * width for y in range(height))

    def chunk(kind, data):
        return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data) & 0xffffffff)
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0))
            + chunk(b'IDAT', zlib.compress(rows, 9)) + chunk(b'IEND', b''))


def jpeg(width, height):
    """A JPEG made with PHP GD in the API container."""
    php = f"$i=imagecreatetruecolor({width},{height});imagefill($i,0,0,imagecolorallocate($i,250,250,245));ob_start();imagejpeg($i,null,92);echo 'B64:'.base64_encode(ob_get_clean());"
    import base64
    found = re.search(r'B64:([A-Za-z0-9+/=]+)', tinker(php))
    return base64.b64decode(found.group(1)) if found else b''


def upload(portal, path, fields, files):
    """multipart/form-data POST; files: [(name, filename, content_type, bytes)]."""
    boundary = uuid.uuid4().hex
    body = b''
    for key, value in fields.items():
        body += f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode()
    for name, filename, ctype, data in files:
        body += (f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{filename}"\r\n'
                 f'Content-Type: {ctype}\r\n\r\n').encode() + data + b'\r\n'
    body += f'--{boundary}--\r\n'.encode()
    return raw(portal, 'POST', path, body, {'Content-Type': f'multipart/form-data; boundary={boundary}', 'X-XSRF-TOKEN': portal.xsrf()})


def raw(portal, method, path, data=None, headers=None):
    import json
    import urllib.error
    import urllib.request
    request = urllib.request.Request(t.API + path, data=data, method=method,
                                     headers={'Accept': 'application/json', 'User-Agent': 'sig-dev-checks/1.0', **(headers or {})})
    try:
        with portal.opener.open(request, timeout=90) as response:
            status, content, ctype = response.status, response.read(), response.headers.get('Content-Type', '')
    except urllib.error.HTTPError as exc:
        status, content, ctype = exc.code, exc.read(), exc.headers.get('Content-Type', '')
    if 'json' in ctype:
        return status, json.loads(content or b'null'), ctype
    return status, content, ctype


def day_rows(portal, employee_id, start, end):
    status, body = portal.call('GET', f'/reports/attendance?from={start}&to={end}&employee_id={employee_id}')
    return {d['date']: d for d in body.get('days', [])} if status == 200 else {}


def main():
    admin = Portal('admin', ENV['ATTENDANCE_ADMIN_PASSWORD'])
    hr = t.test_hr(admin)
    ministry = t.test_ministry(admin)
    unit = t.ensure_unit_as(hr, UNIT, {'kind': 'division', 'parent_id': ministry, 'province': None})
    status, body = hr.call('GET', '/people')
    known = {e['employee_id'] for e in body.get('employees', [])}
    for number, name in [('SIG-ABS-001', 'Test Absent Officer'), ('SIG-ABS-002', 'Test Absence Supervisor')]:
        if number not in known:
            status, out = hr.call('POST', '/people', {'employee_id': number, 'display_name': name, 'department_id': unit, 'email': f'{number.lower()}@test.invalid'})
            check(f'{number} created', status == 201, f'{status} {out}')
        else:
            hr.call('PUT', f'/people/{number}/placement', {'unit_id': unit, 'supervisor_id': None})
    sup = t.ensure_account(admin, 'test-abs-sup', {'display_name': 'Test Absence Supervisor', 'role': 'supervisor', 'department_id': unit, 'employee_id': 'SIG-ABS-002'})
    officer = t.ensure_account(admin, 'test-abs-officer', {'display_name': 'Test Absent Officer', 'role': 'officer', 'department_id': None, 'employee_id': 'SIG-ABS-001'})
    hr1 = Portal('hr1', ENV['ATTENDANCE_DEMO_PASSWORD'])
    check('reset: earlier absence reasons of the test staff removed', reset())

    # Working days with no record in the last two weeks (the officer never clocks in).
    start = TODAY - datetime.timedelta(days=14)
    end = TODAY - datetime.timedelta(days=1)
    rows = day_rows(sup, 'SIG-ABS-001', start, end)
    empty = sorted(d for d, r in rows.items() if r['status'] == 'no_record')
    check('the officer has at least four working days with no record', len(empty) >= 4, sorted(rows))
    d1, d2, d3, dl = empty[-1], empty[-2], empty[-3], empty[0]

    # Permissions
    status, body = officer.call('GET', '/me')
    perms = body.get('user', {}).get('permissions', {})
    check('an officer has no Absence reasons module (own reasons via self-service)', 'absence' not in perms, perms)
    status, body = sup.call('GET', '/me')
    check('a supervisor may record, see and decide absence reasons', sorted(body.get('user', {}).get('permissions', {}).get('absence', [])) == ['create', 'read', 'update'],
          body.get('user', {}).get('permissions'))
    status, body = officer.call('GET', '/absence-reasons')
    check('the officer lists their reasons (empty) and the kinds', status == 200 and body['reasons'] == [] and any(k['code'] == 'sick_certificate' and k['needs_document'] for k in body['kinds']), f'{status} {body}')

    # Validation
    sick = {'start_date': d1, 'end_date': d1, 'reason': 'sick_certificate', 'note': 'TEST flu, clinic visit'}
    status, out, _ = upload(officer, '/absence-reasons', sick, [])
    check("sick with a doctor's report needs a document (422)", status == 422 and 'documents' in out.get('errors', {}), f'{status} {out}')
    status, out, _ = upload(officer, '/absence-reasons', sick, [('documents[]', 'report.gif', 'image/gif', b'GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x00\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;')])
    check('a GIF is refused (422: only PNG and JPG)', status == 422 and 'PNG and JPG' in str(out.get('errors', {})), f'{status} {out}')
    status, out, _ = upload(officer, '/absence-reasons', sick, [('documents[]', 'report.jpg', 'image/jpeg', b'%PDF-1.4 not an image')])
    check('a file named .jpg that is not an image is refused (422)', status == 422, f'{status} {out}')
    status, out, _ = upload(officer, '/absence-reasons', {**sick, 'start_date': TODAY.isoformat(), 'end_date': (TODAY + datetime.timedelta(days=2)).isoformat()},
                            [('documents[]', 'r.png', 'image/png', png(50, 50))])
    check('future days are refused (422: that is leave)', status == 422 and 'end_date' in out.get('errors', {}), f'{status} {out}')

    # The officer gives a reason with a large PNG and a JPEG
    big_png, big_jpeg = png(3000, 2000), jpeg(2400, 1800)
    check('test images made', len(big_png) > 1000 and big_jpeg[:2] == b'\xff\xd8', len(big_jpeg))
    status, out, _ = upload(officer, '/absence-reasons', sick, [('documents[]', 'doctor-report.png', 'image/png', big_png),
                                                                ('documents[]', 'page-2.jpg', 'image/jpeg', big_jpeg)])
    check("the officer gives a reason with the doctor's report (2 pages)", status == 201, f'{status} {out}')
    reason_id = out.get('id') if isinstance(out, dict) else None
    status, out, _ = upload(officer, '/absence-reasons', sick, [('documents[]', 'again.png', 'image/png', png(40, 40))])
    check('a second reason for the same day is refused (409)', status == 409 and out.get('error') == 'ABSENCE_OVERLAP', f'{status} {out}')

    status, body = sup.call('GET', '/absence-reasons?status=pending')
    mine = next((r for r in body.get('reasons', []) if r['id'] == reason_id), None)
    check('the supervisor sees the reason, waiting, and may decide', mine and mine['status'] == 'pending' and mine['can_decide'], mine)
    docs = (mine or {}).get('documents', [])
    check('both pages were shrunk to at most 1600 pixels', len(docs) == 2 and all(max(d['width'], d['height']) <= 1600 for d in docs)
          and docs[0]['width'] == 1600 and docs[0]['height'] == 1067, docs)
    status, content, ctype = raw(sup, 'GET', f'/absence-reasons/{reason_id}/documents/{docs[0]["id"]}') if docs else (0, b'', '')
    check('the supervisor opens page 1: a JPEG (PNG converted)', status == 200 and ctype.startswith('image/jpeg') and content[:2] == b'\xff\xd8'
          and len(content) < 400 * 1024, f'{status} {ctype} {len(content)}')
    status, out, _ = raw(hr1, 'GET', f'/absence-reasons/{reason_id}/documents/{docs[0]["id"]}') if docs else (0, None, '')
    check('HR of another ministry cannot open it (404)', status == 404, status)
    status, body = hr1.call('GET', '/absence-reasons?status=all')
    check('… nor list it', not any(r['id'] == reason_id for r in body.get('reasons', [])), status)
    status, out = officer.call('POST', f'/absence-reasons/{reason_id}/decision', {'decision': 'accept'})
    check('the officer cannot accept their own reason (403)', status == 403, f'{status} {out}')
    row = day_rows(sup, 'SIG-ABS-001', d1, d1).get(d1, {})
    check('before the decision: still "no record", reason waiting', row.get('status') == 'no_record' and (row.get('absence') or {}).get('status') == 'pending', row)

    status, out = sup.call('POST', f'/absence-reasons/{reason_id}/decision', {'decision': 'accept'})
    check('the supervisor accepts it', status == 200 and out.get('status') == 'accepted', f'{status} {out}')
    status, out = sup.call('POST', f'/absence-reasons/{reason_id}/decision', {'decision': 'reject', 'note': 'x'})
    check('a decided reason cannot be decided again (409)', status == 409, f'{status} {out}')
    row = day_rows(sup, 'SIG-ABS-001', d1, d1).get(d1, {})
    check('after: the day is an explained absence', row.get('status') == 'explained' and row['absence']['reason'] == 'sick_certificate', row)
    status, body = sup.call('GET', f'/reports/attendance?from={start}&to={end}&employee_id=SIG-ABS-001')
    check('report totals count explained absences', body.get('totals', {}).get('explained') == 1, body.get('totals'))
    status, out, _ = upload(officer, f'/absence-reasons/{reason_id}/documents', {}, [('documents[]', 'p3.png', 'image/png', png(60, 60))])
    check('no pages can be added once decided (409)', status == 409, f'{status} {out}')

    # The supervisor records one for the officer; they may not accept it themselves; HR rejects it
    status, out, _ = upload(sup, '/absence-reasons', {'employee_id': 'SIG-ABS-001', 'start_date': d2, 'end_date': d2, 'reason': 'family'}, [])
    check('the supervisor records a reason for the officer', status == 201, f'{status} {out}')
    family_id = out.get('id') if isinstance(out, dict) else None
    status, out = sup.call('POST', f'/absence-reasons/{family_id}/decision', {'decision': 'accept'})
    check('… and cannot accept a reason they recorded (403)', status == 403, f'{status} {out}')
    status, out = hr.call('POST', f'/absence-reasons/{family_id}/decision', {'decision': 'reject'})
    check('rejecting needs a note (422)', status == 422, f'{status} {out}')
    status, out = hr.call('POST', f'/absence-reasons/{family_id}/decision', {'decision': 'reject', 'note': 'TEST no confirmation received'})
    check('HR of the ministry rejects it', status == 200 and out.get('status') == 'rejected', f'{status} {out}')
    row = day_rows(sup, 'SIG-ABS-001', d2, d2).get(d2, {})
    check('a rejected reason leaves the day unexplained', row.get('status') == 'no_record' and not row.get('absence'), row)
    status, out, _ = upload(sup, '/absence-reasons', {'employee_id': 'SIG-ABS-002', 'start_date': d2, 'end_date': d2, 'reason': 'other'}, [])
    check('a supervisor records their own absence only as themselves (own reason allowed)', status == 201, f'{status} {out}')
    status, out, _ = upload(hr1, '/absence-reasons', {'employee_id': 'SIG-ABS-001', 'start_date': d3, 'end_date': d3, 'reason': 'other'}, [])
    check('HR of another ministry cannot record one (403)', status == 403, f'{status} {out}')

    # Withdraw, then give the reason again
    status, out, _ = upload(officer, '/absence-reasons', {'start_date': d3, 'end_date': d3, 'reason': 'transport_weather', 'note': 'TEST no boat'}, [])
    check('the officer gives another reason', status == 201, f'{status} {out}')
    other_id = out.get('id') if isinstance(out, dict) else None
    status, out, _ = upload(officer, f'/absence-reasons/{other_id}/documents', {}, [('documents[]', 'notice.png', 'image/png', png(800, 600))])
    check('… adds a page while it waits', status == 201 and out.get('documents') == 1, f'{status} {out}')
    status, out = officer.call('POST', f'/absence-reasons/{other_id}/withdraw')
    check('… and withdraws it', status == 200 and out.get('status') == 'withdrawn', f'{status} {out}')
    status, out, _ = upload(officer, '/absence-reasons', {'start_date': d3, 'end_date': d3, 'reason': 'transport_weather'}, [])
    check('after withdrawing, the same day can be given again', status == 201, f'{status} {out}')

    # Lateness: the supervisor records a late clock-in (09:30) for the officer
    status, ref = sup.call('GET', '/reference')
    site = ref['sites'][0]['id']
    for kind, time in (('IN', '09:30'), ('OUT', '16:45')):
        status, out = sup.call('POST', '/manual-events', {'employee_id': 'SIG-ABS-001', 'event_type': kind, 'occurred_at': f'{dl}T{time}',
                                                         'site_id': site, 'reason': 'TEST paper sign-in sheet'})
        check(f'manual {kind} {time} recorded on {dl}', status == 201, f'{status} {out}')
    row = day_rows(sup, 'SIG-ABS-001', dl, dl).get(dl, {})
    check('the late day needs review', row.get('status') == 'exception' and 'late' in row.get('flags', []), row)
    status, out, _ = upload(officer, '/absence-reasons', {'kind': 'late', 'start_date': d2, 'reason': 'transport_weather'}, [])
    check('a lateness reason for a day with no late arrival is refused (422)', status == 422 and 'start_date' in out.get('errors', {}), f'{status} {out}')
    status, out, _ = upload(officer, '/absence-reasons', {'kind': 'late', 'start_date': dl, 'reason': 'sick_certificate'}, [])
    check('absence-only reasons are refused for lateness (422)', status == 422 and 'reason' in out.get('errors', {}), f'{status} {out}')
    status, out, _ = upload(officer, '/absence-reasons', {'kind': 'late', 'start_date': dl, 'end_date': d1, 'reason': 'transport_weather', 'note': 'TEST boat delayed'}, [])
    check('the officer gives a lateness reason (one day, whatever end date is sent)', status == 201, f'{status} {out}')
    late_id = out.get('id') if isinstance(out, dict) else None
    status, out, _ = upload(officer, '/absence-reasons', {'kind': 'late', 'start_date': dl, 'reason': 'other'}, [])
    check('a second lateness reason for the same day is refused (409)', status == 409, f'{status} {out}')
    status, body = sup.call('GET', '/absence-reasons?status=pending&kind=late')
    found = next((r for r in body.get('reasons', []) if r['id'] == late_id), {})
    check('the supervisor sees it as a lateness reason for one day', found.get('kind') == 'late' and found.get('start_date') == found.get('end_date') == dl
          and found.get('can_decide'), found)
    row = day_rows(sup, 'SIG-ABS-001', dl, dl).get(dl, {})
    check('while waiting: still needs review, reason shown', row.get('status') == 'exception' and (row.get('late_reason') or {}).get('status') == 'pending', row)
    status, out = sup.call('POST', f'/absence-reasons/{late_id}/decision', {'decision': 'accept'})
    check('the supervisor accepts the lateness reason', status == 200 and out.get('status') == 'accepted', f'{status} {out}')
    row = day_rows(sup, 'SIG-ABS-001', dl, dl).get(dl, {})
    check('after: the day is recorded, late with an accepted reason', row.get('status') == 'recorded' and 'late_explained' in row.get('flags', [])
          and 'late' not in row.get('flags', []) and row['late_reason']['label'].startswith('Transport'), row)
    status, body = sup.call('GET', f'/reports/attendance?from={dl}&to={dl}&employee_id=SIG-ABS-001')
    check('report totals count late arrivals with an accepted reason', body.get('totals', {}).get('late_explained') == 1, body.get('totals'))

    # CSV: hours with 2 decimal places, absence reason column
    status, content, ctype = raw(sup, 'GET', f'/reports/attendance.csv?from={start}&to={end}&employee_id=SIG-ABS-001')
    text = content.decode() if isinstance(content, bytes) else ''
    header = text.splitlines()[0] if text else ''
    check('CSV gives worked and scheduled hours, and the absence reason', 'worked_hours' in header and 'scheduled_hours' in header and 'absence_reason' in header, header)
    check('CSV hours have 2 decimal places', bool(re.search(r',0\.00,\d+\.\d\d,', text)) and "doctor's report (accepted)" in text, text[:400])
    check('CSV also gives hours and minutes (7h 30m)', header.endswith(',worked,scheduled') and bool(re.search(r',"0h 00m","\d+h \d\dm"\r?$', text, re.M)), text[:400])

    # Summary for the Director / PS
    year = TODAY.year
    status, s = sup.call('GET', f'/reports/summary?year={year}')
    totals = s.get('totals', {}) if isinstance(s, dict) else {}
    check('the supervisor gets the year summary', status == 200 and s.get('year') == year and totals.get('explained', 0) >= 1, f'{status} {totals}')
    rates = [totals.get('attendance_rate'), totals.get('unexplained_rate'), totals.get('hours_rate')] + [m['rate'] for m in s.get('months', [])]
    check('rates and hours have at most 2 decimal places', all(r is None or round(r, 2) == r for r in rates) and round(totals.get('worked_hours', 0), 2) == totals.get('worked_hours'), rates)
    check('the summary lists staff with unexplained absent days', any(p['employee_id'] == 'SIG-ABS-001' for p in s.get('people', [])), s.get('people'))
    check('the summary counts late arrivals with an accepted reason', totals.get('late_explained', 0) >= 1 and totals.get('late', 0) >= totals.get('late_explained', 0), totals)
    check('the summary counts explained absences by reason', any(r['reason'] == 'sick_certificate' for r in s.get('explained_by_reason', [])), s.get('explained_by_reason'))
    status, content, ctype = raw(sup, 'GET', f'/reports/summary.pdf?year={year}')
    pages = len(re.findall(rb'/Type\s*/Page[^s]', content)) if isinstance(content, bytes) else 0
    check('the summary downloads as a PDF', status == 200 and ctype.startswith('application/pdf') and content[:5] == b'%PDF-', f'{status} {ctype}')
    check('… of exactly one page', pages == 1, pages)
    status, content, ctype = raw(admin, 'GET', f'/reports/summary.pdf?year={year}&department_id={ministry}')
    pages = len(re.findall(rb'/Type\s*/Page[^s]', content)) if isinstance(content, bytes) else 0
    check('the Administrator gets the PDF for the whole test ministry (one page)', status == 200 and pages == 1, f'{status} {pages}')
    status, _ = officer.call('GET', f'/reports/summary?year={year}')
    check('an officer cannot get the summary (403)', status == 403, status)
    status, out = sup.call('GET', f'/reports/summary?year={year + 1}')
    check('a future year is refused (422)', status == 422, f'{status} {out}')

    # Audit
    status, body = admin.call('GET', '/audit?action=absence.accepted')
    check('the audit trail records the decision', any(e.get('object') == f'absence:{reason_id}' for e in body.get('events', [])), status)
    status, body = admin.call('GET', '/audit?action=absence.document_viewed')
    check('… and who opened the document', any(e.get('object') == f'absence:{reason_id}' for e in body.get('events', [])), status)

    print(f'\n{"All checks passed" if not t.failures else f"{len(t.failures)} check(s) failed"}')
    raise SystemExit(1 if t.failures else 0)


if __name__ == '__main__':
    main()
