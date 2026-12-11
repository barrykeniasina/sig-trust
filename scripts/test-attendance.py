#!/usr/bin/env python3
"""Phase 2 end-to-end attendance test with a synthetic software wallet.

Issues a holder-bound SD-JWT employee credential (as test-issuance.py does), then
acts as a wallet against a kiosk session: reads the signed OpenID4VP request from
Inji Verify, presents the credential with a key-binding JWT through direct_post, and
checks what the attendance API records. Then checks the refusal cases: replay,
wrong audience, forged issuer, inactive officer, wallet decline, duplicate punch,
terminal authentication, and the portal's correction workflow and permissions.

This proves the attendance pipeline, not Inji Wallet compatibility (real devices).
Public verifier URLs in the request are rewritten to the loopback gateway, so the
test also works when the Cloudflare tunnel is down.
"""
import base64
import datetime
import hashlib
from http.cookiejar import CookieJar
import json
import ssl
import time
import urllib.error
import urllib.parse
import urllib.request

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec, ed25519
from cryptography.hazmat.primitives.asymmetric.utils import decode_dss_signature
from cryptography.x509.oid import NameOID

import siglib

ROOT = siglib.ROOT
BASE = siglib.BASE
ENV = dict(line.split('=', 1) for line in (ROOT / '.env').read_text().splitlines()
           if '=' in line and not line.startswith('#'))
IDS = siglib.env()
TERMINAL_TOKEN = ENV['ATTENDANCE_DEV_TERMINAL_TOKEN']
DEMO_PASSWORD = ENV['ATTENDANCE_DEMO_PASSWORD']
API = BASE + '/attendance/api/v1'
CTX = ssl.create_default_context(cafile=str(ROOT / '.local/tls/server.crt'))
failures = []


def check(name, condition, detail=''):
    print(f'{"PASS" if condition else "FAIL"} {name}' + (f' — {detail}' if detail and not condition else ''), flush=True)
    if not condition:
        failures.append(name)
    return condition


def b64url(data):
    return siglib.b64url(data)


def sign_eddsa(key, header, payload):
    signing_input = '.'.join(b64url(json.dumps(p, separators=(',', ':')).encode()) for p in (header, payload))
    return signing_input + '.' + b64url(key.sign(signing_input.encode()))


def sign_es256(key, header, payload):
    signing_input = '.'.join(b64url(json.dumps(p, separators=(',', ':')).encode()) for p in (header, payload))
    r, s = decode_dss_signature(key.sign(signing_input.encode(), ec.ECDSA(hashes.SHA256())))
    return signing_input + '.' + b64url(r.to_bytes(32, 'big') + s.to_bytes(32, 'big'))


def localise(url):
    """Rewrite public verifier/issuer URLs to the loopback gateway."""
    for public in (IDS['SIG_VERIFY_URL'], IDS['SIG_ISSUER_URL']):
        if url.startswith(public):
            return BASE + url[len(public):]
    return url


def http(method, url, body=None, form=None, headers=None, opener=None):
    headers = {'Accept': 'application/json', 'User-Agent': 'sig-dev-checks/1.0', **(headers or {})}
    data = None
    if form is not None:
        data = urllib.parse.urlencode(form).encode()
        headers['Content-Type'] = 'application/x-www-form-urlencoded'
    elif body is not None:
        data = json.dumps(body).encode()
        headers['Content-Type'] = 'application/json'
    request = urllib.request.Request(url, data=data, headers=headers, method=method)
    open_ = (opener or urllib.request.build_opener(urllib.request.HTTPSHandler(context=CTX))).open
    try:
        with open_(request, timeout=40) as response:
            status, raw = response.status, response.read()
    except urllib.error.HTTPError as exc:
        status, raw = exc.code, exc.read()
    try:
        return status, json.loads(raw) if raw else None
    except ValueError:
        return status, raw.decode(errors='replace')


