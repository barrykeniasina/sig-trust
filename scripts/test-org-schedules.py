"""End-to-end test of the organisation structure and work schedules.

Organisation: units in a tree (ministry > division > unit) with a province and a default
schedule; a unit cannot be placed under itself or closed while in use; each person's unit,
position, supervisor and schedule; supervisor chains cannot loop; a supervisor sees the
units below their own and everyone who reports to them.

Schedules: working days, hours, an unpaid break and overnight hours; a person's schedule
comes from their own assignment, their unit, or the default; a provincial public holiday
applies only to staff in that province; days off and holidays appear in reports only when
something was recorded, flagged but not as exceptions; an overnight shift's morning
clock-out counts towards the evening it started.

Test data is synthetic and kept between runs (units "TEST …", employees SIG-ORGT-00x,
accounts test-orgsup-*, manual clock-ins in March 2026). The test holiday is removed again.
"""
import importlib.util
import subprocess

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
check, Portal, ENV = t.check, t.Portal, t.ENV

NIGHT = 'TEST Night (22:00-06:00)'
FOUR_DAY = 'TEST Four-day week (08:00-17:00)'
MINISTRY, DIVISION, UNIT = 'TEST Ministry of Testing', 'TEST Testing Division', 'TEST Night Unit'
# March 2026: Monday 2 to Sunday 8. Tuesday 3 is the test holiday in Western Province.
WEEK = ('2026-03-02', '2026-03-08')
HOLIDAY = '2026-03-03'


def ensure_schedule(hr, schedules, name, body):
    existing = next((s for s in schedules if s['name'] == name), None)
    if existing:
        status, _ = hr.call('PUT', f'/schedules/{existing["id"]}', {'name': name, **body})
        check(f'schedule "{name}" updated', status == 200, status)
        return existing['id']
    status, created = hr.call('POST', '/schedules', {'name': name, **body})
    check(f'schedule "{name}" created', status == 201, f'{status} {created}')
    return created['id']


def ensure_unit(hr, units, name, body):
    existing = next((u for u in units if u['name'] == name), None)
    if existing:
        status, out = hr.call('PUT', f'/org/units/{existing["id"]}', {'name': name, **body})
        check(f'unit "{name}" updated', status == 200, f'{status} {out}')
        return existing['id']
    status, created = hr.call('POST', '/org/units', {'name': name, **body})
    check(f'unit "{name}" created', status == 201, f'{status} {created}')
    return created['id']


def report(portal, employee_id):
    status, body = portal.call('GET', f'/reports/attendance?from={WEEK[0]}&to={WEEK[1]}&employee_id={employee_id}')
    return status, {d['date']: d for d in (body or {}).get('days', [])}


def remove_test_schedules():
    """Removes the TEST schedules for good (the app only switches schedules off), so the
    Work schedules page shows real schedules only. Their units and people go back to the
    schedule of the unit above, or the default."""
    php = (
        "$ids = DB::table('shifts')->where('name','like','TEST %')->pluck('id')->all();"
        "if ($ids) {"
        " DB::table('departments')->whereIn('shift_id',$ids)->update(['shift_id'=>null]);"
        " DB::table('shift_assignments')->whereIn('shift_id',$ids)->delete();"
        " DB::table('shifts')->whereIn('id',$ids)->delete();"
        "}"
        "echo 'removed '.count($ids);"
    )
    out = subprocess.run(['docker', 'exec', '-e', 'HOME=/tmp', 'sig-digital-trust-attendance-api-1', 'php', 'artisan', 'tinker', '--execute', php],
                         capture_output=True, text=True, timeout=120)
    return 'removed' in out.stdout


