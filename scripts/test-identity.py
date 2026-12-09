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

Test registrations use synthetic numbers SIG-SELF-<random> and stay in the
development database (visible in People & credentials as self-registered).
"""
import importlib.util
import secrets
import subprocess
import sys
import urllib.error
import urllib.request

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
check, http, Portal, API, BASE = t.check, t.http, t.Portal, t.API, t.BASE


def register(anon, **overrides):
    suffix = secrets.token_hex(3).upper()
    _, deps = anon.call('GET', '/registrations/departments')
    body = {
        'employee_id': f'SIG-SELF-{suffix}',
        'display_name': f'Self Registered {suffix}',
        'email': f'self.{suffix.lower()}@example.gov.sb',
        'department_id': deps['departments'][0]['id'],
        'division': '',
        'username': f'self_{suffix.lower()}',
        'password': 'Correct-Horse-' + suffix,
        'password_confirmation': 'Correct-Horse-' + suffix,
    }
    body.update(overrides)
    status, response = anon.call('POST', '/registrations', body)
    return status, response, body


def main():
    anon = Portal(None, None)
    http('GET', API + '/me', opener=anon.opener)  # XSRF cookie

    status, options = anon.call('GET', '/auth/options')
    check('sign-in options published', status == 200 and options.get('self_registration') is True, options)

    # --- Self-registration ----------------------------------------------------------------
    status, body, _ = register(anon, password_confirmation='does-not-match-xx')
    check('registration with mismatched passwords refused (422)', status == 422 and 'password' in (body or {}).get('errors', {}), status)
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

    status, decision = hr.call('POST', f"/registrations/{row['id']}/decision", {'decision': 'approve'})
    check('HR approves the request', status == 200 and decision.get('status') == 'approved', (status, decision))
    status, again = hr.call('POST', f"/registrations/{row['id']}/decision", {'decision': 'reject'})
    check('second decision refused (409 ALREADY_DECIDED)', status == 409 and again.get('error') == 'ALREADY_DECIDED', (status, again))

    new_officer = Portal(request['username'], request['password'])
    me = (new_officer.body or {}).get('user', {})
    check('approved officer signs in as officer linked to the employee',
          new_officer.status == 200 and me.get('role') == 'officer' and me.get('employee_id') == request['employee_id'], new_officer.body)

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