# --- Wallet --------------------------------------------------------------------------
class Wallet:
    def __init__(self, ed25519_key=False):
        """P-256 (ES256) holder key, or Ed25519 (EdDSA) as Inji Wallet uses on phones."""
        if ed25519_key:
            self.key = ed25519.Ed25519PrivateKey.generate()
            raw = self.key.public_key().public_bytes(serialization.Encoding.Raw, serialization.PublicFormat.Raw)
            self.jwk = {'kty': 'OKP', 'crv': 'Ed25519', 'x': b64url(raw)}
            self.alg, self._sign = 'EdDSA', sign_eddsa
        else:
            self.key = ec.generate_private_key(ec.SECP256R1())
            n = self.key.public_key().public_numbers()
            self.jwk = {'kty': 'EC', 'crv': 'P-256', 'x': b64url(n.x.to_bytes(32, 'big')), 'y': b64url(n.y.to_bytes(32, 'big'))}
            self.alg, self._sign = 'ES256', sign_es256
        self.did = 'did:jwk:' + b64url(json.dumps(self.jwk, separators=(',', ':')).encode())
        self.credential = None

    def receive(self, claims):
        """OpenID4VCI pre-authorized flow against Certify (as test-issuance.py)."""
        return self.redeem(siglib.create_offer(claims, expires_in=120))

    def redeem(self, offer_uri, tx_code=None):
        """Redeem an openid-credential-offer:// URI (with its transaction code, if any)."""
        query = urllib.parse.parse_qs(urllib.parse.urlparse(offer_uri).query)
        _, offer = siglib.request('GET', localise(query['credential_offer_uri'][0]))
        grant = offer['grants']['urn:ietf:params:oauth:grant-type:pre-authorized_code']
        _, meta = siglib.request('GET', '/.well-known/openid-credential-issuer')
        _, as_meta = siglib.request('GET', '/.well-known/oauth-authorization-server')
        form = {'grant_type': 'urn:ietf:params:oauth:grant-type:pre-authorized_code',
                'pre-authorized_code': grant['pre-authorized_code']}
        if tx_code:
            form['tx_code'] = tx_code
        _, tok = siglib.request('POST', localise(as_meta['token_endpoint']), form=form)
        # Certify names the Ed25519 proof algorithm "Ed25519" (as Inji Wallet sends it), not "EdDSA".
        proof_alg = 'Ed25519' if self.alg == 'EdDSA' else self.alg
        proof = self._sign(self.key, {'alg': proof_alg, 'typ': 'openid4vci-proof+jwt', 'jwk': self.jwk},
                           {'aud': meta['credential_issuer'], 'nonce': tok['c_nonce'], 'iat': int(time.time()) - 5})
        definition = siglib.load_definition()
        _, cred = siglib.request('POST', localise(meta['credential_endpoint']), {
            'format': 'vc+sd-jwt', 'vct': definition['sdJwtVct'],
            'proof': {'proof_type': 'jwt', 'jwt': proof}}, token=tok['access_token'])
        self.credential = cred['credential']
        return self.credential

    def present(self, nonce, aud, credential=None, only=('employee_id', 'full_name'), kb_alg=None):
        """SD-JWT presentation: issuer JWT, chosen disclosures and a key-binding JWT."""
        issuer_jwt, *disclosures = [p for p in (credential or self.credential).split('~') if p]
        chosen = [d for d in disclosures if json.loads(siglib.b64url_decode(d))[1] in only]
        prefix = issuer_jwt + '~' + ''.join(d + '~' for d in chosen)
        kb = self._sign(self.key, {'alg': kb_alg or self.alg, 'typ': 'kb+jwt'}, {
            'nonce': nonce, 'aud': aud, 'iat': int(time.time()),
            'sd_hash': b64url(hashlib.sha256(prefix.encode()).digest())})
        return prefix + kb


