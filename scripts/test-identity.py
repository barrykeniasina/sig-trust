#!/usr/bin/env python3
"""End-to-end test of how officers get into SIG Smart Attendance.

Self-registration: an officer requests an account, HR approves it, the officer signs
in, requests their own wallet credential offer, a software wallet redeems it with the
one-time code, and the officer clocks in at the kiosk. Also the refusals: login before
approval, double decisions, officers reviewing requests, rejected requests, inactive
employees, and staff issuance for another employee.

Entra ID: the redirect is refused cleanly while Entra is not configured, and the
Entra code (ID token validation, directory sync, first sign-in provisioning) runs as
a self-test inside the API container against a faked Microsoft (no tenant needed).

Employee photos (for the face check with a printed QR card): a registration must carry a
photo and consent; HR sees it, confirms it in person after approval, or takes a new one;
nobody handles their own photo; rejected requests lose their photo.

Printed QR cards: printing needs an approved photo; the QR token is checked here with the
public key from the kiosk trust list (Ed25519), online by the kiosk check, and refused once
tampered with, replaced or cancelled.

Test registrations use synthetic numbers SIG-SELF-<random> and stay in the
development database (visible in People & credentials as self-registered). The
registration rate limit (5 an hour) is reset in the API container so the suite can rerun.
"""
import importlib.util
import base64
import secrets
import struct
import subprocess
import sys
import urllib.error
import urllib.request
import zlib

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
check, http, Portal, API, BASE = t.check, t.http, t.Portal, t.API, t.BASE


API_CONTAINER = 'sig-digital-trust-attendance-api-1'


def png_data_url(size=320, seed=0):
    """A plain RGB PNG (gradient) as a data URL; stands in for a camera photo."""
    rows = b''.join(b'\x00' + b''.join(bytes(((x + seed) % 256, (y * 2) % 256, (x + y) % 256)) for x in range(size))
                    for y in range(size))

    def chunk(kind, data):
        return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data) & 0xffffffff)
    png = (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', size, size, 8, 2, 0, 0, 0))
           + chunk(b'IDAT', zlib.compress(rows, 9)) + chunk(b'IEND', b''))
    return 'data:image/png;base64,' + base64.b64encode(png).decode()


PHOTO = png_data_url()


def reset_registration_limit():
    """Development only: clear the API cache, which holds the registration rate limit."""
    subprocess.run(['docker', 'exec', API_CONTAINER, 'php', 'artisan', 'cache:clear'], capture_output=True, timeout=60)


def fetch_raw(portal, path):
    """GET returning (status, headers, bytes): for images."""
    request = urllib.request.Request(API + path, headers={'User-Agent': 'sig-dev-checks/1.0'})
    try:
        with portal.opener.open(request, timeout=20) as response:
            return response.status, response.headers, response.read()
    except urllib.error.HTTPError as exc:
        return exc.code, exc.headers, exc.read()


def register(anon, **overrides):
    suffix = secrets.token_hex(3).upper()
    _, deps = anon.call('GET', '/registrations/departments')
    body = {
        'employee_id': f'SIG-SELF-{suffix}',
        'display_name': f'Self Registered {suffix}',
        'email': f'self.{suffix.lower()}@example.gov.sb',
        # The synthetic TEST Registry Office, so the demonstration ministry's HR officer (hr1) reviews it.
        'department_id': next((d['id'] for d in deps['departments'] if d['name'] == 'TEST Registry Office'), deps['departments'][0]['id']),
        'division': '',
        'username': f'self_{suffix.lower()}',
        'password': 'Correct-Horse-' + suffix,
        'password_confirmation': 'Correct-Horse-' + suffix,
        'photo': PHOTO,
        'photo_consent': True,
    }
    body.update(overrides)
    body = {k: v for k, v in body.items() if v is not None}
    status, response = anon.call('POST', '/registrations', body)
    return status, response, body


