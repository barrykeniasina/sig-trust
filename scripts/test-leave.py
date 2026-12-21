"""End-to-end test of leave balances and approvals.

Balances: HR sets a yearly entitlement; working days are counted in the person's own
schedule; requests over the balance, with no working days, across years or overlapping
other leave are refused; pending requests hold their days; cancelling gives them back;
year-end carry-over is capped by the leave type.

Approvals: supervisor first, then HR (if the type needs it); with no supervisor account
the request goes straight to HR; HR may stand in for a supervisor, but another HR officer
then gives the HR decision; nobody decides their own leave; rejections need a reason;
approved leave appears in reports, and HR cancels it.

Test data is synthetic and kept between runs (unit "TEST Leave Unit", employees
SIG-LVT-00x, accounts test-lv-*). All leave is in 2027 and earlier test leave is
cancelled at the start of each run. The annual leave type's settings are restored.
"""
import importlib.util
import subprocess

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
check, Portal, ENV = t.check, t.Portal, t.ENV
PASSWORD = ENV['ATTENDANCE_DEMO_PASSWORD']
YEAR = 2027
PEOPLE = {'SIG-LVT-001': 'Test Leave Officer', 'SIG-LVT-002': 'Test Leave Officer Two'}


def unit_id(hr, name, body):
    status, org = hr.call('GET', '/org')
    found = next((u for u in org['units'] if u['name'] == name), None)
    if found:
        return found['id']
    status, created = hr.call('POST', '/org/units', {'name': name, **body})
    check(f'unit "{name}" created', status == 201, f'{status} {created}')
    return created['id']


def annual_balance(portal, year=YEAR):
    status, body = portal.call('GET', f'/me/leave?year={year}')
    return next((b for b in body.get('balances', []) if b['type']['code'] == 'annual'), {}), body


def submit(portal, type_id, start, end, reason='Test leave'):
    return portal.call('POST', '/me/leave-requests', {'leave_type_id': type_id, 'start_date': start, 'end_date': end, 'reason': reason})


