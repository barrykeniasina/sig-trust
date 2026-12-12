"""End-to-end test of roles and permissions, and of the payroll headcount check.

Permissions: every role has Create/Read/Update/Delete per module and a scope; the
built-in roles have sensible defaults; a custom role gets exactly what it is given and
changes apply at once; the administrator role cannot lose account and role management;
built-in roles and roles in use cannot be removed; nobody changes their own role; a
role change ends the person's sessions.

Payroll check: a payroll list for a pay period is compared with staff records and
attendance: duplicates, unknown numbers, names that differ, people who cannot clock in
yet, no attendance, and active staff missing from the list. Pay columns are ignored and
never stored; findings can be reviewed; the audit trail holds no names.

Test data is synthetic and kept between runs: role test_payroll_clerk, account
test-pc-clerk. Payroll runs labelled "TEST …" are removed at the start and the end.
Run test-org-schedules.py and test-leave.py first (they create the SIG-ORGT and SIG-LVT staff).
"""
import datetime
import importlib.util
import json

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
check, Portal, ENV = t.check, t.Portal, t.ENV
PASSWORD = ENV['ATTENDANCE_DEMO_PASSWORD']
# The pay period ends today (Solomon Islands time), so the clock-ins test-attendance.py just
# made fall inside it; it must have ended (today counts) and be at most 62 days.
_today = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=11)).date()
PERIOD = ((_today - datetime.timedelta(days=11)).isoformat(), _today.isoformat())


