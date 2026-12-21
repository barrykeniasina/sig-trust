#!/usr/bin/env python3
"""End-to-end test of clocking in with a printed QR card (kiosk tablet app API).

Sets up an employee the way HR would (record, photo, printed card), then plays the
tablet: sends card clock-ins with photos to /card-clock-ins, including resends, duplicates,
clock-ins recorded offline, a wrong tablet clock, a cancelled card and forged cards.
Also runs the tablet app's offline card check (apps/kiosk-app) against these cards.
Finally a reviewer works through the photo checks: a rejected clock-in stops counting;
reopened, it counts again and a different reviewer decides it.

Uses a synthetic employee SIG-CARD-<random> (source "manual") that stays in the
development database.
"""
import base64
import datetime
import importlib.util
import json
import secrets
import subprocess
import sys
import uuid

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
spec = importlib.util.spec_from_file_location('identity_test', siglib.ROOT / 'scripts/test-identity.py')
ident = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ident)
check, http, Portal, API, KIOSK = t.check, t.http, t.Portal, t.API, t.KIOSK


def iso(moment):
    return moment.astimezone(datetime.timezone.utc).isoformat(timespec='milliseconds').replace('+00:00', 'Z')


def now():
    return datetime.datetime.now(datetime.timezone.utc)


def send(events, sent_at=None, headers=KIOSK):
    return http('POST', API + '/card-clock-ins', {'sent_at': iso(sent_at or now()), 'events': events}, headers=headers)


def event(token, action, at, face='not_checked', photo=ident.PHOTO, **extra):
    return {'id': str(uuid.uuid4()), 'token': token, 'action': action, 'occurred_at': iso(at),
            'photo': photo, 'face_result': face, 'offline': False, **extra}


def jpeg_data_url(path):
    return 'data:image/jpeg;base64,' + base64.b64encode(path.read_bytes()).decode()


def face_checks(hr, registry):
    """The server's face check, with real faces (OpenCV's sample images, see
    scripts/fetch-face-models.sh). Skipped when they are not there."""
    faces = siglib.ROOT / '.local/face-test'
    same, other = faces / 'lena.jpg', faces / 'messi-face.jpg'
    if not (same.exists() and other.exists()):
        print('SKIP face checks: run scripts/fetch-face-models.sh for the sample faces')
        return
    suffix = secrets.token_hex(3).upper()
    employee = f'SIG-CARD-F{suffix}'
    hr.call('POST', '/people', {'employee_id': employee, 'display_name': f'Face Check {suffix}',
                                'department_id': office_id(registry), 'email': f'{employee.lower()}@test.invalid'})
    status, body = hr.call('POST', f'/people/{employee}/photo', {'photo': jpeg_data_url(same)})
    check('HR takes a photo with a face: a face template is made', status == 201 and body.get('face') == 'found', (status, body))
    _, people = hr.call('GET', '/people')
    row = next((p for p in people['employees'] if p['employee_id'] == employee), {})
    check('People shows the photo has a usable face', row.get('photo', {}).get('face') == 'found', row.get('photo'))
    _, card = hr.call('POST', f'/people/{employee}/cards')
    status, trust = http('GET', API + '/cards/trust', headers=KIOSK)
    template = (trust or {}).get('faces', {}).get(employee)
    check('the kiosk trust list carries their face template (not the photo)',
          isinstance(template, str) and len(base64.b64decode(template)) == 512, len(template or ''))
    check('the trust list says the match threshold', (trust or {}).get('face_threshold') == 0.363, (trust or {}).get('face_threshold'))
    at = now() + datetime.timedelta(seconds=5)
    status, body = send([event(card['token'], 'IN', at, face='match', face_score=0.9, photo=jpeg_data_url(same))])
    result = body['results'][0]
    check('same face at the kiosk: the server confirms the match, no review',
          result.get('outcome') == 'recorded' and result.get('review') == 'none', body)
    # A tablet claiming "match" for someone else's face is overruled by the server.
    status, body = send([event(card['token'], 'OUT', at + datetime.timedelta(minutes=5), face='match', face_score=0.9,
                               photo=jpeg_data_url(other))])
    result = body['results'][0]
    check('a different face at the kiosk: recorded, but the server says no match: review',
          result.get('outcome') == 'recorded' and result.get('review') == 'needs_review', body)
    _, listing = hr.call('GET', '/card-reviews')
    row = next((c for c in (listing or {}).get('clock_ins', []) if c['id'] == result['id']), {})
    check('the reviewer sees the tablet\'s and the server\'s face results',
          row.get('face_result') == 'match' and row.get('server_face_result') == 'no_match'
          and row.get('server_face_score') is not None and row['server_face_score'] < 0.363, row)
    status, body = send([event(card['token'], 'IN', at + datetime.timedelta(hours=1), face='no_face', photo=ident.PHOTO)])
    check('no face in the kiosk photo: recorded for review', body['results'][0].get('review') == 'needs_review', body)
    hr.call('POST', f"/people/{employee}/cards/{card['card_id']}/cancel", {'reason': 'Test finished'})
    _, trust = http('GET', API + '/cards/trust', headers=KIOSK)
    check('a cancelled card\'s face template leaves the trust list', employee not in (trust or {}).get('faces', {}), None)