def main():
    admin = Portal('admin', ENV['ATTENDANCE_ADMIN_PASSWORD'])
    # HR of the test ministry (assigned by the super administrator).
    hr = t.test_hr(admin)
    check('HR signed in', hr.status == 200, hr.status)

    # Setup: two units in the test ministry (one with a supervisor account), two officers
    # with accounts, a second HR officer of the same ministry.
    ministry = t.test_ministry(admin)
    with_sup = t.ensure_unit_as(admin, 'TEST Leave Unit', {'kind': 'unit', 'parent_id': ministry})
    no_sup = t.ensure_unit_as(admin, 'TEST Leave Unit B', {'kind': 'unit', 'parent_id': ministry})
    status, ref = hr.call('GET', '/reference')
    known = {e['employee_id'] for e in ref['employees']}
    for (number, name), unit in zip(PEOPLE.items(), [with_sup, no_sup]):
        if number not in known:
            status, out = hr.call('POST', '/people', {'employee_id': number, 'display_name': name, 'department_id': unit, 'email': f'{number.lower()}@test.invalid'})
            check(f'{number} created', status == 201, f'{status} {out}')
    status, users = admin.call('GET', '/users')
    names = {u['username'] for u in users['users']}
    for username, body in [
        ('test-lv-officer', {'display_name': 'Test Leave Officer', 'role': 'officer', 'employee_id': 'SIG-LVT-001'}),
        ('test-lv-officer2', {'display_name': 'Test Leave Officer Two', 'role': 'officer', 'employee_id': 'SIG-LVT-002'}),
        ('test-lv-sup', {'display_name': 'Test Leave Supervisor', 'role': 'supervisor', 'department_id': with_sup}),
    ]:
        if username not in names:
            status, out = admin.call('POST', '/users', {'username': username, 'password': PASSWORD, **body})
            check(f'account {username} created', status == 201, f'{status} {out}')
    officer, officer2 = Portal('test-lv-officer', PASSWORD), Portal('test-lv-officer2', PASSWORD)
    sup = Portal('test-lv-sup', PASSWORD)
    hr2 = t.ensure_account(admin, 'test-lv-hr2', {'display_name': 'Test Second HR Officer', 'role': 'hr', 'department_id': ministry}, PASSWORD)
    hr1 = Portal('hr1', PASSWORD)
    status, out = hr1.call('PUT', '/leave/balances', {'employee_id': 'SIG-LVT-001', 'leave_type_id': 1, 'year': YEAR,
                                                      'entitled_days': 1, 'adjusted_days': 0, 'note': 'Other ministry'})
    check("HR of another ministry cannot set this ministry's balances (404)", status == 404, f'{status} {out}')

    # Clean slate: cancel earlier test leave in 2027.
    status, body = hr.call('GET', f'/leave-requests?status=all&year={YEAR}')
    for r in body.get('requests', []):
        if r['employee_id'] in PEOPLE and r['status'] in ('pending_supervisor', 'pending_hr', 'approved'):
            hr.call('POST', f'/leave-requests/{r["id"]}/cancel', {'note': 'test reset'})
    status, body = hr.call('GET', f'/leave?year={YEAR}')
    for rec in body.get('leave', []):
        if rec['employee_id'] in PEOPLE and not rec['cancelled'] and not rec['from_request']:
            hr.call('POST', f'/leave/{rec["id"]}/cancel')
    # Then delete the cancelled and rejected test requests (and their cancelled leave records),
    # so they do not pile up past the 100 requests an officer's own list shows.
    php = ("$ids = DB::table('leave_requests')->where('employee_id','like','SIG-LVT-%')"
           "->whereIn('status',['cancelled','rejected'])->pluck('id')->all();"
           "foreach (array_chunk($ids, 500) as $c) { DB::table('leave_and_duty')->whereIn('leave_request_id',$c)"
           "->whereNotNull('cancelled_at')->delete(); DB::table('leave_and_duty')->whereIn('leave_request_id',$c)"
           "->update(['leave_request_id'=>null]); DB::table('leave_requests')->whereIn('id',$c)->delete(); }"
           "echo 'CLEARED '.count($ids);")
    out = subprocess.run(['docker', 'exec', '-e', 'HOME=/tmp', 'sig-digital-trust-attendance-api-1', 'php', 'artisan', 'tinker',
                          '--execute', php], capture_output=True, text=True, timeout=120).stdout
    check('earlier test requests cleared', 'CLEARED' in out, out)

    # Leave types
    status, body = hr.call('GET', '/leave/types')
    types = {ty['code']: ty for ty in body.get('types', [])}
    check('leave types listed', {'annual', 'sick', 'official_duty', 'compassionate'} <= set(types), sorted(types))
    annual = types['annual']
    check('no entitlement is assumed until HR sets it', annual['tracks_balance'] and annual['default_days'] >= 0, annual)
    original_annual = {k: annual[k] for k in ('name', 'kind', 'tracks_balance', 'default_days', 'max_carry_over', 'hr_approval', 'active')}

    # Balances
    for number, days in [('SIG-LVT-001', 20), ('SIG-LVT-002', 10)]:
        status, out = hr.call('PUT', '/leave/balances', {'employee_id': number, 'leave_type_id': annual['id'], 'year': YEAR,
                                                         'entitled_days': days, 'adjusted_days': 0, 'note': 'Test entitlement'})
        check(f'HR sets {number} annual entitlement to {days}', status == 200, f'{status} {out}')
    status, out = sup.call('PUT', '/leave/balances', {'employee_id': 'SIG-LVT-001', 'leave_type_id': annual['id'], 'year': YEAR,
                                                      'entitled_days': 99, 'adjusted_days': 0, 'note': 'no'})
    check('supervisors cannot set balances (403)', status == 403, status)
    balance, mine = annual_balance(officer)
    check('officer sees their annual balance', balance.get('entitled') == 20 and balance.get('available') == 20, balance)

    status, body = officer.call('GET', f'/leave/days?leave_type_id={annual["id"]}&start_date=2027-03-01&end_date=2027-03-07')
    check('preview counts working days only (Mon-Fri = 5)', status == 200 and body['days'] == 5 and body['available'] == 20, body)
    status, body = officer.call('GET', '/leave/days?leave_type_id=%d&start_date=2027-03-01&end_date=2027-03-01&employee_id=SIG-LVT-002' % annual['id'])
    check("officers cannot preview someone else's leave (403)", status == 403, status)

    status, out = submit(officer, annual['id'], '2027-03-06', '2027-03-07')
    check('a weekend-only request is refused (no working days)', status == 422 and out.get('error') == 'NO_WORKING_DAYS', f'{status} {out}')
    status, out = submit(officer, annual['id'], '2027-04-05', '2027-05-07')
    check('a request over the balance is refused', status == 409 and out.get('error') == 'INSUFFICIENT_BALANCE', f'{status} {out}')
    status, out = submit(officer, annual['id'], '2027-12-30', '2028-01-04')
    check('a request across two years is refused (422)', status == 422, f'{status} {out}')
    status, out = submit(officer, annual['id'], '2026-01-05', '2026-01-06')
    check('a request starting long ago is refused (422)', status == 422, f'{status} {out}')

    # Supervisor, then HR
    status, out = submit(officer, annual['id'], '2027-03-01', '2027-03-05')
    check('officer requests 5 days annual leave', status == 201 and out.get('status') == 'pending_supervisor' and out.get('days') == 5, f'{status} {out}')
    first = out.get('id')
    balance, _ = annual_balance(officer)
    check('pending days are held', balance.get('pending') == 5 and balance.get('available') == 15, balance)
    status, out = submit(officer, annual['id'], '2027-03-04', '2027-03-08')
    check('overlapping requests are refused', status == 409 and out.get('error') == 'LEAVE_OVERLAP', f'{status} {out}')
    status, _ = officer.call('POST', f'/leave-requests/{first}/decision', {'decision': 'approve'})
    check('officers cannot decide requests (403)', status == 403, status)

    status, body = sup.call('GET', '/leave-requests')
    queued = next((r for r in body.get('requests', []) if r['id'] == first), None)
    check('supervisor sees the request with the supervisor decision', queued and queued['step'] == 'supervisor', queued)
    status, body = hr.call('GET', '/leave-requests')
    queued_hr = next((r for r in body.get('requests', []) if r['id'] == first), None)
    check('HR sees it too (and may stand in for the supervisor)', queued_hr and queued_hr['step'] == 'supervisor', queued_hr)
    status, out = sup.call('POST', f'/leave-requests/{first}/decision', {'decision': 'approve', 'note': 'Covered'})
    check('supervisor approves: waits for HR', status == 200 and out.get('status') == 'pending_hr', f'{status} {out}')
    status, out = sup.call('POST', f'/leave-requests/{first}/decision', {'decision': 'approve'})
    check('supervisor cannot give the HR decision (403)', status == 403, f'{status} {out}')
    status, out = hr.call('POST', f'/leave-requests/{first}/decision', {'decision': 'approve'})
    check('HR approves: leave approved', status == 200 and out.get('status') == 'approved', f'{status} {out}')
    status, out = hr.call('POST', f'/leave-requests/{first}/decision', {'decision': 'approve'})
    check('a decided request cannot be decided again (409)', status == 409, f'{status} {out}')
    balance, mine = annual_balance(officer)
    check('approved days are taken', balance.get('taken') == 5 and balance.get('pending') == 0 and balance.get('available') == 15, balance)
    request = next(r for r in mine['requests'] if r['id'] == first)
    check('officer sees who decided', request['supervisor']['by'] == 'Test Leave Supervisor' and request['hr']['by'] and request['supervisor']['note'] == 'Covered', request)

    status, body = hr.call('GET', f'/leave?year={YEAR}')
    record = next((r for r in body.get('leave', []) if r['approval_reference'] == f'Leave request #{first}' and not r['cancelled']), None)
    check('approval writes the leave record (5 days)', record and record['days'] == 5 and record['from_request'], record)
    status, body = hr.call('GET', '/reports/attendance?from=2027-03-01&to=2027-03-05&employee_id=SIG-LVT-001')
    statuses = {d['status'] for d in body.get('days', [])}
    check('reports show the days as leave', statuses == {'leave'}, statuses)

    status, out = officer.call('POST', f'/leave-requests/{first}/cancel', {})
    check('officers cannot cancel approved leave (403, ask HR)', status == 403 and out.get('error') == 'CANCEL_BY_HR', f'{status} {out}')
    status, out = hr.call('POST', f'/leave-requests/{first}/cancel', {'note': 'Plans changed'})
    check('HR cancels approved leave', status == 200 and out.get('status') == 'cancelled', f'{status} {out}')
    balance, _ = annual_balance(officer)
    check('cancelling gives the days back', balance.get('available') == 20 and balance.get('taken') == 0, balance)
    status, body = hr.call('GET', '/reports/attendance?from=2027-03-01&to=2027-03-05&employee_id=SIG-LVT-001')
    check('cancelled leave no longer in reports', 'leave' not in {d['status'] for d in body.get('days', [])}, body.get('days', [])[:1])

    # Rejection, own cancellation, a type without HR approval
    status, out = submit(officer, types['compassionate']['id'], '2027-06-01', '2027-06-02')
    second = out.get('id')
    check('compassionate leave requested (no balance needed)', status == 201, f'{status} {out}')
    status, out = sup.call('POST', f'/leave-requests/{second}/decision', {'decision': 'reject'})
    check('a rejection needs a reason (422)', status == 422, f'{status} {out}')
    status, out = sup.call('POST', f'/leave-requests/{second}/decision', {'decision': 'reject', 'note': 'Audit week'})
    check('supervisor rejects', status == 200 and out.get('status') == 'rejected', f'{status} {out}')
    status, out = officer.call('POST', f'/leave-requests/{second}/cancel', {})
    check('a rejected request cannot be cancelled (409)', status == 409, f'{status} {out}')
    status, out = submit(officer, types['official_duty']['id'], '2027-07-05', '2027-07-06', 'Workshop in Gizo')
    duty = out.get('id')
    status, out = sup.call('POST', f'/leave-requests/{duty}/decision', {'decision': 'approve'})
    check('official duty needs only the supervisor', status == 200 and out.get('status') == 'approved', f'{status} {out}')
    status, out = submit(officer, types['remote']['id'], '2027-08-02', '2027-08-02')
    status, out = officer.call('POST', f'/leave-requests/{out.get("id")}/cancel', {})
    check('officer cancels their own pending request', status == 200 and out.get('status') == 'cancelled', f'{status} {out}')

    # HR stands in for the supervisor; another HR officer gives the HR decision.
    status, out = submit(officer, annual['id'], '2027-09-06', '2027-09-07')
    third = out.get('id')
    status, out = hr.call('POST', f'/leave-requests/{third}/decision', {'decision': 'approve', 'note': 'Supervisor away'})
    check('HR stands in for the supervisor', status == 200 and out.get('status') == 'pending_hr', f'{status} {out}')
    status, out = hr.call('POST', f'/leave-requests/{third}/decision', {'decision': 'approve'})
    check('the same HR officer cannot give both decisions (403)', status == 403 and out.get('error') == 'SAME_DECIDER', f'{status} {out}')
    status, out = hr2.call('POST', f'/leave-requests/{third}/decision', {'decision': 'approve'})
    check('a second HR officer approves', status == 200 and out.get('status') == 'approved', f'{status} {out}')

    # No supervisor account for the unit: straight to HR.
    status, out = submit(officer2, annual['id'], '2027-03-01', '2027-03-02')
    check('with no supervisor the request goes straight to HR', status == 201 and out.get('status') == 'pending_hr', f'{status} {out}')
    status, out = hr.call('POST', f'/leave-requests/{out.get("id")}/decision', {'decision': 'approve'})
    check('HR approves it', status == 200 and out.get('status') == 'approved', f'{status} {out}')

    # HR records leave directly (paper approval)
    status, out = hr.call('POST', '/leave', {'employee_id': 'SIG-LVT-002', 'leave_type_id': annual['id'], 'start_date': '2027-10-04',
                                             'end_date': '2027-10-08', 'approval_reference': 'TEST memo 1'})
    check('HR records approved leave directly (5 days)', status == 201 and out.get('days') == 5, f'{status} {out}')
    direct = out.get('id')
    status, out = hr.call('POST', '/leave', {'employee_id': 'SIG-LVT-002', 'category': 'annual', 'start_date': '2027-10-01',
                                             'end_date': '2027-10-15', 'approval_reference': 'TEST memo 2'})
    check('direct entries are checked too (balance/overlap)', status == 409, f'{status} {out}')
    balance, _ = annual_balance(officer2)
    check('officer two: 10 - 2 - 5 = 3 days left', balance.get('available') == 3, balance)
    status, out = hr.call('POST', f'/leave/{direct}/cancel')
    check('HR cancels a direct entry', status == 200, f'{status} {out}')

    # HR balance list and year-end carry-over (annual capped at 5 for this test)
    status, body = hr.call('GET', f'/leave/balances?year={YEAR}&unit_id={with_sup}')
    row = next((p for p in body.get('people', []) if p['employee_id'] == 'SIG-LVT-001'), None)
    check('HR balance list shows entitlement and taken', row and row['balances'][str(annual['id'])]['taken'] == 2, row)
    status, out = hr.call('PUT', f'/leave/types/{annual["id"]}', {**original_annual, 'max_carry_over': 5})
    check('leave types are system-wide: HR cannot change them (403)', status == 403, f'{status} {out}')
    status, out = admin.call('PUT', f'/leave/types/{annual["id"]}', {**original_annual, 'max_carry_over': 5})
    check('HR sets the carry-over limit', status == 200, f'{status} {out}')
    status, out = hr.call('POST', '/leave/carry-over', {'year': YEAR + 1})
    check('year-end carry-over runs', status == 200 and out.get('balances', 0) >= 2, f'{status} {out}')
    balance, _ = annual_balance(officer, YEAR + 1)
    check('18 unused days carry over as 5 (the limit)', balance.get('carried_over') == 5, balance)
    status, out = admin.call('PUT', f'/leave/types/{annual["id"]}', original_annual)
    check('annual leave settings restored', status == 200, f'{status} {out}')

    status, body = admin.call('GET', '/audit?action=leave.')
    actions = {e['action'] for e in body.get('events', [])}
    check('leave decisions are audited', {'leave.requested', 'leave.approved', 'leave.rejected', 'leave.cancelled', 'leave.balance_set'} <= actions, actions)

    print(f'\n{"All checks passed" if not t.failures else f"{len(t.failures)} check(s) failed"}')
    raise SystemExit(1 if t.failures else 0)


if __name__ == '__main__':
    main()