def read_request(qr):
    """Resolve an openid4vp:// QR to its signed request object (claims only)."""
    query = urllib.parse.parse_qs(urllib.parse.urlparse(qr).query)
    request_uri = query['request_uri'][0]
    status, jwt = http('GET', localise(request_uri), headers={'Accept': 'application/oauth-authz-req+jwt'})
    if not isinstance(jwt, str):
        jwt = json.dumps(jwt)
    payload = json.loads(siglib.b64url_decode(jwt.strip().strip('"').split('.')[1]))
    return query['client_id'][0], request_uri, payload


def submit(request, vp_token=None, error=None):
    form = {'state': request['state']}
    if error:
        form['error'] = error
        form['error_description'] = 'User declined'
    else:
        form['vp_token'] = vp_token
        form['presentation_submission'] = json.dumps({
            'id': 'sub-' + request['state'], 'definition_id': request['presentation_definition']['id'],
            'descriptor_map': [{'id': 'sig-employee-credential', 'format': 'vc+sd-jwt', 'path': '$'}]})
    return http('POST', localise(request['response_uri']), form=form)


# --- Kiosk -----------------------------------------------------------------------------
KIOSK = {'Authorization': f'Bearer {TERMINAL_TOKEN}'}


def new_session(action='IN'):
    status, body = http('POST', API + '/verification-sessions', {'action': action}, headers=KIOSK)
    assert status == 201, (status, body)
    return body


def wait_for(session_id, timeout=20):
    deadline = time.monotonic() + timeout
    while True:
        status, body = http('GET', f'{API}/verification-sessions/{session_id}', headers=KIOSK)
        if body.get('state') != 'pending' or time.monotonic() > deadline:
            return status, body
        time.sleep(1)


def clock(wallet, action, present=None):
    """Full kiosk round trip. Returns (final session body, request claims)."""
    session = new_session(action)
    client_id, _, request = read_request(session['qr'])
    vp = present(request, client_id) if present else wallet.present(request['nonce'], client_id)
    status, body = submit(request, vp)
    if status != 200:
        print(f'      direct_post HTTP {status}: {str(body)[:200]}')
    return wait_for(session['id'])[1], request


# --- Portal ----------------------------------------------------------------------------
class Portal:
    def __init__(self, username, password):
        self.jar = CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPSHandler(context=CTX), urllib.request.HTTPCookieProcessor(self.jar))
        if username:
            http('GET', API + '/me', opener=self.opener)  # obtains XSRF-TOKEN
            self.status, self.body = self.call('POST', '/login', {'username': username, 'password': password})

    def xsrf(self):
        for cookie in self.jar:
            if cookie.name == 'XSRF-TOKEN':
                return urllib.parse.unquote(cookie.value)
        return ''

    def call(self, method, path, body=None, csrf=True):
        headers = {'X-XSRF-TOKEN': self.xsrf()} if csrf and method != 'GET' else {}
        return http(method, API + path, body, headers=headers, opener=self.opener)


def unit_by_name(admin, name):
    status, body = admin.call('GET', '/org')
    return next((u for u in body.get('units', []) if u['name'] == name), None)


def ensure_unit_as(portal, name, body):
    """Creates or updates a unit; returns its id (portal must be allowed to)."""
    status, org = portal.call('GET', '/org')
    existing = next((u for u in org.get('units', []) if u['name'] == name), None)
    if existing:
        status, out = portal.call('PUT', f'/org/units/{existing["id"]}', {'name': name, **body})
        check(f'unit "{name}" updated', status == 200, f'{status} {out}')
        return existing['id']
    status, out = portal.call('POST', '/org/units', {'name': name, **body})
    check(f'unit "{name}" created', status == 201, f'{status} {out}')
    return out['id']


