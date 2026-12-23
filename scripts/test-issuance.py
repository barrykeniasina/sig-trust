#!/usr/bin/env python3
"""Phase 1B end-to-end issuance test using a synthetic software holder.

Acts as an OpenID4VCI wallet against the loopback gateway: offer -> metadata ->
token -> holder-bound credential request, then verifies the SD-JWT signature,
holder binding, validity and disclosures. Also checks rejection cases. This proves
issuer behaviour only; it does not prove Inji Wallet or Inji Verify compatibility.
"""
import base64
import hashlib
import json
import time
import urllib.parse

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.hazmat.primitives.asymmetric.utils import (
    decode_dss_signature, encode_dss_signature)

import siglib

failures = []


def check(name, condition, detail=''):
    print(f'{"PASS" if condition else "FAIL"} {name}' + (f' — {detail}' if detail and not condition else ''))
    if not condition:
        failures.append(name)
    return condition


class Holder:
    """Software holder key (P-256), identified as did:jwk."""

    def __init__(self):
        self.key = ec.generate_private_key(ec.SECP256R1())
        numbers = self.key.public_key().public_numbers()
        self.jwk = {'kty': 'EC', 'crv': 'P-256',
                    'x': siglib.b64url(numbers.x.to_bytes(32, 'big')),
                    'y': siglib.b64url(numbers.y.to_bytes(32, 'big'))}
        self.did = 'did:jwk:' + siglib.b64url(json.dumps(self.jwk, separators=(',', ':')).encode())

    def proof(self, audience, nonce):
        header = {'alg': 'ES256', 'typ': 'openid4vci-proof+jwt', 'jwk': self.jwk}
        # Certify allows no clock skew; backdate slightly for host/VM clock differences.
        claims = {'aud': audience, 'nonce': nonce, 'iat': int(time.time()) - 5}
        signing_input = '.'.join(siglib.b64url(json.dumps(part).encode()) for part in (header, claims))
        r, s = decode_dss_signature(self.key.sign(signing_input.encode(), ec.ECDSA(hashes.SHA256())))
        return signing_input + '.' + siglib.b64url(r.to_bytes(32, 'big') + s.to_bytes(32, 'big'))


def fetch_offer(offer_uri):
    query = urllib.parse.parse_qs(urllib.parse.urlparse(offer_uri).query)
    status, offer = siglib.request('GET', query['credential_offer_uri'][0])
    return status, offer


def token(pre_auth_code, tx_code=None):
    form = {'grant_type': 'urn:ietf:params:oauth:grant-type:pre-authorized_code',
            'pre-authorized_code': pre_auth_code}
    if tx_code:
        form['tx_code'] = tx_code
    return siglib.request('POST', token_endpoint, form=form)


def verify_es256(signing_input, signature, public_key):
    raw = siglib.b64url_decode(signature)
    der = encode_dss_signature(int.from_bytes(raw[:32], 'big'), int.from_bytes(raw[32:], 'big'))
    try:
        public_key.verify(der, signing_input.encode(), ec.ECDSA(hashes.SHA256()))
        return True
    except Exception:
        return False


definition = siglib.load_definition()
config_id, vct = definition['credentialConfigKeyId'], definition['sdJwtVct']

# --- Discovery -------------------------------------------------------------------
_, issuer_meta = siglib.request('GET', '/.well-known/openid-credential-issuer')
check('issuer metadata lists employee configuration',
      config_id in issuer_meta.get('credential_configurations_supported', {}), issuer_meta)
issuer_id = issuer_meta['credential_issuer']
credential_endpoint = issuer_meta['credential_endpoint']
as_url = issuer_meta.get('authorization_servers', [issuer_id])[0]
status, as_meta = siglib.request('GET', as_url.rstrip('/') + '/.well-known/oauth-authorization-server')
check('authorization server metadata reachable at advertised location', status == 200, as_meta)
token_endpoint = as_meta.get('token_endpoint', '') if isinstance(as_meta, dict) else ''
check('pre-authorized grant advertised',
      'urn:ietf:params:oauth:grant-type:pre-authorized_code' in as_meta.get('grant_types_supported', []),
      as_meta)

