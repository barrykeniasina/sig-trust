"""End-to-end test of soft delete (Administration → Deleted items).

Removing a public holiday, a payroll staff list or a custom role only marks it deleted: it
disappears from the app, appears under Deleted items for whoever may delete it (within
their scope), and can be restored, unless an item with the same name, date or file has
been added since. Photos are not covered: a purged photo is gone for good.

Test data is synthetic. Items named "TEST SD …" are removed for good at the end, so
Deleted items shows only real deletions.
"""
import importlib.util
import subprocess

import siglib

spec = importlib.util.spec_from_file_location('attendance_test', siglib.ROOT / 'scripts/test-attendance.py')
t = importlib.util.module_from_spec(spec)
spec.loader.exec_module(t)
check, Portal, ENV = t.check, t.Portal, t.ENV
API_CONTAINER = 'sig-digital-trust-attendance-api-1'
HOLIDAY = '2026-02-17'


def deleted(portal):
    status, body = portal.call('GET', '/deleted')
    return status, body.get('items', []) if isinstance(body, dict) else []


def find(items, kind, item_id):
    return next((i for i in items if i['type'] == kind and i['id'] == item_id), None)


def purge_test_items():
    """Removes "TEST SD" items (and any "TEST …" items the other tests soft-deleted) for good."""
    php = (
        "DB::table('public_holidays')->whereNotNull('deleted_at')->where('name','like','TEST %')->delete();"
        "DB::table('payroll_runs')->whereNotNull('deleted_at')->where('label','like','TEST %')->delete();"
        "$ids = DB::table('roles')->whereNotNull('deleted_at')->where('code','like','test_sd_%')->pluck('id')->all();"
        "DB::table('role_permissions')->whereIn('role_id', $ids ?: [0])->delete();"
        "DB::table('roles')->whereIn('id', $ids ?: [0])->delete();"
    )
    subprocess.run(['docker', 'exec', '-e', 'HOME=/tmp', API_CONTAINER, 'php', 'artisan', 'tinker', '--execute', php],
                   capture_output=True, timeout=120)


