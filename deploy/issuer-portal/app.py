"""SIG Trust Issuer portal (development).

Operator web app for the OpenID4VCI pre-authorized flow: reads the synthetic HR
registry, refuses ineligible employees, asks Certify for a short-lived offer and shows
it as a QR code with a separately displayed transaction code. Served only on the
loopback gateway (https://localhost:9443/issuer/) because Certify's offer API is
unauthenticated. Single operator login; real deployments need SSO, approval and
separation of duties (see the implementation plan).
"""
import csv
import hmac
import json
import os
import secrets
import time
import urllib.error
import urllib.request
from datetime import datetime, timezone
from functools import wraps
from pathlib import Path

import segno
from flask import (Flask, abort, flash, redirect, render_template, request, session,
                   url_for)

CERTIFY = os.environ.get('CERTIFY_INTERNAL_URL', 'http://certify:8090/v1/certify')
REGISTRY = Path(os.environ.get('REGISTRY_CSV', '/config/employees.csv'))
DEFINITION = Path(os.environ.get('CREDENTIAL_DEFINITION', '/config/credentials/sig-employee-sd-jwt.json'))
AUDIT = Path(os.environ.get('AUDIT_LOG', '/data/audit.jsonl'))
OPERATOR = os.environ.get('ISSUER_PORTAL_USER', 'operator')
PASSWORD = os.environ['ISSUER_PORTAL_PASSWORD']
EXPIRY_CHOICES = (300, 600, 900)
CLAIM_COLUMNS = {
    'employee_id': 'id', 'full_name': 'fullName', 'organisation': 'organisation',
    'division': 'division', 'department': 'department',
}

app = Flask(__name__)
app.config.update(
    SECRET_KEY=os.environ['ISSUER_PORTAL_SECRET'],
    SESSION_COOKIE_SECURE=True,
    SESSION_COOKIE_HTTPONLY=True,
    SESSION_COOKIE_SAMESITE='Strict',
    PERMANENT_SESSION_LIFETIME=8 * 3600,
)


@app.context_processor
def environment_name():
    return {'env_name': os.environ.get('PORTAL_ENV_NAME', 'Development')}


_failed_logins = []


def config_id():
    return json.loads(DEFINITION.read_text())['credentialConfigKeyId']


def registry():
    with REGISTRY.open(newline='') as handle:
        rows = list(csv.DictReader(handle))
    for row in rows:
        row['eligible'], row['reason'] = eligibility(row)
    return rows


def eligibility(row):
    if (row.get('employmentStatus') or '').strip().lower() != 'active':
        return False, 'Not an active employee'
    missing = [claim for claim, column in CLAIM_COLUMNS.items() if not (row.get(column) or '').strip()]
    if missing:
        return False, 'Missing: ' + ', '.join(missing)
    return True, 'Eligible'


def audit(action, **fields):
    AUDIT.parent.mkdir(parents=True, exist_ok=True)
    entry = {'at': datetime.now(timezone.utc).isoformat(timespec='seconds'),
             'operator': session.get('user', '-'), 'action': action, **fields}
    with AUDIT.open('a') as handle:
        handle.write(json.dumps(entry) + '\n')


def recent_audit(limit=15):
    if not AUDIT.exists():
        return []
    lines = AUDIT.read_text().splitlines()[-limit:]
    return [json.loads(line) for line in reversed(lines)]


def certify_offer(claims, expires_in, tx_code):
    body = json.dumps({'credential_configuration_id': config_id(), 'claims': claims,
                       'expires_in': expires_in, 'tx_code': tx_code}).encode()
    req = urllib.request.Request(f'{CERTIFY}/pre-authorized-data', data=body, method='POST',
                                 headers={'Content-Type': 'application/json'})
    try:
        with urllib.request.urlopen(req, timeout=20) as response:
            payload = json.loads(response.read())
    except (urllib.error.URLError, ValueError) as exc:
        raise RuntimeError(f'Issuer unavailable: {exc}') from exc
    if payload.get('errors') or 'credential_offer_uri' not in payload:
        errors = payload.get('errors') or [{}]
        raise RuntimeError(errors[0].get('errorCode', 'offer_failed'))
    return payload['credential_offer_uri']


def login_required(view):
    @wraps(view)
    def wrapper(*args, **kwargs):
        if 'user' not in session:
            return redirect(url_for('login'))
        return view(*args, **kwargs)
    return wrapper


@app.before_request
def csrf_protect():
    session.setdefault('csrf', secrets.token_urlsafe(24))
    if request.method == 'POST':
        sent = request.form.get('csrf', '')
        if not hmac.compare_digest(sent, session['csrf']):
            abort(400, 'Invalid form token; reload the page.')


@app.after_request
def security_headers(response):
    response.headers['Cache-Control'] = 'no-store'
    response.headers['X-Frame-Options'] = 'DENY'
    response.headers['Referrer-Policy'] = 'no-referrer'
    response.headers['Content-Security-Policy'] = (
        "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; "
        "form-action 'self'; frame-ancestors 'none'")
    return response


@app.get('/healthz')
def healthz():
    return 'ok\n'


@app.route('/login', methods=['GET', 'POST'])
def login():
    if request.method == 'POST':
        now = time.monotonic()
        _failed_logins[:] = [t for t in _failed_logins if now - t < 300]
        if len(_failed_logins) >= 10:
            abort(429, 'Too many failed attempts; wait five minutes.')
        user, password = request.form.get('username', ''), request.form.get('password', '')
        if hmac.compare_digest(user, OPERATOR) and hmac.compare_digest(password, PASSWORD):
            session.clear()
            session.update(user=user, csrf=secrets.token_urlsafe(24))
            session.permanent = True
            audit('login')
            return redirect(url_for('index'))
        _failed_logins.append(now)
        flash('Incorrect username or password.')
    return render_template('login.html')


@app.post('/logout')
def logout():
    audit('logout')
    session.clear()
    return redirect(url_for('login'))


@app.get('/')
@login_required
def index():
    return render_template('index.html', employees=registry(), audit=recent_audit(),
                           expiry_choices=EXPIRY_CHOICES)


@app.post('/offers')
@login_required
def create_offer():
    employee_id = request.form.get('employee_id', '')
    expires_in = int(request.form.get('expires_in', 300))
    if expires_in not in EXPIRY_CHOICES:
        abort(400)
    row = next((r for r in registry() if r['id'] == employee_id), None)
    if row is None or not row['eligible']:
        audit('offer_refused', employee_id=employee_id, reason=row['reason'] if row else 'Not in registry')
        flash(f'Refused: {employee_id} — {row["reason"] if row else "not in registry"}.')
        return redirect(url_for('index'))
    claims = {claim: row[column].strip() for claim, column in CLAIM_COLUMNS.items()}
    tx_code = f'{secrets.randbelow(10**6):06d}'
    try:
        offer_uri = certify_offer(claims, expires_in, tx_code)
    except RuntimeError as exc:
        audit('offer_failed', employee_id=employee_id, error=str(exc))
        flash(f'The issuer did not create the offer ({exc}).')
        return redirect(url_for('index'))
    audit('offer_created', employee_id=employee_id, expires_in=expires_in)
    qr = segno.make(offer_uri, error='m')
    return render_template('offer.html', employee=row, qr_svg=qr.svg_data_uri(scale=6, border=2),
                           tx_code=tx_code, expires_at=int(time.time()) + expires_in,
                           expires_in=expires_in)