def ensure_account(admin, username, body, password=None):
    """The super administrator creates or corrects a test account (role, unit), then signs it in."""
    password = password or DEMO_PASSWORD
    status, users = admin.call('GET', '/users')
    found = next((u for u in users.get('users', []) if u['username'] == username), None)
    if not found:
        status, out = admin.call('POST', '/users', {'username': username, 'password': password, **body})
        check(f'account {username} created', status == 201, f'{status} {out}')
    elif found['role'] != body['role'] or found.get('department_id') != body.get('department_id') or found.get('employee_id') != body.get('employee_id', found.get('employee_id')):
        status, out = admin.call('PUT', f'/users/{found["id"]}', {'display_name': found['display_name'], 'employee_id': found.get('employee_id'), **body})
        check(f'account {username} assigned', status == 200, f'{status} {out}')
    return Portal(username, password)


TEST_MINISTRY = 'TEST Ministry of Testing'


def test_ministry(admin):
    """The synthetic ministry all tests work in (created by the super administrator)."""
    return ensure_unit_as(admin, TEST_MINISTRY, {'kind': 'ministry', 'parent_id': None, 'province': 'Western', 'code': 'TEST-MOT'})


def test_hr(admin, username='test-hr-mot', display_name='Test HR Officer (Testing)'):
    """An HR officer assigned to the test ministry: sees only the test units and staff."""
    return ensure_account(admin, username, {'display_name': display_name, 'role': 'hr', 'department_id': test_ministry(admin)})


