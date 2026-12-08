"""Shared helpers for SIG development scripts (loopback gateway only)."""
import base64
import csv
import json
from pathlib import Path
import ssl
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
BASE = 'https://localhost:9443'
CONFIG_DIR = ROOT / 'deploy/config'
CREDENTIAL_DEFINITION = CONFIG_DIR / 'credentials/sig-employee-sd-jwt.json'
REGISTRY = CONFIG_DIR / 'employees.csv'
# Registry columns mapped to credential claim names. Employment status is checked
# at issuance time and deliberately not placed in the credential.
CLAIM_COLUMNS = {
    'employee_id': 'id',
    'full_name': 'fullName',
    'organisation': 'organisation',
    'division': 'division',
    'department': 'department',
}

_context = ssl.create_default_context(cafile=str(ROOT / '.local/tls/server.crt'))


def request(method, path, body=None, form=None, token=None):
    """Return (HTTP status, decoded JSON or text) without raising on HTTP errors."""
    url = path if path.startswith('https://') else BASE + path
    headers = {'Accept': 'application/json'}
    data = None
    if form is not None:
        data = urllib.parse.urlencode(form).encode()
        headers['Content-Type'] = 'application/x-www-form-urlencoded'
    elif body is not None:
        data = json.dumps(body).encode()
        headers['Content-Type'] = 'application/json'
    if token:
        headers['Authorization'] = f'Bearer {token}'
    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, context=_context, timeout=30) as response:
            status, raw = response.status, response.read()
    except urllib.error.HTTPError as exc:
        status, raw = exc.code, exc.read()
    try:
        return status, json.loads(raw)
    except ValueError:
        return status, raw.decode(errors='replace')


def has_errors(status, payload):
    """Certify sometimes reports errors in an HTTP 200 body."""
    if status >= 400:
        return True
    return isinstance(payload, dict) and bool(payload.get('errors') or payload.get('error'))


def b64url(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b'=').decode()


def b64url_decode(text: str) -> bytes:
    return base64.urlsafe_b64decode(text + '=' * (-len(text) % 4))


def load_definition():
    return json.loads(CREDENTIAL_DEFINITION.read_text())


def load_registry():
    with REGISTRY.open(newline='') as handle:
        return {row['id']: row for row in csv.DictReader(handle)}


class NotEligible(Exception):
    pass


def eligible_claims(employee_id):
    """Registry adapter: return minimal claims for an active employee only."""
    record = load_registry().get(employee_id)
    if record is None:
        raise NotEligible(f'{employee_id} is not in the registry')
    if record.get('employmentStatus', '').strip().lower() != 'active':
        raise NotEligible(f'{employee_id} is not an active employee')
    claims = {claim: (record.get(column) or '').strip() for claim, column in CLAIM_COLUMNS.items()}
    missing = [claim for claim, value in claims.items() if not value]
    if missing:
        raise NotEligible(f'{employee_id} is missing required attributes: {", ".join(missing)}')
    return claims


def create_offer(claims, expires_in=300, tx_code=None, config_id=None):
    """Push claims to Certify and return the openid-credential-offer:// URI."""
    body = {
        'credential_configuration_id': config_id or load_definition()['credentialConfigKeyId'],
        'claims': claims,
        'expires_in': expires_in,
    }
    if tx_code:
        body['tx_code'] = tx_code
    status, payload = request('POST', '/v1/certify/pre-authorized-data', body)
    if has_errors(status, payload) or 'credential_offer_uri' not in payload:
        raise RuntimeError(f'Offer creation failed (HTTP {status}): {payload}')
    return payload['credential_offer_uri']