def office_id(registry):
    """The synthetic TEST Registry Office (hr1's demonstration ministry), not a real unit."""
    return next((d['id'] for d in registry['departments'] if d['name'] == 'TEST Registry Office'), registry['departments'][0]['id'])


def main():
    hr = Portal('hr1', t.DEMO_PASSWORD)
    officer = Portal('officer1', t.DEMO_PASSWORD)
    _, registry = hr.call('GET', '/registry')
    suffix = secrets.token_hex(3).upper()
    employee = f'SIG-CARD-{suffix}'
    status, _ = hr.call('POST', '/people', {'employee_id': employee, 'display_name': f'Card Holder {suffix}',
                                            'department_id': office_id(registry), 'email': f'{employee.lower()}@test.invalid'})
    check('HR adds an employee', status == 201, status)
    status, _ = hr.call('POST', f'/people/{employee}/photo', {'photo': ident.png_data_url(seed=7)})
    check('HR takes their photo', status == 201, status)
    status, card = hr.call('POST', f'/people/{employee}/cards')
    if not check('HR prints their card', status == 201 and card.get('token'), (status, card)):
        raise SystemExit(1)
    token = card['token']
    start = now()

    # --- The tablet sends clock-ins ---------------------------------------------------------
    status, _ = send([event(token, 'IN', start)], headers={})
    check('clock-ins need a registered kiosk (401)', status == 401, status)
    status, body = send([])
    check('an empty batch is refused (422)', status == 422, status)

    first = event(token, 'IN', start)
    status, body = send([first])
    result = (body or {}).get('results', [{}])[0]
    check('card clock-in recorded, waiting for a photo check (face not checked by the tablet)',
          status == 200 and result.get('outcome') == 'recorded' and result.get('review') == 'needs_review'
          and result.get('display_name') == f'Card Holder {suffix}', body)
    check('server reports its time and the tablet clock difference',
          'server_time' in (body or {}) and abs((body or {}).get('clock_skew_seconds', 99)) <= 5, body)
    status, body = send([first])
    again = (body or {}).get('results', [{}])[0]
    check('sending the same clock-in again returns the first result, nothing new',
          again.get('outcome') == 'recorded' and again.get('resent') is True, body)
    status, body = send([event(token, 'IN', start + datetime.timedelta(seconds=30))])
    check('a second IN within the duplicate window is a duplicate', body['results'][0].get('outcome') == 'duplicate', body)

    # Cards are only valid from when they were printed, so the other times are later today.
    out_at = start + datetime.timedelta(hours=4)
    status, body = send([event(token, 'OUT', out_at, face='match', face_score=0.91, offline=True)])
    # The tablet says "match", but this employee's photo is a test pattern without a face, so
    # the server cannot confirm it: the server's own check decides, and a person reviews it.
    check('clock-in recorded offline; the tablet says "match" but the server cannot confirm it: review',
          body['results'][0].get('outcome') == 'recorded' and body['results'][0].get('review') == 'needs_review', body)

    skewed_at = start + datetime.timedelta(hours=6)
    status, body = send([event(token, 'IN', skewed_at, face='match', face_score=0.95)],
                        sent_at=now() + datetime.timedelta(minutes=20))
    check('tablet clock 20 minutes off: recorded but sent for review even with a face match',
          body['results'][0].get('review') == 'needs_review' and body.get('clock_skew_seconds', 0) >= 1100, body)
    skewed_id = body['results'][0]['id']

    header, payload, signature = token.split('.')
    claims = json.loads(siglib.b64url_decode(payload))
    forged = siglib.b64url(json.dumps({**claims, 'sub': 'SIG-TEST-001'}, separators=(',', ':')).encode())
    status, body = send([
        event(f'{header}.{forged}.{signature}', 'IN', start),
        event('not-a-card', 'IN', start),
        event(token, 'OUT', start, photo=None),
        event(token, 'OUT', start, photo='data:image/png;base64,' + base64.b64encode(b'nope').decode()),
        event(token, 'OUT', start + datetime.timedelta(days=3)),
        event(token, 'OUT', start - datetime.timedelta(days=45)),
    ])
    reasons = [r.get('reason') for r in (body or {}).get('results', [])]
    check('forged, unreadable, photo-less, bad-photo and out-of-range clock-ins are refused',
          reasons == ['CARD_SIGNATURE_INVALID', 'CARD_MALFORMED', 'PHOTO_INVALID', 'PHOTO_INVALID',
                      'OCCURRED_AT_INVALID', 'OCCURRED_AT_INVALID'], reasons)
    check('a refused clock-in reveals no name', all('display_name' not in r for r in body.get('results', [])), body)

    # --- Cancelled card: judged at the time it was shown -------------------------------------
    before_cancel = now()
    status, _ = hr.call('POST', f"/people/{employee}/cards/{card['card_id']}/cancel", {'reason': 'Lost (test)'})
    check('HR cancels the card', status == 200, status)
    status, body = send([event(token, 'OUT', before_cancel, offline=True),
                         event(token, 'OUT', now() + datetime.timedelta(seconds=5))])
    outcomes = [(r.get('outcome'), r.get('reason')) for r in body.get('results', [])]
    check('offline clock-in from before the cancellation still counts; one after it is refused',
          outcomes == [('recorded', None), ('refused', 'CARD_CANCELLED')], outcomes)

    # --- The tablet's own offline check (apps/kiosk-app/src/card.ts) ---------------------------
    status, second = hr.call('POST', f'/people/{employee}/cards')
    _, trust = http('GET', API + '/cards/trust', headers=KIOSK)
    node = subprocess.run(
        ['node', '--experimental-strip-types', '--no-warnings', 'apps/kiosk-app/scripts/check-card.test.ts'],
        input=json.dumps({'trust': trust, 'token': second['token'], 'cancelled': card['card_id']}),
        capture_output=True, text=True, timeout=120, cwd=siglib.ROOT)
    for line in node.stdout.splitlines():
        if line.startswith(('PASS', 'FAIL')):
            ok, name = line.split(' ', 1)
            check(name, ok == 'PASS')
    check('tablet card check ran', node.returncode == 0 and 'PASS' in node.stdout, node.stderr[-500:])

    # --- Photo check by a reviewer -------------------------------------------------------------
    status, _ = officer.call('GET', '/card-reviews')
    check('officers cannot see photo checks (403)', status == 403, status)
    status, listing = hr.call('GET', '/card-reviews')
    waiting = {c['id']: c for c in (listing or {}).get('clock_ins', []) if c['employee_id'] == employee}
    check('HR sees the clock-ins waiting for a photo check', first['id'] in waiting and skewed_id in waiting, list(waiting))
    status, headers, image = ident.fetch_raw(hr, f"/card-reviews/{first['id']}/photo")
    check('kiosk photo is served as JPEG, not cached', status == 200 and image[:2] == b'\xff\xd8' and 'no-store' in headers.get('Cache-Control', ''), status)
    status, _, image = ident.fetch_raw(hr, f"/card-reviews/{first['id']}/reference-photo")
    check('approved photo is served for comparison', status == 200 and image[:2] == b'\xff\xd8', status)

    today = start.astimezone(datetime.timezone(datetime.timedelta(hours=11))).date().isoformat()

    def day_events():
        _, report = hr.call('GET', f'/reports/attendance?from={today}&to={today}&employee_id={employee}')
        days = (report or {}).get('days', [])
        return days[0] if days else {}
    day = day_events()
    check('the day is flagged for a photo check while one is open', 'photo_check' in day.get('flags', []), day.get('flags'))

    status, _ = hr.call('POST', f"/card-reviews/{first['id']}/decision", {'decision': 'reject'})
    check('rejecting needs a reason (422)', status == 422, status)
    status, body = hr.call('POST', f"/card-reviews/{first['id']}/decision", {'decision': 'reject', 'note': 'Not them (test)'})
    check('HR rejects a clock-in: not the card holder', status == 200 and body.get('review') == 'rejected', (status, body))
    status, body = hr.call('POST', f"/card-reviews/{first['id']}/decision", {'decision': 'accept'})
    check('a decided photo check cannot be decided again (409)', status == 409, status)
    status, body = hr.call('POST', f'/card-reviews/{skewed_id}/decision', {'decision': 'accept'})
    check('HR accepts a clock-in', status == 200 and body.get('review') == 'accepted', (status, body))

    first_at = datetime.datetime.fromisoformat(first['occurred_at'].replace('Z', '+00:00'))
    local = first_at.astimezone(datetime.timezone(datetime.timedelta(hours=11))).strftime('%H:%M')
    times = [(e['type'], e['time'], e['source']) for e in day_events().get('events', [])]
    check('the rejected clock-in no longer counts', ('IN', local, 'card') not in times, times)
    day = day_events()
    rejected = [(e['type'], e['time']) for e in day.get('rejected_events', [])]
    check('the day is flagged "photo check failed" and needs review',
          'photo_rejected' in day.get('flags', []) and day.get('status') == 'exception', (day.get('flags'), day.get('status')))
    check('the rejected clock-in is still shown, as not counted', ('IN', local) in rejected, rejected)
    check('card clock-ins appear in attendance with source "card"', any(s == 'card' for _, _, s in times), times)
    face_checks(hr, registry)

    # --- Reopening a rejection made in error ---------------------------------------------------
    status, listing = hr.call('GET', '/card-reviews?status=rejected')
    check('HR sees the rejected clock-in in the "Rejected" list',
          any(c['id'] == first['id'] for c in (listing or {}).get('clock_ins', [])), status)
    status, _ = hr.call('POST', f"/card-reviews/{first['id']}/reopen", {})
    check('reopening needs a reason (422)', status == 422, status)
    status, _ = officer.call('POST', f"/card-reviews/{first['id']}/reopen", {'reason': 'Mistake'})
    check('officers cannot reopen (403)', status == 403, status)
    status, body = hr.call('POST', f"/card-reviews/{first['id']}/reopen", {'reason': 'Rejected by mistake (test)'})
    check('HR reopens the rejected clock-in', status == 200 and body.get('review') == 'needs_review', (status, body))
    status, _ = hr.call('POST', f"/card-reviews/{first['id']}/reopen", {'reason': 'Again'})
    check('a clock-in that is not rejected cannot be reopened (409)', status == 409, status)
    day = day_events()
    times = [(e['type'], e['time'], e['source']) for e in day.get('events', [])]
    check('the reopened clock-in counts again', ('IN', local, 'card') in times, times)
    check('the day is back to "photo check", no longer "photo check failed"',
          'photo_check' in day.get('flags', []) and 'photo_rejected' not in day.get('flags', []), day.get('flags'))
    _, listing = hr.call('GET', '/card-reviews')
    row = next((c for c in (listing or {}).get('clock_ins', []) if c['id'] == first['id']), {})
    check('the waiting list shows who reopened it and who rejected it',
          row.get('reopened_by') and row.get('rejected_by') and row.get('can_decide') is False, row)
    status, body = hr.call('POST', f"/card-reviews/{first['id']}/decision", {'decision': 'accept'})
    check('the person who rejected it cannot decide it again (403 SAME_REVIEWER)',
          status == 403 and (body or {}).get('error') == 'SAME_REVIEWER', (status, body))

    admin = Portal('admin', t.ENV['ATTENDANCE_ADMIN_PASSWORD'])
    # A second HR officer of the same ministry as hr1 (HR works within their organisation);
    # one fixed account, reused by every run.
    hr_unit = hr.call('GET', '/me')[1]['user']['department_id']
    hr2 = t.ensure_account(admin, 'test-card-hr2', {'display_name': 'Test Second HR Officer (cards)', 'role': 'hr', 'department_id': hr_unit})
    check('admin has a second HR user', hr2.status == 200, hr2.status)
    status, body = hr2.call('POST', f"/card-reviews/{first['id']}/decision", {'decision': 'accept'})
    check('a different reviewer accepts it', status == 200 and body.get('review') == 'accepted', (status, body))
    day = day_events()
    times = [(e['type'], e['time'], e['source']) for e in day.get('events', [])]
    _, listing = hr.call('GET', '/card-reviews')
    check('it counts, is no longer waiting, and the day is not "photo check failed"',
          ('IN', local, 'card') in times and 'photo_rejected' not in day.get('flags', [])
          and all(c['id'] != first['id'] for c in (listing or {}).get('clock_ins', [])),
          (day.get('flags'), times))

    print()
    if t.failures:
        print(f'{len(t.failures)} check(s) failed')
        sys.exit(1)
    print('All checks passed')


if __name__ == '__main__':
    main()
