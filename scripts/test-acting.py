"""End-to-end test of acting supervisors (stand-ins).

While a supervisor is away, their stand-in sees the supervisor's team and does the
supervisor's work for it (reports, corrections and photo checks, leave approvals), from
the first to the last day given. Not the supervisor's own records. Supervisors name their
own stand-in; HR and administrators can do it for supervisors in their organisation. The
stand-in works in the same ministry. Cancelling ends it at once. Decisions made as a
stand-in are audited with the supervisor they acted for.

Synthetic data in "TEST Ministry of Testing": unit "TEST Acting Unit", staff SIG-ACT-001
(team member), SIG-ACT-002 (stand-in, placed outside the unit), SIG-ACT-003 (supervisor),
accounts test-act-sup, test-act-standin, test-act-member. Stand-ins and leave requests of
earlier runs are cancelled at the start.
"""
import datetime
import importlib.util

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
check, Portal, ENV = t.check, t.Portal, t.ENV
UNIT = 'TEST Acting Unit'
TODAY = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=11)).date()


def visible(portal):
    status, body = portal.call('GET', '/reference')
    return {e['employee_id'] for e in body.get('employees', [])} if status == 200 else set()


def next_monday(after_days):
    day = TODAY + datetime.timedelta(days=after_days)
    return day + datetime.timedelta(days=(7 - day.weekday()) % 7)