def main():
    reset_registration_limit()
    anon = Portal(None, None)
    http('GET', API + '/me', opener=anon.opener)  # XSRF cookie

    status, options = anon.call('GET', '/auth/options')
    check('sign-in options published', status == 200 and options.get('self_registration') is True, options)

    # --- Self-registration ----------------------------------------------------------------
    status, body, _ = register(anon, password_confirmation='does-not-match-xx')
    check('registration with mismatched passwords refused (422)', status == 422 and 'password' in (body or {}).get('errors', {}), status)
    status, body, _ = register(anon, photo=None)
    check('registration without a photo refused (422)', status == 422 and 'photo' in (body or {}).get('errors', {}), status)
    status, body, _ = register(anon, photo_consent=None)
    check('registration without photo consent refused (422)', status == 422 and 'photo_consent' in (body or {}).get('errors', {}), status)
    status, body, _ = register(anon, photo='data:image/png;base64,' + base64.b64encode(b'not an image at all').decode())
    check('registration with a file that is not an image refused (422)', status == 422 and 'photo' in (body or {}).get('errors', {}), status)
    reset_registration_limit()
    status, body, _ = register(anon, photo=png_data_url(100))
    check('registration with a tiny photo refused (422)', status == 422 and 'photo' in (body or {}).get('errors', {}), status)
    status, _, request = register(anon)
    check('registration request accepted (201, pending)', status == 201, status)

    pending_login = Portal(request['username'], request['password'])
    check('cannot sign in before approval', pending_login.status == 422, pending_login.status)

    officer = Portal('officer1', t.DEMO_PASSWORD)
    status, _ = officer.call('GET', '/registrations')
    check('officer cannot review registrations (403)', status == 403, status)

    hr = Portal('hr1', t.DEMO_PASSWORD)
    status, listing = hr.call('GET', '/registrations')
    row = next((r for r in (listing or {}).get('registrations', []) if r['username'] == request['username']), None)
    check('HR sees the pending request, flagged as unknown employee',
          row is not None and row['status'] == 'pending' and row['existing_employee'] is None, row)
    check('request listing never exposes the password hash', row is not None and 'password_hash' not in row, row)
    check('request shows that a photo was sent', row is not None and row.get('has_photo') is True, row)
    status, headers, image = fetch_raw(hr, f"/registrations/{row['id']}/photo")
    check('HR sees the registration photo, re-encoded as JPEG and never cached',
          status == 200 and headers.get('Content-Type') == 'image/jpeg' and image[:2] == b'\xff\xd8'
          and 'no-store' in headers.get('Cache-Control', ''), (status, dict(headers or {})))
    status, _, _ = fetch_raw(officer, f"/registrations/{row['id']}/photo")
    check('officer cannot see registration photos (403)', status == 403, status)

    status, decision = hr.call('POST', f"/registrations/{row['id']}/decision", {'decision': 'approve'})
    check('HR approves the request', status == 200 and decision.get('status') == 'approved', (status, decision))
    status, again = hr.call('POST', f"/registrations/{row['id']}/decision", {'decision': 'reject'})
    check('second decision refused (409 ALREADY_DECIDED)', status == 409 and again.get('error') == 'ALREADY_DECIDED', (status, again))

    new_officer = Portal(request['username'], request['password'])
    me = (new_officer.body or {}).get('user', {})
    check('approved officer signs in as officer linked to the employee',
          new_officer.status == 200 and me.get('role') == 'officer' and me.get('employee_id') == request['employee_id'], new_officer.body)

    # --- Photo: confirmed in person, or taken by HR -------------------------------------------
    employee = request['employee_id']

    def photo_state():
        _, people = hr.call('GET', '/people')
        photo = next((p['photo'] for p in (people or {}).get('employees', []) if p['employee_id'] == employee), None)
        return photo and {'approved': photo['approved'], 'pending': photo['pending']}
    check('after approval the photo waits for HR to confirm it', photo_state() == {'approved': False, 'pending': True}, photo_state())
    status, _, _ = fetch_raw(hr, f'/people/{employee}/photo')
    check('no approved photo yet (404)', status == 404, status)
    status, _, pending_image = fetch_raw(hr, f'/people/{employee}/photo?status=pending')
    check('HR sees the pending photo', status == 200 and pending_image[:2] == b'\xff\xd8', status)
    status, _ = new_officer.call('POST', f'/people/{employee}/photo/decision', {'decision': 'approve'})
    check('officer cannot confirm a photo (403)', status == 403, status)
    status, body = hr.call('POST', f'/people/{employee}/cards')
    check('no card without an approved photo (409 PHOTO_REQUIRED)', status == 409 and (body or {}).get('error') == 'PHOTO_REQUIRED', (status, body))
    status, body = hr.call('POST', f'/people/{employee}/photo/decision', {'decision': 'approve'})
    check('HR confirms the photo in person', status == 200 and body.get('status') == 'approved', (status, body))
    check('the employee now has an approved photo', photo_state() == {'approved': True, 'pending': False}, photo_state())
    status, body = hr.call('POST', f'/people/{employee}/photo/decision', {'decision': 'approve'})
    check('nothing left to confirm (404 NO_PHOTO)', status == 404 and (body or {}).get('error') == 'NO_PHOTO', (status, body))
    status, body = hr.call('POST', f'/people/{employee}/photo', {'photo': 'data:text/html;base64,PGh0bWw+'})
    check('HR upload that is not a photo refused (422)', status == 422, status)
    status, body = hr.call('POST', f'/people/{employee}/photo', {'photo': png_data_url(seed=99)})
    check('HR takes a new photo: approved at once', status == 201 and body.get('status') == 'approved', (status, body))
    status, _, current = fetch_raw(hr, f'/people/{employee}/photo')
    check('the new photo replaced the confirmed one', status == 200 and current != pending_image, status)
    status, body = hr.call('POST', '/people/SIG-TEST-002/photo', {'photo': PHOTO})
    check('no photo for an inactive employee (409)', status == 409 and (body or {}).get('error') == 'EMPLOYEE_INACTIVE', (status, body))
    own = (hr.body or {}).get('user', {}).get('employee_id')
    if own:
        status, body = hr.call('POST', f'/people/{own}/photo', {'photo': PHOTO})
        check('HR cannot take their own photo (403 OWN_PHOTO_NOT_ALLOWED)',
              status == 403 and (body or {}).get('error') == 'OWN_PHOTO_NOT_ALLOWED', (status, body))
    status, _ = officer.call('POST', f'/people/{employee}/photo', {'photo': PHOTO})
    check('officer cannot take photos (403)', status == 403, status)

    # --- Printed QR card ------------------------------------------------------------------------
    cards_section(hr, officer, employee)

    # --- Wallet credential (self-service) and kiosk ----------------------------------------
    status, offer = new_officer.call('POST', '/me/credential-offer')
    check('officer gets a credential offer with a one-time code',
          status == 201 and str(offer.get('offer_uri', '')).startswith('openid-credential-offer://') and len(offer.get('tx_code', '')) == 6,
          (status, offer))
    wallet = t.Wallet(ed25519_key=True)  # like Inji Wallet on a phone: Ed25519 holder key, EdDSA proofs
    credential = wallet.redeem(offer['offer_uri'], offer['tx_code'])
    disclosed = {}
    for part in credential.split('~')[1:]:
        if part:
            item = t.json.loads(siglib.b64url_decode(part))
            disclosed[item[1]] = item[2]
    check('wallet receives the credential with the registered claims',
          disclosed.get('employee_id') == request['employee_id'] and disclosed.get('full_name') == request['display_name']
          and disclosed.get('organisation') == 'Solomon Islands Government', disclosed)

    import json as _json
    issuer_payload = _json.loads(siglib.b64url_decode(credential.split('~')[0].split('.')[1]))
    check('credential is bound to the Ed25519 wallet key (did:jwk OKP)',
          '"kty":"OKP"' in siglib.b64url_decode(issuer_payload['cnf']['kid'][8:].split('#')[0]).decode(), issuer_payload.get('cnf'))
    result, _ = t.clock(wallet, 'OUT', present=lambda req, aud: wallet.present(req['nonce'], aud, kb_alg='ES256'))
    # Inji Verify may refuse it first (VERIFIER_REJECTED); either way nothing is recorded.
    check('key-binding JWT with an algorithm that does not match the key is refused',
          result.get('state') == 'failed' and result.get('failure_code') in ('HOLDER_BINDING_INVALID', 'VERIFIER_REJECTED'), result)
    result, _ = t.clock(wallet, 'IN', present=lambda req, aud: wallet.present(req['nonce'], aud, only=()))
    check('presentation with no fields shared is refused as EMPLOYEE_ID_NOT_DISCLOSED',
          result.get('state') == 'failed' and result.get('failure_code') == 'EMPLOYEE_ID_NOT_DISCLOSED', result)
    result, _ = t.clock(wallet, 'IN')
    check('self-registered officer clocks IN at the kiosk (EdDSA key binding)',
          result.get('state') == 'completed' and result.get('display_name') == request['display_name'], result)
    status, mine = new_officer.call('GET', '/me/attendance')
    events = [e for d in (mine or {}).get('days', []) for e in d['events']]
    check('the IN appears in the officer\'s own attendance', any(e['type'] == 'IN' and e['source'] == 'credential' for e in events), status)

    # --- Staff issuance --------------------------------------------------------------------
    status, body = hr.call('POST', '/people/SIG-TEST-002/credential-offer')
    check('no credential for an inactive employee (409 EMPLOYEE_INACTIVE)', status == 409 and body.get('error') == 'EMPLOYEE_INACTIVE', (status, body))
    status, body = hr.call('POST', '/people/SIG-TEST-001/credential-offer')
    check('HR issues a credential offer for an active employee', status == 201 and body.get('tx_code'), status)
    status, _ = officer.call('POST', '/people/SIG-TEST-001/credential-offer')
    check('officer cannot issue credentials for others (403)', status == 403, status)
    status, people = hr.call('GET', '/people')
    sources = {p['employee_id']: p['source'] for p in (people or {}).get('employees', [])}
    check('People lists registry and self-registered employees',
          sources.get('SIG-TEST-001') == 'registry' and sources.get(request['employee_id']) == 'self', status)

    # --- Rejection ---------------------------------------------------------------------------
    status, _, rejected = register(anon)
    if not check('second registration request accepted (201)', status == 201,
                 f'{status} (429 = the 5-per-hour registration limit: wait, or clear the API cache)'):
        raise SystemExit(1)
    _, listing = hr.call('GET', '/registrations')
    row = next(r for r in listing['registrations'] if r['username'] == rejected['username'])
    status, _ = hr.call('POST', f"/registrations/{row['id']}/decision", {'decision': 'reject', 'note': 'Not on HR records (test)'})
    check('HR rejects a request', status == 200, status)
    check('rejected applicant cannot sign in', Portal(rejected['username'], rejected['password']).status == 422)
    status, _, _ = fetch_raw(hr, f"/registrations/{row['id']}/photo")
    check('a rejected request loses its photo (404)', status == 404, status)

    # --- Fields shared at the kiosk (admin setting) ------------------------------------------
    admin = Portal('admin', t.ENV['ATTENDANCE_ADMIN_PASSWORD'])
    status, original = admin.call('GET', '/settings/kiosk-shared-fields')
    check('admin reads the kiosk shared-fields setting',
          status == 200 and 'employee_id' in original.get('selected', [])
          and {f['claim'] for f in original.get('available', [])} == {'employee_id', 'full_name', 'organisation', 'division', 'department'},
          original)
    status, _ = hr.call('PUT', '/settings/kiosk-shared-fields', {'fields': ['full_name']})
    check('HR cannot change the shared fields (403)', status == 403, status)
    status, _ = admin.call('PUT', '/settings/kiosk-shared-fields', {'fields': ['full_name', 'password']})
    check('unknown field refused (422)', status == 422, status)
    try:
        status, saved = admin.call('PUT', '/settings/kiosk-shared-fields', {'fields': ['department', 'full_name']})
        check('admin saves shared fields; Employee ID is always kept',
              status == 200 and saved.get('selected') == ['employee_id', 'full_name', 'department'], saved)
        _, _, request_object = t.read_request(t.new_session('IN')['qr'])
        paths = [p for f in request_object['presentation_definition']['input_descriptors'][0]['constraints']['fields'] for p in f['path']]
        check('kiosk request asks for exactly the configured fields',
              paths == ['$.vct', '$.employee_id', '$.full_name', '$.department'], paths)
        result, _ = t.clock(wallet, 'OUT', present=lambda req, aud: wallet.present(
            req['nonce'], aud, only=('employee_id', 'full_name', 'department')))
        check('presentation with the configured fields clocks OUT', result.get('state') == 'completed', result)
    finally:
        admin.call('PUT', '/settings/kiosk-shared-fields', {'fields': original.get('selected', ['employee_id', 'full_name'])})

    # --- Entra ID ----------------------------------------------------------------------------
    status, location = no_redirect(API + '/auth/entra/redirect')
    if options.get('entra'):
        check('Entra redirect goes to Microsoft', status == 302 and location.startswith('https://login.microsoftonline.com/'), location)
    else:
        check('Entra not configured: redirect back with ENTRA_DISABLED', status == 302 and location == '/attendance/?sso_error=ENTRA_DISABLED', (status, location))
    status, location = no_redirect(API + '/auth/entra/callback?state=forged&code=x')
    check('Entra callback without a started sign-in is refused',
          status == 302 and location == '/attendance/?sso_error=ENTRA_STATE_INVALID', (status, location))

    selftest = subprocess.run(
        ['docker', 'exec', '-i', 'sig-digital-trust-attendance-api-1', 'php'],
        stdin=open(siglib.ROOT / 'scripts/attendance/entra-selftest.php', 'rb'), capture_output=True, text=True, timeout=120)
    for line in selftest.stdout.splitlines():
        if line.startswith(('PASS', 'FAIL')):
            ok, name = line.split(' ', 1)
            check('Entra self-test: ' + name, ok == 'PASS')
    check('Entra self-test completed', selftest.returncode == 0 and 'PASS test data rolled back' in selftest.stdout,
          selftest.stderr[-500:])

    print()
    if t.failures:
        print(f'{len(t.failures)} check(s) failed')
        sys.exit(1)
    print('All checks passed')