def main():
    status, _ = http('GET', BASE + '/attendance/api/healthz')
    if not check('attendance API reachable through gateway', status == 200, status):
        raise SystemExit(1)

    # Terminal authentication
    status, _ = http('POST', API + '/verification-sessions', {'action': 'IN'})
    check('kiosk without token refused (401)', status == 401, status)
    status, _ = http('POST', API + '/verification-sessions', {'action': 'IN'}, headers={'Authorization': 'Bearer ' + 'x' * 43})
    check('kiosk with unknown token refused (401)', status == 401, status)
    status, body = http('GET', API + '/terminal', headers=KIOSK)
    check('registered kiosk identified', status == 200 and body.get('site'), body)
    status, _ = http('POST', API + '/verification-sessions', {'action': 'SIDEWAYS'}, headers=KIOSK)
    check('invalid action rejected (422)', status == 422, status)

    claims = siglib.eligible_claims('SIG-TEST-001')
    wallet = Wallet()
    wallet.receive(claims)
    check('software wallet holds a holder-bound credential', wallet.credential and wallet.credential.count('~') >= 5)

    # Request object
    session = new_session('IN')
    check('session QR is openid4vp:// with the verifier DID as client_id',
          session['qr'].startswith('openid4vp://authorize?') and urllib.parse.quote(IDS['SIG_VERIFY_DID'], safe='') in session['qr'], session['qr'])
    check('session QR carries no employee data', 'SIG-TEST' not in session['qr'] and 'nonce' not in session['qr'])
    check('session lifetime is short (<= 60 s)', 0 < session['seconds_left'] <= 60, session)
    client_id, request_uri, request = read_request(session['qr'])
    check('request object signed by verifier for this client_id', request.get('client_id') == client_id == IDS['SIG_VERIFY_DID'], request)
    pd = request.get('presentation_definition', {})
    check('request asks only for the SIG employee credential (vc+sd-jwt)',
          'vc+sd-jwt' in json.dumps(pd) and siglib.load_definition()['sdJwtVct'] in json.dumps(pd), pd)
    status, body = http('GET', f'{API}/verification-sessions/{session["id"]}', headers=KIOSK)
    check('session pending before the wallet responds', body.get('state') == 'pending', body)

    # Happy path
    vp = wallet.present(request['nonce'], client_id)
    status, body = submit(request, vp)
    check('verifier accepts direct_post', status == 200, f'{status} {body}')
    status, body = wait_for(session['id'])
    check('clock IN recorded', body.get('state') == 'completed' and body.get('event_type') == 'IN', body)
    check('kiosk shows only name and local time',
          set(body) <= {'id', 'action', 'state', 'expires_at', 'seconds_left', 'duplicate', 'display_name', 'recorded_at_local', 'event_type'}
          and body.get('display_name') == claims['full_name'], body)
    again = wait_for(session['id'])[1]
    check('session consumed exactly once (second poll unchanged)',
          {k: v for k, v in again.items() if k != 'seconds_left'} == {k: v for k, v in body.items() if k != 'seconds_left'}, again)

    # Replay of the same presentation into a new session
    session2 = new_session('OUT')
    _, _, request2 = read_request(session2['qr'])
    submit(request2, vp)
    _, body = wait_for(session2['id'])
    check('replayed presentation refused (nonce)', body.get('state') == 'failed' and body.get('failure_code') == 'NONCE_MISMATCH', body)

    # Wrong audience
    body, _ = clock(wallet, 'OUT', lambda req, cid: wallet.present(req['nonce'], 'did:web:evil.example'))
    check('presentation for another verifier refused (aud)', body.get('failure_code') == 'AUDIENCE_MISMATCH', body)

    # Duplicate IN inside the window
    body, _ = clock(wallet, 'IN')
    check('repeated IN within window not duplicated', body.get('state') == 'completed' and body.get('duplicate') is True, body)

    # Clock OUT
    body, _ = clock(wallet, 'OUT')
    check('clock OUT recorded', body.get('state') == 'completed' and body.get('event_type') == 'OUT' and not body.get('duplicate'), body)

    # Forged credential: same claims and iss, self-signed key and certificate
    forger = ec.generate_private_key(ec.SECP256R1())
    name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, 'Forged SIG Issuer')])
    cert = (x509.CertificateBuilder().subject_name(name).issuer_name(name).public_key(forger.public_key())
            .serial_number(x509.random_serial_number())
            .not_valid_before(datetime.datetime.now(datetime.timezone.utc) - datetime.timedelta(days=1))
            .not_valid_after(datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(days=30))
            .sign(forger, hashes.SHA256()))
    genuine_payload = json.loads(siglib.b64url_decode(wallet.credential.split('~')[0].split('.')[1]))
    disclosures = [p for p in wallet.credential.split('~')[1:] if p]
    forged_jwt = sign_es256(forger, {'alg': 'ES256', 'typ': 'vc+sd-jwt',
                                     'x5c': [base64.b64encode(cert.public_bytes(serialization.Encoding.DER)).decode()]},
                            genuine_payload)
    forged = forged_jwt + '~' + '~'.join(disclosures) + '~'
    body, _ = clock(wallet, 'IN', lambda req, cid: wallet.present(req['nonce'], cid, credential=forged))
    check('credential signed by an untrusted key refused', body.get('state') == 'failed'
          and body.get('failure_code') in ('ISSUER_UNTRUSTED', 'VERIFIER_REJECTED'), body)

    # Officer no longer active: credential issued directly (bypassing the registry
    # adapter, to simulate an employee who left after issuance).
    inactive = Wallet()
    inactive.receive({**claims, 'employee_id': 'SIG-TEST-002', 'full_name': 'Example Officer Two'})
    body, _ = clock(inactive, 'IN')
    check('inactive employee refused despite valid credential', body.get('failure_code') == 'EMPLOYEE_INELIGIBLE', body)

    # Wallet declines
    session = new_session('IN')
    _, _, request = read_request(session['qr'])
    submit(request, error='access_denied')
    _, body = wait_for(session['id'])
    check('wallet decline records nothing', body.get('state') == 'failed' and body.get('failure_code') == 'WALLET_DECLINED', body)

    # --- Portal -------------------------------------------------------------------------
    anon = Portal('officer1', 'wrong-password')
    check('wrong password refused', anon.status == 422, anon.status)
    no_csrf = Portal(None, None)
    status, _ = no_csrf.call('POST', '/login', {'username': 'officer1', 'password': DEMO_PASSWORD}, csrf=False)
    check('login without CSRF token refused (419)', status == 419, status)

    officer = Portal('officer1', DEMO_PASSWORD)
    check('officer signs in', officer.status == 200 and officer.body['user']['role'] == 'officer', officer.body)
    status, body = officer.call('GET', '/me/attendance')
    today = body['days'][-1] if body and body.get('days') else {}
    kinds = [e['type'] for e in today.get('events', [])]
    check("officer sees today's IN and OUT", 'IN' in kinds and 'OUT' in kinds, today)
    status, _ = officer.call('GET', '/reports/attendance')
    check('officer cannot open organisation reports (403)', status == 403, status)
    status, _ = officer.call('GET', '/terminals')
    check('officer cannot administer terminals (403)', status == 403, status)

    local_now = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=11)))
    proposed = (local_now - datetime.timedelta(minutes=30)).strftime('%Y-%m-%dT%H:%M')
    status, body = officer.call('POST', '/corrections', {'kind': 'add', 'proposed_event_type': 'IN', 'proposed_occurred_at': proposed,
                                                         'reason': 'Test: phone battery was flat at arrival'})
    check('officer requests a correction', status == 201, f'{status} {body}')
    correction_id = body.get('id') if isinstance(body, dict) else None
    status, _ = officer.call('POST', f'/corrections/{correction_id}/decision', {'decision': 'approve'})
    check('officer cannot decide corrections (403)', status == 403, status)

    supervisor = Portal('supervisor1', DEMO_PASSWORD)
    status, body = supervisor.call('GET', '/corrections?status=pending')
    mine = [c for c in (body or {}).get('requests', []) if c['id'] == correction_id]
    check('supervisor sees the request in their queue', mine and mine[0]['can_decide'], body)
    status, body = supervisor.call('POST', f'/corrections/{correction_id}/decision', {'decision': 'approve'})
    check('supervisor approves', status == 200 and body.get('status') == 'approved', f'{status} {body}')
    status, body = supervisor.call('POST', f'/corrections/{correction_id}/decision', {'decision': 'reject', 'note': 'late'})
    check('decision cannot be repeated (409)', status == 409, status)
    status, body = supervisor.call('GET', '/reports/attendance?employee_id=SIG-TEST-001')
    row = body['days'][-1] if body and body.get('days') else {}
    check('report shows the correction as a separate event and flags it',
          any(e['source'] == 'correction' for e in row.get('events', [])) and 'manual_or_corrected' in row.get('flags', []), row)

    status, body = supervisor.call('POST', '/manual-events', {'employee_id': 'SIG-TEST-001', 'event_type': 'OUT',
                                                              'occurred_at': local_now.strftime('%Y-%m-%dT%H:%M'),
                                                              'site_id': 1, 'reason': 'Test: no phone today'})
    check('supervisor records a manual entry', status == 201, f'{status} {body}')

    hr = Portal('hr1', DEMO_PASSWORD)
    status, body = hr.call('GET', '/reports/attendance.csv')
    check('HR exports CSV', status == 200 and isinstance(body, str) and body.startswith('date,employee_id'), str(body)[:80])

    admin = Portal('admin', ENV['ATTENDANCE_ADMIN_PASSWORD'])
    status, body = admin.call('GET', '/audit?action=session.')
    actions = {e['action'] for e in (body or {}).get('events', [])}
    check('audit trail records completed and failed sessions', {'session.completed', 'session.failed'} <= actions, actions)
    blob = json.dumps(body)
    check('audit trail holds no credential material', 'eyJ' not in blob and '~' not in blob)

    print(f'\n{"All checks passed" if not failures else f"{len(failures)} check(s) failed"}')
    raise SystemExit(1 if failures else 0)


if __name__ == '__main__':
    main()