def main():
    admin = Portal('admin', ENV['ATTENDANCE_ADMIN_PASSWORD'])
    hr = t.test_hr(admin)
    ministry = t.test_ministry(admin)
    unit = t.ensure_unit_as(hr, UNIT, {'kind': 'division', 'parent_id': ministry, 'province': None})

    status, body = hr.call('GET', '/people')
    known = {e['employee_id']: e for e in body.get('employees', [])}
    for number, name, where in [('SIG-ACT-001', 'Test Acting Team Member', unit), ('SIG-ACT-002', 'Test Stand-in', ministry),
                                ('SIG-ACT-003', 'Test Away Supervisor', unit)]:
        if number not in known:
            status, out = hr.call('POST', '/people', {'employee_id': number, 'display_name': name, 'department_id': where, 'email': f'{number.lower()}@test.invalid'})
            check(f'{number} created', status == 201, f'{status} {out}')
        else:
            hr.call('PUT', f'/people/{number}/placement', {'unit_id': where, 'supervisor_id': None})
    sup = t.ensure_account(admin, 'test-act-sup', {'display_name': 'Test Away Supervisor', 'role': 'supervisor', 'department_id': unit, 'employee_id': 'SIG-ACT-003'})
    standin = t.ensure_account(admin, 'test-act-standin', {'display_name': 'Test Stand-in', 'role': 'officer', 'department_id': None, 'employee_id': 'SIG-ACT-002'})
    member = t.ensure_account(admin, 'test-act-member', {'display_name': 'Test Acting Team Member', 'role': 'officer', 'department_id': None, 'employee_id': 'SIG-ACT-001'})
    officer1 = Portal('officer1', ENV['ATTENDANCE_DEMO_PASSWORD'])
    hr1 = Portal('hr1', ENV['ATTENDANCE_DEMO_PASSWORD'])

    # Reset: cancel stand-ins and leave requests left by earlier runs.
    status, body = admin.call('GET', '/acting')
    for row in body.get('managed', []):
        if row['supervisor']['username'] == 'test-act-sup' and row['status'] in ('planned', 'in_force'):
            admin.call('POST', f'/acting/{row["id"]}/cancel')
    status, body = hr.call('GET', '/leave-requests?status=all')
    for r in body.get('requests', []):
        if r.get('employee_id') == 'SIG-ACT-001' and r.get('status') in ('pending_supervisor', 'pending_hr', 'approved'):
            hr.call('POST', f'/leave-requests/{r["id"]}/cancel', {'note': 'test reset'})
    standin = Portal('test-act-standin', t.DEMO_PASSWORD)  # fresh session after the reset

    # Before: the stand-in is an ordinary officer
    status, body = standin.call('GET', '/me')
    me = body.get('user', {})
    check('before: the stand-in only has their own attendance', me.get('permissions') == {'self_service': ['create', 'read']} and not me.get('acting_for'), me)
    check('before: the stand-in does not see the team', 'SIG-ACT-001' not in visible(standin))
    status, _ = standin.call('GET', '/leave-requests')
    check('before: the stand-in has no leave approvals (403)', status == 403, status)

    # The supervisor names a stand-in
    status, body = sup.call('GET', '/acting/candidates')
    names = {c['username'] for c in body.get('candidates', [])}
    check('candidates: people of the same ministry, not the supervisor', 'test-act-standin' in names and 'test-act-sup' not in names, sorted(names)[:8])
    check('candidates: nobody from another ministry', 'officer1' not in names, 'officer1' in names)
    officer1_id = next((u['id'] for u in admin.call('GET', '/users')[1].get('users', []) if u['username'] == 'officer1'), 0)
    standin_id = next((u['id'] for u in admin.call('GET', '/users')[1].get('users', []) if u['username'] == 'test-act-standin'), 0)
    period = {'starts_on': TODAY.isoformat(), 'ends_on': (TODAY + datetime.timedelta(days=3)).isoformat()}
    status, out = sup.call('POST', '/acting', {'acting_user_id': officer1_id, **period})
    check('a stand-in from another ministry is refused (422)', status == 422 and 'acting_user_id' in out.get('errors', {}), f'{status} {out}')
    status, out = sup.call('POST', '/acting', {'acting_user_id': standin_id, 'starts_on': (TODAY - datetime.timedelta(days=1)).isoformat(), 'ends_on': period['ends_on']})
    check('a stand-in cannot start in the past (422)', status == 422, f'{status} {out}')
    status, out = sup.call('POST', '/acting', {'acting_user_id': standin_id, 'starts_on': period['starts_on'], 'ends_on': (TODAY + datetime.timedelta(days=200)).isoformat()})
    check('a stand-in period is at most 180 days (422)', status == 422, f'{status} {out}')
    status, out = sup.call('POST', '/acting', {'acting_user_id': standin_id, **period, 'note': 'TEST annual leave'})
    check('the supervisor names a stand-in for today and three more days', status == 201 and out.get('status') == 'in_force', f'{status} {out}')
    acting_id = out.get('id')
    status, out = sup.call('POST', '/acting', {'acting_user_id': standin_id, **period})
    check('overlapping stand-ins are refused (409)', status == 409 and out.get('error') == 'ACTING_OVERLAP', f'{status} {out}')
    status, out = officer1.call('POST', '/acting', {'acting_user_id': standin_id, **period})
    check('an officer cannot name a stand-in (422: not a supervisor)', status == 422, f'{status} {out}')

    # While in force
    standin = Portal('test-act-standin', t.DEMO_PASSWORD)
    status, body = standin.call('GET', '/me')
    me = body.get('user', {})
    check("the stand-in has the supervisor's duties", 'update' in me.get('permissions', {}).get('leave_approval', [])
          and 'reports' in me.get('permissions', {}) and 'attendance_review' in me.get('permissions', {}), me.get('permissions'))
    check('the stand-in is told whom they stand in for', [a['username'] for a in me.get('acting_for', [])] == ['test-act-sup'], me.get('acting_for'))
    seen = visible(standin)
    check("the stand-in sees the supervisor's team", 'SIG-ACT-001' in seen, sorted(seen))
    check('… but not the supervisor themselves', 'SIG-ACT-003' not in seen, sorted(seen))
    check('… and nobody else', seen <= {'SIG-ACT-001', 'SIG-ACT-002'}, sorted(seen))
    status, body = standin.call('GET', '/acting')
    check('the stand-in sees the stand-in on their page', any(r['id'] == acting_id for r in body.get('covering', [])), body.get('covering'))

    # Leave: the stand-in gives the supervisor decision
    status, types = hr.call('GET', '/leave/types')
    unpaid = next((x for x in types.get('types', []) if not x['tracks_balance'] and x['active']), None)
    start = next_monday(40)
    status, out = member.call('POST', '/me/leave-requests', {'leave_type_id': unpaid['id'] if unpaid else 0, 'start_date': start.isoformat(),
                                                             'end_date': (start + datetime.timedelta(days=1)).isoformat(), 'reason': 'TEST acting'})
    check('the team member asks for leave (waits for the supervisor)', status == 201 and out.get('status') == 'pending_supervisor', f'{status} {out}')
    request_id = out.get('id')
    status, body = standin.call('GET', '/leave-requests')
    check('the stand-in sees the request', status == 200 and any(r['id'] == request_id for r in body.get('requests', [])), status)
    status, out = standin.call('POST', f'/leave-requests/{request_id}/decision', {'decision': 'approve', 'note': 'Covered while away'})
    check('the stand-in gives the supervisor decision', status == 200 and out.get('status') in ('pending_hr', 'approved'), f'{status} {out}')
    status, body = admin.call('GET', '/audit?action=leave.approved')
    entry = next((e for e in body.get('events', []) if e.get('object') == f'leave-request:{request_id}'), {})
    check('the audit trail records whom they acted for', (entry.get('metadata') or {}).get('acting_for') == 'test-act-sup', entry)

    # HR of the ministry sets one up for a later absence; HR of another ministry cannot
    status, body = hr.call('GET', '/acting')
    sup_id = next((s['id'] for s in body.get('supervisors', []) if s['username'] == 'test-act-sup'), None)
    check("HR sees the ministry's supervisors and their stand-ins", body.get('manages') and sup_id and any(r['id'] == acting_id for r in body.get('managed', [])), body.get('supervisors'))
    later = {'starts_on': (TODAY + datetime.timedelta(days=30)).isoformat(), 'ends_on': (TODAY + datetime.timedelta(days=34)).isoformat()}
    status, out = hr.call('POST', '/acting', {'supervisor_user_id': sup_id, 'acting_user_id': standin_id, **later})
    check('HR names a stand-in for a later absence (planned)', status == 201 and out.get('status') == 'planned', f'{status} {out}')
    planned_id = out.get('id')
    status, out = hr1.call('POST', '/acting', {'supervisor_user_id': sup_id, 'acting_user_id': standin_id,
                                              'starts_on': (TODAY + datetime.timedelta(days=60)).isoformat(), 'ends_on': (TODAY + datetime.timedelta(days=61)).isoformat()})
    check('HR of another ministry cannot (404)', status == 404, f'{status} {out}')
    status, out = hr1.call('POST', f'/acting/{acting_id}/cancel')
    check('… nor cancel it (404)', status == 404, f'{status} {out}')

    # Cancelled: access ends at once
    status, out = sup.call('POST', f'/acting/{acting_id}/cancel')
    check('the supervisor cancels the stand-in', status == 200 and out.get('status') == 'cancelled', f'{status} {out}')
    standin = Portal('test-act-standin', t.DEMO_PASSWORD)
    check('after cancelling: the stand-in no longer sees the team', 'SIG-ACT-001' not in visible(standin))
    status, _ = standin.call('GET', '/leave-requests')
    check('after cancelling: no leave approvals (403)', status == 403, status)
    status, out = sup.call('POST', f'/acting/{acting_id}/cancel')
    check('a cancelled stand-in cannot be cancelled again (409)', status == 409, f'{status} {out}')
    status, out = hr.call('POST', f'/acting/{planned_id}/cancel')
    check('HR cancels the planned stand-in', status == 200, f'{status} {out}')
    if request_id:
        hr.call('POST', f'/leave-requests/{request_id}/cancel', {'note': 'test reset'})

    print(f'\n{"All checks passed" if not t.failures else f"{len(t.failures)} check(s) failed"}')
    raise SystemExit(1 if t.failures else 0)


if __name__ == '__main__':
    main()
