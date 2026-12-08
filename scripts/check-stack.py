#!/usr/bin/env python3
"""Check local TLS, service readiness and metadata, not wallet interoperability."""
import json
import argparse
from pathlib import Path
import ssl
import time
import urllib.request
import urllib.error

root = Path(__file__).resolve().parents[1]
context = ssl.create_default_context(cafile=str(root / '.local/tls/server.crt'))
base = 'https://localhost:9443'
parser = argparse.ArgumentParser()
parser.add_argument('--wait', type=int, default=0, help='Seconds to wait for service readiness')
deadline = time.monotonic() + parser.parse_args().wait
for path in ('/healthz', '/v1/certify/actuator/health', '/v1/verify/actuator/health',
             '/.well-known/openid-credential-issuer', '/v1/verify/did.json', '/'):
    while True:
        try:
            with urllib.request.urlopen(base + path, context=context, timeout=10) as response:
                body = response.read()
                if path.endswith('/health'):
                    assert json.loads(body).get('status') == 'UP', body
                elif path.endswith('openid-credential-issuer'):
                    assert json.loads(body)['credential_issuer'] == base, body
                elif path.endswith('did.json'):
                    assert json.loads(body)['id'] == 'did:web:localhost%3A9443:v1:verify', body
                print(f'PASS {response.status} {path}', flush=True)
                break
        except (urllib.error.URLError, AssertionError) as exc:
            if time.monotonic() >= deadline:
                raise SystemExit(f'FAIL {path}: {exc}') from exc
            time.sleep(2)