def main():
    admin = Portal('admin', ENV['ATTENDANCE_ADMIN_PASSWORD'])
    officer = Portal('officer1', ENV['ATTENDANCE_DEMO_PASSWORD'])
    # HR works within the ministry the super administrator assigned to them.
    hr = t.test_hr(admin)
    check('HR of the test ministry signed in', hr.status == 200, hr.status)

    status, _ = officer.call('GET', '/org')
    check('officers cannot open the organisation structure (403)', status == 403, status)
    status, _ = officer.call('GET', '/schedules')
    check('officers cannot open work schedules (403)', status == 403, status)

    # Work schedules
    status, body = hr.call('GET', '/schedules?year=2026')
    check('HR lists schedules', status == 200 and any(s['is_default'] for s in body['schedules']), body)
    status, out = hr.call('POST', '/schedules', {'name': 'TEST by HR', 'start': '08:00', 'end': '16:00', 'work_days': [1], 'break_minutes': 0, 'grace_minutes': 0})
    check('schedules are system-wide: HR cannot add one (403)', status == 403, f'{status} {out}')
    night = ensure_schedule(admin, body['schedules'], NIGHT, {'start': '22:00', 'end': '06:00', 'work_days': [1, 2, 3, 4, 5],
                                                           'break_minutes': 30, 'grace_minutes': 10})
    four = ensure_schedule(admin, body['schedules'], FOUR_DAY, {'start': '08:00', 'end': '17:00', 'work_days': [4, 3, 2, 1],
                                                             'break_minutes': 60, 'grace_minutes': 10})
    status, body = hr.call('GET', '/schedules')
    by_id = {s['id']: s for s in body['schedules']}
    check('overnight schedule recognised, 7h30 without the break',
          by_id[night]['overnight'] and by_id[night]['scheduled_minutes'] == 450, by_id[night])
    check('working days stored in order', by_id[four]['work_days'] == [1, 2, 3, 4], by_id[four])
    status, out = admin.call('POST', '/schedules', {'name': 'TEST bad', 'start': '08:00', 'end': '08:20', 'work_days': [1],
                                                 'break_minutes': 60, 'grace_minutes': 0})
    check('a break longer than the day is refused (422)', status == 422, f'{status} {out}')
    default = next(s for s in body['schedules'] if s['is_default'])
    status, out = admin.call('PUT', f'/schedules/{default["id"]}', {**{k: default[k] for k in ('name', 'start', 'end', 'work_days', 'break_minutes', 'grace_minutes')}, 'is_default': False})
    check('the default schedule cannot be un-set (409)', status == 409 and out.get('error') == 'DEFAULT_REQUIRED', f'{status} {out}')

    # Organisation units
    status, body = hr.call('GET', '/org')
    check('HR lists units, provinces and kinds', status == 200 and 'Western' in body['provinces'] and body['kinds'] == ['ministry', 'division', 'unit'], status)
    units = body['units']
    ministry = t.test_ministry(admin)
    check('HR sees only their ministry and the units below it', {u['id'] for u in units} >= {ministry}
          and all(u['name'].startswith('TEST ') for u in units) and body.get('roots') == [ministry], [u['name'] for u in units][:5])
    top = next((u for u in units if u['id'] == ministry), {})
    check('each unit lists its HR officers (created by the Administrator)',
          any(h['username'] == 'test-hr-mot' and h['role'] == 'HR officer' for h in top.get('hr', [])), top.get('hr'))
    status, out = hr.call('POST', '/users', {'username': 'test-hr-made-hr', 'display_name': 'x', 'role': 'hr', 'department_id': ministry, 'password': 'x' * 16})
    check('HR officers cannot create HR officers (403)', status == 403, f'{status} {out}')
    division = ensure_unit(hr, units, DIVISION, {'kind': 'division', 'parent_id': ministry, 'province': None})
    unit = ensure_unit(hr, units, UNIT, {'kind': 'unit', 'parent_id': division, 'schedule_id': night})
    status, out = hr.call('POST', '/org/units', {'name': 'TEST HR ministry', 'kind': 'ministry', 'parent_id': None})
    check('HR cannot add a ministry (403)', status == 403 and out.get('error') == 'OUTSIDE_YOUR_ORGANISATION', f'{status} {out}')
    status, out = hr.call('PUT', f'/org/units/{ministry}', {'name': MINISTRY, 'kind': 'ministry', 'parent_id': unit, 'province': 'Western', 'code': 'TEST-MOT'})
    check('HR cannot move their own ministry (403)', status == 403 and out.get('error') == 'OUTSIDE_YOUR_ORGANISATION', f'{status} {out}')
    status, out = admin.call('PUT', f'/org/units/{ministry}', {'name': MINISTRY, 'kind': 'ministry', 'parent_id': unit, 'province': 'Western', 'code': 'TEST-MOT'})
    check('a unit cannot be placed under its own sub-unit (422)', status == 422 and out.get('error') == 'UNIT_LOOP', f'{status} {out}')
    status, out = hr.call('POST', '/org/units', {'name': 'TEST duplicate code', 'kind': 'unit', 'parent_id': division, 'code': 'test-mot'})
    check('unit codes are unique (422)', status == 422, f'{status} {out}')
    finance = t.unit_by_name(admin, 'Ministry of Finance and Treasury')
    if finance:
        status, out = hr.call('GET', f'/org/staff?unit_id={finance["id"]}')
        check("HR cannot list another ministry's staff (404)", status == 404, status)
        status, out = hr.call('POST', '/org/units', {'name': 'TEST under Finance', 'kind': 'unit', 'parent_id': finance['id']})
        check('HR cannot add units to another ministry (403)', status == 403, f'{status} {out}')
    status, body = hr.call('GET', '/org')
    night_unit = next(u for u in body['units'] if u['id'] == unit)
    check('province is inherited from the ministry', night_unit['province'] is None and night_unit['province_inherited'] == 'Western', night_unit)

    # People
    status, ref = hr.call('GET', '/reference')
    known = {e['employee_id'] for e in ref['employees']}
    for number, name in [('SIG-ORGT-001', 'Test Night Guard'), ('SIG-ORGT-002', 'Test Four-Day Officer'), ('SIG-ORGT-003', 'Test Team Leader')]:
        if number not in known:
            status, out = hr.call('POST', '/people', {'employee_id': number, 'display_name': name, 'department_id': division, 'email': f'{number.lower()}@test.invalid'})
            check(f'{number} created', status == 201, f'{status} {out}')
    for number, body in [
        ('SIG-ORGT-001', {'unit_id': unit, 'position_title': 'Night Security Officer', 'supervisor_id': 'SIG-ORGT-003', 'schedule_id': None, 'effective_from': '2026-01-01'}),
        ('SIG-ORGT-002', {'unit_id': division, 'position_title': 'Accounts Officer', 'supervisor_id': None, 'schedule_id': four, 'effective_from': '2026-01-01'}),
        ('SIG-ORGT-003', {'unit_id': ministry, 'position_title': 'Team Leader', 'supervisor_id': None, 'schedule_id': None, 'effective_from': '2026-01-01'}),
    ]:
        status, out = hr.call('PUT', f'/people/{number}/placement', body)
        check(f'{number} placed', status == 200, f'{status} {out}')
    status, out = hr.call('PUT', '/people/SIG-ORGT-003/placement', {'supervisor_id': 'SIG-ORGT-001'})
    check('supervisor chains cannot loop (422)', status == 422 and out.get('error') == 'SUPERVISOR_LOOP', f'{status} {out}')
    status, out = hr.call('PUT', '/people/SIG-ORGT-001/placement', {'supervisor_id': 'SIG-ORGT-001'})
    check('nobody supervises themselves (422)', status == 422, f'{status} {out}')

    # Supervisor source: chosen by HR is 'manual' (the Entra ID sync leaves it); people not in
    # Entra ID cannot follow an Entra manager.
    status, body = hr.call('GET', f'/org/staff?unit_id={unit}')
    guard = next((p for p in body.get('staff', []) if p['employee_id'] == 'SIG-ORGT-001'), {})
    check('supervisor chosen by HR is marked as chosen by HR', guard.get('supervisor_source') == 'manual' and guard.get('entra_linked') is False, guard)
    status, out = hr.call('PUT', '/people/SIG-ORGT-001/placement', {'supervisor_from_entra': True})
    check('only people in Entra ID follow an Entra manager (422)', status == 422 and out.get('error') == 'NOT_IN_ENTRA', f'{status} {out}')
    status, out = hr.call('PUT', '/people/SIG-ORGT-001/placement', {'position_title': 'Night Security Officer', 'supervisor_id': 'SIG-ORGT-003'})
    check('saving the same supervisor changes nothing', status == 200 and 'supervisor_id' not in out.get('changed', []), f'{status} {out}')

    status, out = hr.call('PUT', f'/org/units/{unit}', {'name': UNIT, 'kind': 'unit', 'parent_id': division, 'schedule_id': night, 'active': False})
    check('a unit with staff cannot be closed (409)', status == 409 and out.get('error') == 'UNIT_IN_USE', f'{status} {out}')

    status, body = hr.call('GET', f'/org/staff?unit_id={unit}')
    guard = next((p for p in body.get('staff', []) if p['employee_id'] == 'SIG-ORGT-001'), None)
    check('night guard takes the schedule of their unit', guard and guard['schedule_source'] == 'unit' and guard['schedule']['id'] == night, guard)
    check('position and supervisor shown', guard and guard['position_title'] == 'Night Security Officer' and guard['supervisor']['employee_id'] == 'SIG-ORGT-003', guard)
    status, body = hr.call('GET', f'/org/staff?unit_id={division}')
    officer4 = next((p for p in body.get('staff', []) if p['employee_id'] == 'SIG-ORGT-002'), None)
    check('own schedule assignment wins over the unit', officer4 and officer4['schedule_source'] == 'own' and officer4['schedule']['id'] == four, officer4)

    status, body = hr.call('GET', '/people')
    check("HR's people list holds only their ministry's staff", {e['employee_id'] for e in body['employees']} >= {'SIG-ORGT-001'}
          and all(e['employee_id'].startswith(('SIG-ORGT', 'SIG-LV', 'SIG-PC', 'SIG-SCOPE', 'SIG-ACT', 'SIG-ABS')) for e in body['employees']),
          sorted({e['employee_id'] for e in body['employees']})[:5])
    status, out = hr.call('PUT', '/people/SIG-TEST-001/placement', {'unit_id': ministry})
    check('HR cannot move staff of another ministry (404)', status == 404, f'{status} {out}')
    hr1 = Portal('hr1', ENV['ATTENDANCE_DEMO_PASSWORD'])
    status, body = hr1.call('GET', '/people')
    registry = next((e for e in body.get('employees', []) if e['source'] == 'registry'), None)
    status, org = hr1.call('GET', '/org')
    target = next((u['id'] for u in org.get('units', []) if registry and u['name'] != registry['department']), None)
    if registry and target:
        status, out = hr1.call('PUT', f'/people/{registry["employee_id"]}/placement', {'unit_id': target})
        check('units of registry records are changed in the registry (409)', status == 409 and out.get('error') == 'UNIT_FROM_SOURCE', f'{status} {out}')

    # Public holiday in Western Province (the test ministry's province)
    status, body = admin.call('GET', '/schedules?year=2026')
    for h in body['holidays']:
        if h['name'].startswith('TEST '):
            admin.call('DELETE', f'/holidays/{h["id"]}')
    status, created = admin.call('POST', '/holidays', {'date': HOLIDAY, 'name': 'TEST Western Province Day', 'province': 'Western'})
    check('provincial holiday added', status == 201, f'{status} {created}')
    status, out = admin.call('POST', '/holidays', {'date': HOLIDAY, 'name': 'TEST again', 'province': 'Western'})
    check('the same holiday cannot be added twice (409)', status == 409, f'{status} {out}')

    # Clock-ins (manual entries by HR), added once
    status, days = report(hr, 'SIG-ORGT-002')
    if not any(d['events'] for d in days.values()):
        for number, kind, at in [
            ('SIG-ORGT-002', 'IN', '2026-03-04T08:25'), ('SIG-ORGT-002', 'OUT', '2026-03-04T17:00'),   # late
            ('SIG-ORGT-002', 'IN', '2026-03-06T08:00'), ('SIG-ORGT-002', 'OUT', '2026-03-06T12:00'),   # Friday: day off
            ('SIG-ORGT-001', 'IN', '2026-03-02T22:05'), ('SIG-ORGT-001', 'OUT', '2026-03-03T06:00'),   # overnight
            ('SIG-ORGT-001', 'IN', '2026-03-04T22:30'), ('SIG-ORGT-001', 'OUT', '2026-03-05T06:00'),   # overnight, late
        ]:
            status, out = hr.call('POST', '/manual-events', {'employee_id': number, 'event_type': kind, 'occurred_at': at,
                                                             'site_id': ref['sites'][0]['id'], 'reason': 'Organisation test data'})
            check(f'{number} {kind} {at} recorded', status == 201, f'{status} {out}')

    status, days = report(hr, 'SIG-ORGT-002')
    check('four-day week: Monday expected, with 8h scheduled', days.get('2026-03-02', {}).get('scheduled_minutes') == 480, days.get('2026-03-02'))
    check('four-day week: provincial holiday not listed', HOLIDAY not in days, sorted(days))
    check('four-day week: late against own schedule', 'late' in days.get('2026-03-04', {}).get('flags', []), days.get('2026-03-04'))
    friday = days.get('2026-03-06', {})
    check('work on a day off is shown, flagged, not an exception',
          'off_day' in friday.get('flags', []) and friday.get('status') == 'recorded' and friday.get('scheduled_minutes') == 0, friday)
    check('weekend without clock-ins not listed', '2026-03-07' not in days and '2026-03-08' not in days, sorted(days))

    status, days = report(hr, 'SIG-ORGT-001')
    monday = days.get('2026-03-02', {})
    check('overnight: Monday night shift paired with Tuesday morning OUT',
          monday.get('worked_minutes') == 475 and monday.get('first_in') == '22:05' and monday.get('last_out') == '06:00', monday)
    check('overnight: within grace, nothing flagged', monday.get('flags') == ['manual_or_corrected'] and monday.get('status') == 'recorded', monday)
    check('overnight: Tuesday (holiday, nothing started) not listed', HOLIDAY not in days, sorted(days))
    check('overnight: late start flagged', 'late' in days.get('2026-03-04', {}).get('flags', []), days.get('2026-03-04'))
    check('overnight: Thursday shift expected (no record)', days.get('2026-03-05', {}).get('status') == 'no_record', days.get('2026-03-05'))

    # Supervisor scope: units below their own, and everyone reporting to them
    # (The division supervisor: the ministry itself has no supervisor account, so the leave
    # test can use a unit directly under the ministry as "no supervisor".)
    division_sup = t.ensure_account(admin, 'test-orgsup-ministry', {'display_name': 'Test Division Supervisor', 'role': 'supervisor', 'department_id': division})
    status, body = division_sup.call('GET', '/reference')
    seen = {e['employee_id'] for e in body['employees']}
    check('division supervisor sees staff in the division and the units below it', {'SIG-ORGT-001', 'SIG-ORGT-002'} <= seen, seen)
    check('division supervisor does not see the ministry above or other units', not {'SIG-ORGT-003', 'SIG-TEST-001'} & seen, seen)
    # A supervisor account needs no unit: without one they see only the people who report to them.
    leader = t.ensure_account(admin, 'test-orgsup-leader', {'display_name': 'Test Team Leader', 'role': 'supervisor', 'department_id': None, 'employee_id': 'SIG-ORGT-003'})
    status, body = leader.call('GET', '/reference')
    seen = {e['employee_id'] for e in body.get('employees', [])}
    check('supervisor without a unit sees only their reports (and themselves)', 'SIG-ORGT-001' in seen and not seen - {'SIG-ORGT-001', 'SIG-ORGT-003'}, seen)
    status, days = report(leader, 'SIG-ORGT-001')
    check('a supervisor sees the people who report to them, wherever they are placed', status == 200 and days.get('2026-03-02'), status)
    status, days = report(leader, 'SIG-ORGT-002')
    check('… but not others in those units', status == 200 and not days, f'{status} {len(days)}')

    # CSV carries schedule and holiday columns
    status, csv = hr.call('GET', f'/reports/attendance.csv?from={WEEK[0]}&to={WEEK[1]}&employee_id=SIG-ORGT-002')
    check('CSV has scheduled_hours and holiday columns', isinstance(csv, str) and 'scheduled_hours' in csv.splitlines()[0] and ',holiday,' in csv.splitlines()[0], str(csv)[:120])

    # Audit and clean-up
    status, body = admin.call('GET', '/audit?action=org.')
    check('organisation changes are audited', {'org.placement_updated'} <= {e['action'] for e in body.get('events', [])}, status)
    status, body = admin.call('GET', '/schedules?year=2026')
    for h in body['holidays']:
        if h['name'].startswith('TEST '):
            status, _ = admin.call('DELETE', f'/holidays/{h["id"]}')
            check('test holiday removed', status == 204, status)

    check('test schedules removed (Work schedules shows real ones only)', remove_test_schedules())

    print(f'\n{"All checks passed" if not t.failures else f"{len(t.failures)} check(s) failed"}')
    raise SystemExit(1 if t.failures else 0)


if __name__ == '__main__':
    main()
