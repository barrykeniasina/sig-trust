#!/usr/bin/env python3
"""Check local TLS, service readiness and metadata, not wallet interoperability.

With --public, also check the Cloudflare hostnames: wallet-facing paths must work
and management paths must be refused.
"""
import argparse
import json
import time
import urllib.error
import urllib.request

import siglib

parser = argparse.ArgumentParser()
parser.add_argument('--wait', type=int, default=0, help='Seconds to wait for service readiness')
parser.add_argument('--public', action='store_true', help='Also check the public hostnames')
args = parser.parse_args()
ids = siglib.env()
deadline = time.monotonic() + args.wait


def expect(url, check, method='GET'):
    while True:
        try:
            status, body = siglib.request(method, url)
            assert check(status, body), f'HTTP {status}: {str(body)[:200]}'
            print(f'PASS {status} {method} {url}', flush=True)
            return
        except (AssertionError, OSError, KeyError, TypeError) as exc:
            if time.monotonic() >= deadline:
                raise SystemExit(f'FAIL {method} {url}: {exc}') from exc
            time.sleep(2)


ok = lambda status, body: status == 200
expect('/healthz', ok)
expect('/v1/certify/actuator/health', lambda s, b: s == 200 and b.get('status') == 'UP')
expect('/v1/verify/actuator/health', lambda s, b: s == 200 and b.get('status') == 'UP')
expect('/.well-known/openid-credential-issuer',
       lambda s, b: s == 200 and b['credential_issuer'] == ids['SIG_ISSUER_URL'])
expect('/.well-known/did.json', lambda s, b: s == 200 and b['id'] == ids['SIG_ISSUER_DID'])
expect('/v1/verify/did.json', lambda s, b: s == 200 and b['id'] == ids['SIG_VERIFY_DID'])
expect('/', ok)
expect('/issuer/healthz', ok)
expect('/attendance/api/healthz', lambda s, b: s == 200 and b.get('status') == 'ok')
expect('/attendance/', ok)

# The loopback HTTP origins behind the tunnel must never serve attendance, and the
# verifier must not hand out results by transaction ID publicly.
for port, host in ((9080, 'trust-issuer.support-si.quest'), (9081, 'trust-verify.support-si.quest')):
    for path in ('/attendance/', '/attendance/api/healthz', '/attendance/api/v1/verification-sessions',
                 '/v1/verify/vp-result/txn_x', '/v1/verify/v2/vp-results/txn_x'):
        status, _ = siglib.request_origin(port, host, path)
        if status not in (403, 404, 405):
            raise SystemExit(f'FAIL {host} origin :{port}{path} returned {status}')
        print(f'PASS {status} origin {host}{path} refused', flush=True)

# SIG Trust Wallet settings ("Mimoto" subset) on the issuer origin only.
for path, allowed in (('/v1/mimoto/allProperties', True), ('/v1/mimoto/issuers', True),
                      ('/v1/mimoto/verifiers', True), ('/v1/mimoto/credentialshare/download', False)):
    status, raw = siglib.request_origin(9080, 'trust-issuer.support-si.quest', path)
    try:
        body = json.loads(raw)
    except ValueError:
        body = None
    if (status == 200) != allowed or (allowed and not (isinstance(body, dict) and 'response' in body)):
        raise SystemExit(f'FAIL wallet settings :9080{path} returned {status}')
    print(f'PASS {status} wallet settings {path} {"served" if allowed else "refused"}', flush=True)
status, _ = siglib.request_origin(9081, 'trust-verify.support-si.quest', '/v1/mimoto/issuers')
if status not in (403, 404):
    raise SystemExit(f'FAIL trust-verify origin serves wallet settings ({status})')
print(f'PASS {status} wallet settings not on trust-verify', flush=True)

# Demo origin for trust-attendance (Cloudflare Access in front): attendance only.
demo = 'trust-attendance.support-si.quest'
for path, allowed in (('/attendance/', True), ('/attendance/api/healthz', True), ('/issuer/', False),
                      ('/v1/verify/did.json', False), ('/v1/certify/pre-authorized-data', False)):
    status, _ = siglib.request_origin(9082, demo, path)
    if (status == 200) != allowed:
        raise SystemExit(f'FAIL {demo} origin :9082{path} returned {status}')
    print(f'PASS {status} origin {demo}{path} {"served" if allowed else "refused"}', flush=True)

if args.public:
    issuer, verifier = ids['SIG_ISSUER_URL'], ids['SIG_VERIFY_URL']
    if 'localhost' in issuer + verifier:
        raise SystemExit('FAIL --public: .env identifiers are still localhost')
    expect(f'{issuer}/.well-known/openid-credential-issuer',
           lambda s, b: s == 200 and b['credential_issuer'] == issuer)
    expect(f'{issuer}/.well-known/oauth-authorization-server',
           lambda s, b: s == 200 and b['issuer'] == issuer)
    expect(f'{issuer}/.well-known/did.json', lambda s, b: s == 200 and b['id'] == ids['SIG_ISSUER_DID'])
    expect(f'{issuer}/v1/certify/.well-known/jwks.json', lambda s, b: s == 200 and 'keys' in b)
    expect(f'{verifier}/v1/verify/did.json', lambda s, b: s == 200 and b['id'] == ids['SIG_VERIFY_DID'])
    expect(f'{verifier}/', ok)
    denied = lambda s, b: s in (403, 404, 405)
    for path in ('/v1/certify/pre-authorized-data', '/v1/certify/credential-configurations',
                 '/v1/certify/ledger-search', '/v1/certify/actuator/health',
                 '/v1/certify/swagger-ui/index.html', '/v1/verify/actuator/health'):
        expect(issuer + path, denied, 'POST' if 'pre-authorized' in path else 'GET')
    for path in ('/v1/verify/actuator/health', '/v1/verify/v3/api-docs',
                 '/v1/certify/credential-configurations', '/issuer/login'):
        expect(verifier + path, denied)
    expect(issuer + '/issuer/login', denied)
    # The demo hostname must answer with a Cloudflare Access login, never the app itself.
    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *a, **k):
            return None
    try:
        urllib.request.build_opener(NoRedirect).open(urllib.request.Request(
            f'https://{demo}/attendance/', headers={'User-Agent': 'sig-dev-checks/1.0'}), timeout=15)
        raise SystemExit(f'FAIL https://{demo}/attendance/ is served without Cloudflare Access')
    except urllib.error.HTTPError as exc:
        location = exc.headers.get('Location', '')
        if exc.code in (302, 303) and 'cloudflareaccess.com' in location:
            print(f'PASS {exc.code} https://{demo}/attendance/ requires Cloudflare Access', flush=True)
        else:
            raise SystemExit(f'FAIL https://{demo}/attendance/: HTTP {exc.code} {location[:80]}')