def main():
    admin = Portal('admin', ENV['ATTENDANCE_ADMIN_PASSWORD'])
    hr = Portal('hr1', PASSWORD)
    officer = Portal('officer1', PASSWORD)
    check('admin, HR and officer signed in', admin.status == 200 and hr.status == 200 and officer.status == 200)

    # What each built-in role may do
    status, body = officer.call('GET', '/me')
    me = body.get('user', {})
    check('an officer may only use their own attendance and leave', me.get('scope') == 'own' and me.get('permissions') == {'self_service': ['create', 'read']}, me)
    status, body = hr.call('GET', '/me')
    perms = body['user']['permissions']
    check('HR has full leave administration and the payroll check', perms.get('leave_admin') == ['create', 'read', 'update', 'delete'] and 'create' in perms.get('payroll_check', []), perms)
    check('HR works within their organisation', body['user'].get('scope') == 'organisation' and body['user'].get('department_id'), body['user'])
    check('system-wide settings stay with the super administrator', perms.get('schedules') == ['read'] and 'devices' not in perms, perms)
    check('HR cannot manage accounts or roles', 'users' not in perms and 'roles' not in perms, sorted(perms))
    status, _ = hr.call('GET', '/roles')
    check('HR cannot open roles (403)', status == 403, status)
    status, body = admin.call('GET', '/roles')
    check('the super administrator sees modules and the six built-in roles', status == 200 and {'officer', 'supervisor', 'hr', 'admin', 'super_admin', 'auditor'} <= {r['code'] for r in body['roles'] if r['built_in']}, status)
    modules = {m['key']: m for m in body['modules']}
    check('every module says what each action means', all(m['actions'] for m in modules.values()) and 'payroll_check' in modules, sorted(modules))
    roles = {r['code']: r for r in body['roles']}
    admin_role = roles['admin']
    check('administrators do not decide leave', 'update' not in admin_role['grants'].get('leave_admin', []) and 'update' not in admin_role['grants'].get('leave_approval', []), admin_role['grants'])
    check('administrators work within their organisation, without roles, kiosks or audit', admin_role['scope'] == 'organisation'
          and not {'roles', 'devices', 'audit'} & set(admin_role['grants']), admin_role)
    super_role = roles['super_admin']
    locked = {k: v for k, v in super_role['grants'].items() if k not in ('users', 'roles')}
    status, out = admin.call('PUT', f'/roles/{super_role["id"]}', {'name': super_role['name'], 'description': super_role['description'], 'scope': 'all', 'grants': locked})
    check('the super administrator role keeps account and role management (409)', status == 409 and out.get('error') == 'ADMIN_LOCKED', f'{status} {out}')
    status, out = admin.call('PUT', f'/roles/{super_role["id"]}', {'name': super_role['name'], 'description': super_role['description'], 'scope': 'organisation', 'grants': super_role['grants']})
    check('… and keeps seeing everyone (409)', status == 409 and out.get('error') == 'ADMIN_LOCKED', f'{status} {out}')

    # Organisation administrator: accounts within their ministry; HR and administrator roles
    # are given only by the super administrator.
    ministry = t.test_ministry(admin)
    org_admin = t.ensure_account(admin, 'test-org-admin', {'display_name': 'Test Ministry Administrator', 'role': 'admin', 'department_id': ministry})
    status, body = org_admin.call('GET', '/users')
    check('an organisation administrator lists only accounts of their ministry', status == 200
          and 'hr1' not in {u['username'] for u in body['users']} and 'admin' not in {u['username'] for u in body['users']}, status)
    check('… and is offered only officer and supervisor roles', {r['code'] for r in body.get('roles', [])} >= {'officer', 'supervisor'}
          and not {'hr', 'admin', 'super_admin', 'auditor'} & {r['code'] for r in body.get('roles', [])}, [r['code'] for r in body.get('roles', [])])
    status, out = org_admin.call('POST', '/users', {'username': 'test-org-made-hr', 'display_name': 'x', 'role': 'hr', 'department_id': ministry, 'password': PASSWORD})
    check('an organisation administrator cannot make HR officers (422)', status == 422 and 'role' in out.get('errors', {}), f'{status} {out}')
    finance = t.unit_by_name(admin, 'Ministry of Finance and Treasury')
    status, out = org_admin.call('POST', '/users', {'username': 'test-org-made-sup', 'display_name': 'x', 'role': 'supervisor', 'department_id': finance['id'], 'password': PASSWORD})
    check("… nor accounts in another ministry (422)", status == 422 and 'department_id' in out.get('errors', {}), f'{status} {out}')
    hr1_row = next(u for u in admin.call('GET', '/users')[1]['users'] if u['username'] == 'hr1')
    status, out = org_admin.call('POST', f'/users/{hr1_row["id"]}/active', {'active': False})
    check("… nor disable another ministry's accounts (404)", status == 404, f'{status} {out}')
    status, _ = org_admin.call('GET', '/roles')
    check('… nor open roles (403)', status == 403, status)
    status, out = admin.call('DELETE', f'/roles/{roles["auditor"]["id"]}')
    check('built-in roles cannot be removed (409)', status == 409 and out.get('error') == 'ROLE_BUILT_IN', f'{status} {out}')

    # A custom role: payroll clerk, read only at first
    if 'test_payroll_clerk' not in roles:
        status, out = admin.call('POST', '/roles', {'code': 'test_payroll_clerk', 'name': 'TEST Payroll clerk', 'scope': 'all',
                                                    'description': 'Reads the payroll check'})
        check('custom role created', status == 201, f'{status} {out}')
        status, body = admin.call('GET', '/roles')
        roles = {r['code']: r for r in body['roles']}
    clerk_role = roles['test_payroll_clerk']

    def set_clerk(grants):
        status, out = admin.call('PUT', f'/roles/{clerk_role["id"]}', {'name': 'TEST Payroll clerk', 'description': 'Reads the payroll check',
                                                                         'scope': 'all', 'grants': grants})
        return status, out
    status, out = set_clerk({'payroll_check': ['read'], 'reports': ['delete', 'read']})
    check('grants saved; actions that do not apply are dropped', status == 200, f'{status} {out}')
    status, body = admin.call('GET', '/roles')
    clerk_grants = next(r for r in body['roles'] if r['code'] == 'test_payroll_clerk')['grants']
    check('only meaningful actions are kept', clerk_grants == {'payroll_check': ['read'], 'reports': ['read']}, clerk_grants)
    status, users = admin.call('GET', '/users')
    clerk_user = next((u for u in users['users'] if u['username'] == 'test-pc-clerk'), None)
    if not clerk_user:
        status, out = admin.call('POST', '/users', {'username': 'test-pc-clerk', 'display_name': 'Test Payroll Clerk', 'role': 'test_payroll_clerk', 'password': PASSWORD})
        check('account with the custom role created', status == 201, f'{status} {out}')
        status, users = admin.call('GET', '/users')
        clerk_user = next(u for u in users['users'] if u['username'] == 'test-pc-clerk')
    elif clerk_user['role'] != 'test_payroll_clerk':
        admin.call('PUT', f'/users/{clerk_user["id"]}', {'display_name': 'Test Payroll Clerk', 'role': 'test_payroll_clerk'})
    clerk = Portal('test-pc-clerk', PASSWORD)
    status, _ = clerk.call('GET', '/payroll/runs')
    check('custom role: may read the payroll check', status == 200, status)
    status, _ = clerk.call('GET', '/people')
    check('custom role: nothing it was not given (people 403)', status == 403, status)
    status, _ = clerk.call('POST', '/payroll/runs', {'label': 'TEST x', 'period_from': PERIOD[0], 'period_to': PERIOD[1], 'csv': 'id\n1'})
    check('custom role: read only, cannot upload (403)', status == 403, status)
    status, out = admin.call('DELETE', f'/roles/{clerk_role["id"]}')
    check('a role in use cannot be removed (409)', status == 409 and out.get('error') == 'ROLE_IN_USE', f'{status} {out}')

    # Role changes
    admin_me = next(u for u in users['users'] if u['username'] == 'admin')
    status, out = admin.call('PUT', f'/users/{admin_me["id"]}', {'display_name': admin_me['display_name'], 'role': 'auditor'})
    check('nobody changes their own role (409)', status == 409, f'{status} {out}')
    # (Supervisors may have no unit: they then see only the people who report to them.)
    status, out = admin.call('PUT', f'/users/{clerk_user["id"]}', {'display_name': 'Test Payroll Clerk', 'role': 'hr'})
    check('an organisation role needs a unit (422)', status == 422, f'{status} {out}')
    status, out = admin.call('PUT', f'/users/{clerk_user["id"]}', {'display_name': 'Test Payroll Clerk', 'role': 'auditor'})
    check('admin changes an account role', status == 200 and 'role' in out.get('changed', []), f'{status} {out}')
    status, _ = clerk.call('GET', '/payroll/runs')
    check('a role change ends the sessions (401)', status == 401, status)
    status, out = admin.call('PUT', f'/users/{clerk_user["id"]}', {'display_name': 'Test Payroll Clerk', 'role': 'test_payroll_clerk'})
    set_clerk({'payroll_check': ['read']})
    clerk = Portal('test-pc-clerk', PASSWORD)  # signed out by the role change

    # Payroll headcount check
    status, _ = officer.call('GET', '/payroll/runs')
    check('officers cannot see the payroll check (403)', status == 403, status)
    # HR of the test ministry uploads; the Administrator, the clerk (everyone) and HR of the
    # demonstration ministry (hr1) look at it.
    hr_fin = hr
    hr = t.test_hr(admin)
    status, body = admin.call('GET', '/payroll/runs')
    for run in body.get('runs', []):
        if run['label'].startswith('TEST '):
            admin.call('DELETE', f'/payroll/runs/{run["id"]}')
    status, people = admin.call('GET', '/people')
    inactive = next((e for e in people['employees'] if e['employment_status'] != 'active'), None)
    rows = [
        'Employee Number,Full Name,Cost Centre,Net Pay,Bank Account',
        'SIG-TEST-001,"Officer One, Example",ICT,1234.56,000111',
        'SIG-ORGT-001,Test Night Guard,TEST,999.00,000222',
        'SIG-LVT-002,Completely Different Person,TEST,500.00,000333',
        'GHOST-999,Nobody Here,TEST,750.00,000444',
        'SIG-ORGT-002,Test Four-Day Officer,TEST,600.00,000555',
        'sig-orgt-002,Test Four-Day Officer,TEST,600.00,000555',
    ]
    if inactive:
        rows.append(f'{inactive["employee_id"]},{inactive["display_name"]},X,1.00,0')
    csv = '\n'.join(rows) + '\n'
    # A weekday clock-in in the pay period for SIG-TEST-001 (HR records it by hand; the kiosk
    # clock-ins of test-attendance.py may fall on a weekend).
    day = datetime.date.fromisoformat(PERIOD[1]) - datetime.timedelta(days=1)
    while day.weekday() >= 5:
        day -= datetime.timedelta(days=1)
    demo_hr = Portal('hr1', PASSWORD)  # SIG-TEST-001 is in hr1's demonstration ministry (TEST Registry Office)
    status, ref = demo_hr.call('GET', '/reference')
    site = (ref.get('sites') or [{}])[0].get('id')
    for kind, time in (('IN', '08:00'), ('OUT', '16:30')):
        status, out = demo_hr.call('POST', '/manual-events', {'employee_id': 'SIG-TEST-001', 'event_type': kind, 'occurred_at': f'{day}T{time}',
                                                        'site_id': site, 'reason': 'TEST payroll check: a weekday at work'})
        check(f'weekday clock-{kind.lower()} recorded for SIG-TEST-001', status in (201, 200, 409), f'{status} {out}')
    upload = {'label': 'TEST pay period', 'period_from': PERIOD[0], 'period_to': PERIOD[1], 'file_name': 'test.csv', 'csv': csv}
    status, out = hr.call('POST', '/payroll/runs', {**upload, 'period_to': '2099-01-01'})
    check('a pay period that has not ended is refused (422)', status == 422, f'{status} {out}')
    status, out = hr.call('POST', '/payroll/runs', {**upload, 'period_from': '2026-06-01'})
    check('a period over 62 days is refused (422)', status == 422, f'{status} {out}')
    status, out = hr.call('POST', '/payroll/runs', {**upload, 'csv': 'Name,Pay\nA,1\n'})
    check('a file without employee numbers is refused (422)', status == 422 and out.get('error') == 'PAYROLL_NO_NUMBER_COLUMN', f'{status} {out}')
    status, out = org_admin.call('POST', '/payroll/runs', upload)
    check('administrators only read the payroll check (403)', status == 403, status)
    status, out = hr.call('POST', '/payroll/runs', upload)
    check('HR uploads the payroll list', status == 201 and out.get('lines') == len(rows) - 1, f'{status} {out}')
    check('pay and bank columns are ignored', set(out.get('ignored_columns', [])) == {'Net Pay', 'Bank Account'}, out)
    run_id = out.get('id')
    status, out = hr.call('POST', '/payroll/runs', upload)
    check('the same file for the same period cannot be uploaded twice (409)', status == 409, f'{status} {out}')

    status, result = clerk.call('GET', f'/payroll/runs/{run_id}')
    check('the custom role reads the result', status == 200, status)
    blob = json.dumps(result)
    check('no pay amounts or bank details stored', '1234.56' not in blob and '000111' not in blob, None)
    lines = {}
    for line in result['lines']:
        lines.setdefault(line['employee_number'].upper(), []).append(line)
    def findings(number):
        return lines[number][0]['findings']
    check('known officer matched; name in another order is the same name', lines['SIG-TEST-001'][0]['employee'] and 'name_differs' not in findings('SIG-TEST-001'), lines['SIG-TEST-001'][0])
    check('officer who clocked in has attendance days', (lines['SIG-TEST-001'][0]['stats'] or {}).get('attended_days', 0) >= 1, lines['SIG-TEST-001'][0]['stats'])
    check('enrolled but never clocked in during the period: no attendance', 'no_attendance' in findings('SIG-ORGT-001'), lines['SIG-ORGT-001'][0])
    check('different name flagged', 'name_differs' in findings('SIG-LVT-002'), findings('SIG-LVT-002'))
    check('no card, wallet or clock-in: not enrolled (not "no attendance")', 'not_enrolled' in findings('SIG-LVT-002') and 'no_attendance' not in findings('SIG-LVT-002'), findings('SIG-LVT-002'))
    check('unknown number: not in staff records', findings('GHOST-999') == ['not_in_records'], findings('GHOST-999'))
    check('same number twice (any case): duplicate', len(lines['SIG-ORGT-002']) == 2 and all('duplicate' in l['findings'] for l in lines['SIG-ORGT-002']), lines['SIG-ORGT-002'])
    if inactive:
        check('inactive staff record flagged', 'inactive' in findings(inactive['employee_id'].upper()), findings(inactive['employee_id'].upper()))
    missing = {m['employee_id'] for m in result['not_on_payroll']}
    check('active staff missing from the payroll listed', 'SIG-ORGT-003' in missing and 'SIG-TEST-001' not in missing, len(missing))
    check('summary counts', result['summary']['lines'] == len(rows) - 1 and result['summary']['not_in_records'] == 1 and result['summary']['duplicate'] == 2, result['summary'])

    # The uploading HR officer sees their own ministry only.
    status, mine = hr.call('GET', f'/payroll/runs/{run_id}')
    own = {l['employee_number'].upper(): l for l in mine.get('lines', [])}
    check('staff of another ministry: flagged "other organisation", no details or attendance',
          own['SIG-TEST-001']['findings'] == ['other_organisation'] and own['SIG-TEST-001']['employee'] is None and own['SIG-TEST-001']['stats'] is None, own.get('SIG-TEST-001'))
    check("missing-from-payroll lists only the ministry's own staff",
          mine['not_on_payroll'] and all(m['employee_id'].startswith(('SIG-ORGT', 'SIG-LVT', 'SIG-ACT', 'SIG-ABS')) for m in mine['not_on_payroll']), [m['employee_id'] for m in mine.get('not_on_payroll', [])][:5])
    status, _ = hr_fin.call('GET', f'/payroll/runs/{run_id}')
    check("HR of another ministry cannot open this run (404)", status == 404, status)
    status, body = hr_fin.call('GET', '/payroll/runs')
    check('… nor see it in the list', run_id not in {r['id'] for r in body.get('runs', [])}, status)

    ghost = lines['GHOST-999'][0]['id']
    status, out = clerk.call('POST', f'/payroll/runs/{run_id}/reviews', {'line_id': ghost, 'status': 'investigate', 'note': 'x'})
    check('read-only role cannot record outcomes (403)', status == 403, status)
    status, out = hr.call('POST', f'/payroll/runs/{run_id}/reviews', {'line_id': ghost, 'status': 'investigate'})
    check('an outcome needs a note (422)', status == 422, f'{status} {out}')
    status, out = hr.call('POST', f'/payroll/runs/{run_id}/reviews', {'line_id': ghost, 'status': 'investigate', 'note': 'Referred to payroll'})
    check('HR refers a finding for investigation', status == 200 and out.get('status') == 'investigate', f'{status} {out}')
    status, result = hr.call('GET', f'/payroll/runs/{run_id}')
    reviewed = next(l for l in result['lines'] if l['id'] == ghost)
    check('the outcome is shown with who recorded it', reviewed['review'] and reviewed['review']['status'] == 'investigate' and reviewed['review']['by'], reviewed['review'])
    status, csv_out = hr.call('GET', f'/payroll/runs/{run_id}/findings.csv')
    check('findings export', isinstance(csv_out, str) and csv_out.startswith('line,employee_number') and 'not_on_payroll' in csv_out, str(csv_out)[:80])

    status, body = admin.call('GET', '/audit?action=payroll.')
    events = body.get('events', [])
    check('payroll uploads and reviews are audited', {'payroll.uploaded', 'payroll.reviewed'} <= {e['action'] for e in events}, None)
    check('the audit trail holds no names from the payroll', 'Nobody Here' not in json.dumps(events) and 'GHOST-999' not in json.dumps(events), None)
    status, _ = hr.call('DELETE', f'/payroll/runs/{run_id}')
    check('HR removes the test run', status == 204, status)

    print(f'\n{"All checks passed" if not t.failures else f"{len(t.failures)} check(s) failed"}')
    raise SystemExit(1 if t.failures else 0)


if __name__ == '__main__':
    main()