# --- Registry adapter eligibility -----------------------------------------------
for employee, label in (('SIG-TEST-002', 'inactive'), ('SIG-UNKNOWN', 'unknown')):
    try:
        siglib.eligible_claims(employee)
        check(f'{label} employee refused by registry adapter', False)
    except siglib.NotEligible:
        check(f'{label} employee refused by registry adapter', True)

claims = siglib.eligible_claims('SIG-TEST-001')
try:
    siglib.create_offer({**claims, 'salary': '1'})
    check('unknown claim rejected by issuer', False)
except RuntimeError as exc:
    check('unknown claim rejected by issuer', 'unknown_claims' in str(exc), exc)

# --- Wrong transaction code burns the offer --------------------------------------
_, offer = fetch_offer(siglib.create_offer(claims, tx_code='123456'))
code = offer['grants']['urn:ietf:params:oauth:grant-type:pre-authorized_code']['pre-authorized_code']
status, body = token(code, '654321')
check('wrong transaction code rejected', siglib.has_errors(status, body) or 'access_token' not in body, body)
status, body = token(code, '123456')
check('offer unusable after a failed attempt', 'access_token' not in body, body)

# --- Happy path ------------------------------------------------------------------
tx_code = '482913'
offer_uri = siglib.create_offer(claims, expires_in=120, tx_code=tx_code)
check('offer URI uses openid-credential-offer scheme', offer_uri.startswith('openid-credential-offer://'))
status, offer = fetch_offer(offer_uri)
grant = offer.get('grants', {}).get('urn:ietf:params:oauth:grant-type:pre-authorized_code', {})
check('offer names issuer and configuration',
      offer.get('credential_issuer') == issuer_id and offer.get('credential_configuration_ids') == [config_id], offer)
check('offer requires a transaction code', bool(grant.get('tx_code')), offer)
check('offer contains no employee claims', 'SIG-TEST-001' not in json.dumps(offer), offer)

status, tok = token(grant['pre-authorized_code'], tx_code)
check('token issued for valid code', 'access_token' in tok and 'c_nonce' in tok, tok)
status, replay = token(grant['pre-authorized_code'], tx_code)
check('pre-authorized code is single use', 'access_token' not in replay, replay)

holder = Holder()
bad = siglib.request('POST', credential_endpoint, {
    'format': 'vc+sd-jwt', 'vct': vct,
    'proof': {'proof_type': 'jwt', 'jwt': holder.proof(issuer_id, 'wrong-nonce')}}, token=tok['access_token'])
check('proof with wrong nonce rejected', 'credential' not in bad[1], bad)
status, cred = siglib.request('POST', credential_endpoint, {
    'format': 'vc+sd-jwt', 'vct': vct,
    'proof': {'proof_type': 'jwt', 'jwt': holder.proof(issuer_id, tok['c_nonce'])}}, token=tok['access_token'])
if not check('credential issued', isinstance(cred, dict) and 'credential' in cred, cred):
    raise SystemExit(f'{len(failures)} check(s) failed')

# --- Credential verification -----------------------------------------------------
sd_jwt = cred['credential']
issuer_jwt, *disclosures = [part for part in sd_jwt.split('~') if part]
header_b64, payload_b64, signature = issuer_jwt.split('.')
header = json.loads(siglib.b64url_decode(header_b64))
payload = json.loads(siglib.b64url_decode(payload_b64))
check('header alg ES256 and typ vc+sd-jwt',
      header.get('alg') == 'ES256' and header.get('typ') == 'vc+sd-jwt', header)