def card_check(token):
    return t.http('POST', API + '/cards/check', {'token': token}, headers=t.KIOSK)[1] or {}


def cards_section(hr, officer, employee):
    from cryptography.exceptions import InvalidSignature
    from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey
    import json

    status, card = hr.call('POST', f'/people/{employee}/cards')
    check('HR prints a card for an employee with an approved photo',
          status == 201 and len(card.get('card_id', '')) == 12 and card.get('status') == 'active' and card.get('token'), (status, card))
    if status != 201:
        return
    token = card['token']
    header_b64, payload_b64, signature_b64 = token.split('.')
    header = json.loads(siglib.b64url_decode(header_b64))
    payload = json.loads(siglib.b64url_decode(payload_b64))
    check('card token is a compact EdDSA JWS of type sigcard', header.get('alg') == 'EdDSA' and header.get('typ') == 'sigcard', header)
    check('card token holds only card number, employee number and dates',
          set(payload) == {'v', 'cid', 'sub', 'iat', 'exp'} and payload['cid'] == card['card_id'] and payload['sub'] == employee, payload)
    check('card token is short enough to print', len(token) < 300, len(token))

    status, _ = t.http('GET', API + '/cards/trust')
    check('card trust list needs a registered kiosk (401)', status == 401, status)
    status, trust = t.http('GET', API + '/cards/trust', headers=t.KIOSK)
    key = next((k for k in (trust or {}).get('keys', []) if k['kid'] == header.get('kid')), None)
    check('kiosk gets the card public key (Ed25519 JWK)', status == 200 and key and key['crv'] == 'Ed25519' and 'd' not in key, trust)
    try:
        Ed25519PublicKey.from_public_bytes(siglib.b64url_decode(key['x'])).verify(
            siglib.b64url_decode(signature_b64), f'{header_b64}.{payload_b64}'.encode())
        verified = True
    except (InvalidSignature, TypeError, KeyError):
        verified = False
    check('card signature verifies offline with the published key', verified)

    result = card_check(token)
    check('kiosk online check accepts the card', result.get('valid') is True and result.get('employee_id') == employee, result)
    forged = siglib.b64url(json.dumps({**payload, 'sub': 'SIG-TEST-001'}, separators=(',', ':')).encode())
    result = card_check(f'{header_b64}.{forged}.{signature_b64}')
    check('card with a changed employee number refused (CARD_SIGNATURE_INVALID)', result.get('reason') == 'CARD_SIGNATURE_INVALID', result)
    result = card_check('not-a-card')
    check('something that is not a card refused (CARD_MALFORMED)', result.get('reason') == 'CARD_MALFORMED', result)

    status, again = hr.call('POST', f"/people/{employee}/cards/{card['card_id']}/reprint")
    check('reprint gives the same QR', status == 200 and again.get('token') == token, status)
    status, _ = officer.call('POST', f'/people/{employee}/cards')
    check('officer cannot print cards (403)', status == 403, status)
    status, body = hr.call('POST', '/people/SIG-TEST-002/cards')
    check('no card for an inactive employee (409)', status == 409 and (body or {}).get('error') == 'EMPLOYEE_INACTIVE', (status, body))

    status, second = hr.call('POST', f'/people/{employee}/cards')
    check('printing a new card works', status == 201 and second.get('card_id') != card['card_id'], status)
    result = card_check(token)
    check('the previous card is refused (CARD_REPLACED)', result.get('valid') is False and result.get('reason') == 'CARD_REPLACED', result)
    check('the new card is accepted', card_check(second['token']).get('valid') is True)
    _, trust = t.http('GET', API + '/cards/trust', headers=t.KIOSK)
    check('the replaced card is on the kiosk refused list', card['card_id'] in trust.get('refused_cards', []), trust.get('refused_cards'))

    status, _ = hr.call('POST', f"/people/{employee}/cards/{second['card_id']}/cancel", {'reason': ''})
    check('cancelling needs a reason (422)', status == 422, status)
    status, body = hr.call('POST', f"/people/{employee}/cards/{second['card_id']}/cancel", {'reason': 'Lost (test)'})
    check('HR cancels a lost card', status == 200 and body.get('status') == 'cancelled', (status, body))
    result = card_check(second['token'])
    check('the cancelled card is refused (CARD_CANCELLED)', result.get('reason') == 'CARD_CANCELLED', result)
    _, trust = t.http('GET', API + '/cards/trust', headers=t.KIOSK)
    check('the cancelled card is on the kiosk refused list', second['card_id'] in trust.get('refused_cards', []))
    status, body = hr.call('POST', f"/people/{employee}/cards/{second['card_id']}/reprint")
    check('a cancelled card cannot be reprinted (409)', status == 409 and (body or {}).get('error') == 'CARD_NOT_ACTIVE', (status, body))
    _, people = hr.call('GET', '/people')
    row = next(p for p in people['employees'] if p['employee_id'] == employee)
    check('People shows no active card after cancelling', row.get('card') is None, row.get('card'))
    status, history = hr.call('GET', f'/people/{employee}/cards')
    check('card history lists both cards with their status',
          status == 200 and [c['status'] for c in history.get('cards', [])][:2] == ['cancelled', 'replaced'], history)

    # Leave the employee with a working card for manual testing.
    status, third = hr.call('POST', f'/people/{employee}/cards')
    check('a card can be printed again after cancelling', status == 201, status)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def no_redirect(url):
    """GET without following redirects: (status, Location)."""
    opener = urllib.request.build_opener(urllib.request.HTTPSHandler(context=t.CTX), NoRedirect())
    try:
        with opener.open(url, timeout=20) as response:
            return response.status, ''
    except urllib.error.HTTPError as exc:
        return exc.code, exc.headers.get('Location', '')


if __name__ == '__main__':
    main()