def main():
    admin = Portal('admin', ENV['ATTENDANCE_ADMIN_PASSWORD'])
    officer = Portal('officer1', ENV['ATTENDANCE_DEMO_PASSWORD'])
    hr = t.test_hr(admin)
    hr1 = Portal('hr1', ENV['ATTENDANCE_DEMO_PASSWORD'])
    purge_test_items()

    status, _ = deleted(officer)
    check('officers have no Deleted items (403)', status == 403, status)

    # Public holiday
    status, out = admin.call('POST', '/holidays', {'date': HOLIDAY, 'name': 'TEST SD Holiday', 'province': None})
    check('holiday added', status == 201, f'{status} {out}')
    holiday = out.get('id')
    status, _ = admin.call('DELETE', f'/holidays/{holiday}')
    check('holiday removed', status == 204, status)
    status, body = admin.call('GET', '/schedules?year=2026')
    check('removed holiday no longer listed', not any(h['id'] == holiday for h in body.get('holidays', [])), status)
    status, items = deleted(admin)
    item = find(items, 'holiday', holiday)
    check('removed holiday is under Deleted items, with who removed it', item and item['deleted_by_name'], item)
    status, out = admin.call('POST', '/holidays', {'date': HOLIDAY, 'name': 'TEST SD Holiday again', 'province': None})
    check('the same date can be used again after removal', status == 201, f'{status} {out}')
    again = out.get('id')
    status, out = admin.call('POST', f'/deleted/holiday/{holiday}/restore')
    check('restore refused while another holiday has that date (409)', status == 409 and out.get('error') == 'HOLIDAY_EXISTS', f'{status} {out}')
    admin.call('DELETE', f'/holidays/{again}')
    status, out = admin.call('POST', f'/deleted/holiday/{holiday}/restore')
    check('holiday restored', status == 200, f'{status} {out}')
    status, body = admin.call('GET', '/schedules?year=2026')
    check('restored holiday is listed again', any(h['id'] == holiday for h in body.get('holidays', [])), status)
    status, items = deleted(admin)
    check('restored holiday left Deleted items', not find(items, 'holiday', holiday), status)
    admin.call('DELETE', f'/holidays/{holiday}')

    # Payroll staff list: within scope
    csv = 'Employee Number,Full Name\nGHOST-SD-1,Nobody\n'
    upload = {'label': 'TEST SD payroll', 'period_from': '2026-11-02', 'period_to': '2026-11-06', 'file_name': 'sd.csv', 'csv': csv}
    status, out = hr.call('POST', '/payroll/runs', upload)
    check('HR uploads a payroll list', status == 201, f'{status} {out}')
    run = out.get('id')
    status, _ = hr.call('DELETE', f'/payroll/runs/{run}')
    check('HR removes it', status == 204, status)
    status, _ = hr.call('GET', f'/payroll/runs/{run}')
    check('removed payroll list cannot be opened (404)', status == 404, status)
    status, items = deleted(hr)
    check("it is under HR's Deleted items", find(items, 'payroll_run', run), [i['type'] for i in items])
    status, items = deleted(hr1)
    check("HR of another ministry does not see it", not find(items, 'payroll_run', run), status)
    status, out = hr1.call('POST', f'/deleted/payroll_run/{run}/restore')
    check('HR of another ministry cannot restore it (404)', status == 404, f'{status} {out}')
    status, out = hr.call('POST', '/payroll/runs', upload)
    check('the same file can be uploaded again after removal', status == 201, f'{status} {out}')
    second = out.get('id')
    status, out = hr.call('POST', f'/deleted/payroll_run/{run}/restore')
    check('restore refused while the same file is there (409)', status == 409 and out.get('error') == 'PAYROLL_DUPLICATE', f'{status} {out}')
    hr.call('DELETE', f'/payroll/runs/{second}')
    status, out = hr.call('POST', f'/deleted/payroll_run/{run}/restore')
    check('HR restores the payroll list', status == 200, f'{status} {out}')
    status, body = hr.call('GET', f'/payroll/runs/{run}')
    check('restored payroll list opens with its lines', status == 200 and body.get('run', body).get('line_count', 1) == 1, status)
    hr.call('DELETE', f'/payroll/runs/{run}')

    # Custom role
    status, out = admin.call('POST', '/roles', {'code': 'test_sd_role', 'name': 'TEST SD Role', 'scope': 'own', 'description': 'soft delete test',
                                                'permissions': {'self_service': ['read']}})
    if status == 422 and 'code' in out.get('errors', {}):
        status = 201  # left over from an interrupted run: purged below
    check('custom role added', status == 201, f'{status} {out}')
    status, body = admin.call('GET', '/roles')
    role = next((r for r in body.get('roles', []) if r['code'] == 'test_sd_role'), None)
    status, _ = admin.call('DELETE', f'/roles/{role["id"]}') if role else (0, None)
    check('custom role removed', status == 204, status)
    status, out = admin.call('POST', '/users', {'username': 'test-sd-user', 'display_name': 'x', 'role': 'test_sd_role', 'password': 'x' * 16})
    check('a removed role cannot be given to an account (422)', status == 422, f'{status} {out}')
    status, out = admin.call('POST', '/roles', {'code': 'test_sd_role', 'name': 'TEST SD Other', 'scope': 'own', 'description': 'x', 'permissions': {}})
    check('a removed role keeps its code (422)', status == 422, f'{status} {out}')
    status, out = admin.call('POST', f'/deleted/role/{role["id"]}/restore') if role else (0, {})
    check('role restored', status == 200, f'{status} {out}')
    status, body = admin.call('GET', '/roles')
    check('restored role is listed again', any(r['code'] == 'test_sd_role' for r in body.get('roles', [])), status)
    status, out = hr.call('POST', f'/deleted/role/{role["id"]}/restore') if role else (0, {})
    check('HR cannot restore roles (403)', status == 403, f'{status} {out}')
    if role:
        admin.call('DELETE', f'/roles/{role["id"]}')

    purge_test_items()
    status, items = deleted(admin)
    check('test items cleaned up', not any((i['name'] or '').startswith('TEST') for i in items), [i['name'] for i in items][:5])
    print(f'\n{"All checks passed" if not t.failures else f"{len(t.failures)} check(s) failed"}')
    raise SystemExit(1 if t.failures else 0)


if __name__ == '__main__':
    main()