leaf = x509.load_der_x509_certificate(base64.b64decode(header["x5c"][0])) if header.get('x5c') else None
check('issuer certificate included (x5c)', leaf is not None, header)
if leaf is not None:
    check('issuer signature valid', verify_es256(f'{header_b64}.{payload_b64}', signature, leaf.public_key()))
    tampered = siglib.b64url(json.dumps({**payload, 'vct': 'forged'}).encode())
    check('tampered payload fails signature check',
          not verify_es256(f'{header_b64}.{tampered}', signature, leaf.public_key()))
check('iss and vct correct', payload.get('iss') == issuer_id and payload.get('vct') == vct, payload)
check('holder binding is the proof key', payload.get('cnf', {}).get('kid') == holder.did, payload.get('cnf'))
now = time.time()
iat, exp = payload.get('iat'), payload.get('exp')
check('iat/exp numeric and current', isinstance(iat, int) and isinstance(exp, int)
      and abs(iat - now) < 300 and 360 * 86400 < exp - iat <= 366 * 86400, f'iat={iat} exp={exp}')

disclosed = {}
digests = set(payload.get('_sd', []))
for disclosure in disclosures:
    salt, name, value = json.loads(siglib.b64url_decode(disclosure))
    digest = siglib.b64url(hashlib.sha256(disclosure.encode()).digest())
    check(f'disclosure {name} bound to signed digest', digest in digests)
    disclosed[name] = value
check('all claims selectively disclosable with registry values', disclosed == claims, disclosed)
check('no claim values in clear payload',
      not any(str(v) in json.dumps(payload) for v in claims.values()), payload)
check('employment status not embedded', 'employmentStatus' not in sd_jwt and 'active' not in disclosed.values())


# --- Template escaping: names with quotes, backslashes and non-ASCII ---------------
tricky = {**claims, 'full_name': 'Mary O\'Neil "Tester" \\ Tūpou'}
_, offer = fetch_offer(siglib.create_offer(tricky))
_, tok = token(offer['grants']['urn:ietf:params:oauth:grant-type:pre-authorized_code']['pre-authorized_code'])
_, cred = siglib.request('POST', credential_endpoint, {
    'format': 'vc+sd-jwt', 'vct': vct,
    'proof': {'proof_type': 'jwt', 'jwt': holder.proof(issuer_id, tok.get('c_nonce', ''))}},
    token=tok.get('access_token'))
values = {}
if isinstance(cred, dict) and 'credential' in cred:
    for disclosure in [p for p in cred['credential'].split('~') if p][1:]:
        _, name, value = json.loads(siglib.b64url_decode(disclosure))
        values[name] = value
check('special characters survive templating', values == tricky, values or cred)


# --- Officer photo: the card picture in SIG Identity (about 20 KB, as CredentialPhoto) -----
face = 'data:image/jpeg;base64,' + base64.b64encode(b'\xff\xd8' + bytes(range(256)) * 60 + b'\xff\xd9').decode()
with_face = {**claims, 'face': face}
_, offer = fetch_offer(siglib.create_offer(with_face))
_, tok = token(offer['grants']['urn:ietf:params:oauth:grant-type:pre-authorized_code']['pre-authorized_code'])
_, cred = siglib.request('POST', credential_endpoint, {
    'format': 'vc+sd-jwt', 'vct': vct,
    'proof': {'proof_type': 'jwt', 'jwt': holder.proof(issuer_id, tok.get('c_nonce', ''))}},
    token=tok.get('access_token'))
values = {}
if isinstance(cred, dict) and 'credential' in cred:
    issuer_part = cred['credential'].split('~')[0]
    for disclosure in [p for p in cred['credential'].split('~') if p][1:]:
        _, name, value = json.loads(siglib.b64url_decode(disclosure))
        values[name] = value
    check('photo not in the clear payload', face[40:80] not in issuer_part)
check('photo issued as a selectively disclosed claim', values == with_face,
      {k: (v[:40] + '...' if isinstance(v, str) and len(v) > 40 else v) for k, v in values.items()} or cred)

print(f'\n{"All checks passed" if not failures else f"{len(failures)} check(s) failed"}')
raise SystemExit(1 if failures else 0)
