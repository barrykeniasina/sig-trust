#!/usr/bin/env python3
"""Generate local-only development secrets and keys once, without replacing them."""
import base64
import os
from pathlib import Path
import secrets
import subprocess

ROOT = Path(__file__).resolve().parents[1]
os.chdir(ROOT)
os.umask(0o077)
for folder in ('.local/keys', '.local/tls'):
    Path(folder).mkdir(parents=True, exist_ok=True)
env_path = Path('.env')
if not env_path.exists():
    values = {key: secrets.token_hex(24) for key in (
        'POSTGRES_PASSWORD', 'CERTIFY_KEYSTORE_PASSWORD', 'VERIFY_KEYSTORE_PASSWORD')}
    values.update(SIG_ISSUER_URL='https://localhost:9443', SIG_VERIFY_URL='https://localhost:9443')
    env_path.write_text(''.join(f'{key}={value}\n' for key, value in values.items()))
values = dict(line.split('=', 1) for line in env_path.read_text().splitlines()
              if line and not line.startswith('#'))
# Secrets added after the first release are appended without touching existing ones.
generators = {
    'ISSUER_PORTAL_PASSWORD': lambda: secrets.token_urlsafe(18),
    'ISSUER_PORTAL_SECRET': lambda: secrets.token_urlsafe(32),
    # Phase 2 attendance. SQL Server requires upper, lower, digit and symbol characters.
    'ATTENDANCE_DB_PASSWORD': lambda: 'Sa1#' + secrets.token_hex(20),
    'ATTENDANCE_APP_KEY': lambda: 'base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
    'ATTENDANCE_ADMIN_PASSWORD': lambda: secrets.token_urlsafe(18),
    'ATTENDANCE_DEMO_PASSWORD': lambda: secrets.token_urlsafe(12),
    'ATTENDANCE_DEV_TERMINAL_TOKEN': lambda: secrets.token_urlsafe(32),
}
missing = [key for key in generators if key not in values]
if missing:
    with env_path.open('a') as handle:
        for key in missing:
            values[key] = generators[key]()
            handle.write(f'{key}={values[key]}\n')
for key in ('POSTGRES_PASSWORD', 'CERTIFY_KEYSTORE_PASSWORD', 'VERIFY_KEYSTORE_PASSWORD'):
    if not values.get(key) or values[key] == 'generated-by-bootstrap':
        raise SystemExit(f'{key} must be generated, not copied from .env.example')

def run(*args, env=None):
    subprocess.run(args, check=True, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)

if not Path('.local/tls/server.crt').exists():
    run('openssl', 'req', '-x509', '-newkey', 'rsa:3072', '-nodes', '-days', '90',
        '-subj', '/CN=localhost/O=SIG Development',
        '-addext', 'subjectAltName=DNS:localhost,IP:127.0.0.1',
        '-keyout', '.local/tls/server.key', '-out', '.local/tls/server.crt')
if not Path('.local/keys/verify.p12').exists():
    run('openssl', 'genpkey', '-algorithm', 'ED25519', '-out', '.local/keys/verify.key')
    run('openssl', 'req', '-new', '-x509', '-key', '.local/keys/verify.key', '-days', '365',
        '-subj', '/CN=SIG Development Verifier', '-out', '.local/keys/verify.crt')
    child_env = {**os.environ, 'SIG_P12_PASSWORD': values['VERIFY_KEYSTORE_PASSWORD']}
    run('openssl', 'pkcs12', '-export', '-inkey', '.local/keys/verify.key',
        '-in', '.local/keys/verify.crt', '-name', 'sig-dev-verifier',
        '-out', '.local/keys/verify.p12', '-passout', 'env:SIG_P12_PASSWORD', env=child_env)
print('Local development configuration ready. Existing secrets and keys preserved.')
