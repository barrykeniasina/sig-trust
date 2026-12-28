// Run with node tests/navigation.mjs from apps/attendance-web.
import assert from 'node:assert/strict';
import { createServer } from 'vite';

const server = await createServer({
  configFile: false, server: { middlewareMode: true, ws: false, hmr: false, watch: null },
  optimizeDeps: { noDiscovery: true },
});
try {
  const { activeItem, navigationFor, routeAccess, leaveTab } = await server.ssrLoadModule('/src/navigation.ts');
  const self = { notice_board: ['read'], self_service: ['read', 'create'] };
  const advisor = { employee_id: 'A', permissions: self };
  const officer = { ...advisor, permissions: { ...self, my_leave: ['read'] } };
  const reviewer = { ...advisor, approver: true };
  const supervisor = { ...officer, scope: 'team', permissions: { ...officer.permissions,
    reports: ['read'], attendance_review: ['read'], absence: ['read'], leave_approval: ['read'] } };
  const acting = { acting_for: [{ username: 'supervisor' }] };
  const corporate = { permissions: { reports: ['read'], leave_admin: ['read'] } };
  const hr = { reporting_access: 'view', permissions: { organisation: ['read'], leave_admin: ['read', 'update'] } };
  const reporting = { reporting_access: 'view' };
  const admin = { role: 'super_admin', permissions: { users: ['read'], roles: ['read'], notices: ['read'] } };
  const items = user => navigationFor(user).flatMap(g => g.items.map(i => i.to));
  const current = (user, path, query) => activeItem(navigationFor(user), path, query)?.to;
  for (const user of [advisor, officer, reviewer, supervisor, acting, corporate, hr, reporting, admin, {}]) {
    const destinations = items(user);
    assert.equal(destinations.length, new Set(destinations).size);
    for (const [path, allowed] of Object.entries(routeAccess)) {
      assert.equal(destinations.some(to => to.split('?')[0] === path), allowed(user), path);
    }
    for (const to of destinations) {
      const { pathname, search } = new URL(to, 'https://example.org');
      assert.equal(current(user, pathname, search), to);
    }
  }
  assert.deepEqual(items({}), []);
  assert(!items(officer).includes("/applications"));
  assert(items({ ...officer, application_login: true }).includes("/applications"));
  assert(!items(officer).includes("/manage-applications"));
  assert(items(admin).includes("/manage-applications"));
  assert(items(officer).includes('/announcements'));
  assert(!items(admin).includes('/announcements'));
  assert(items(admin).includes('/manage-notices'));
  assert(!items(officer).includes('/manage-notices'));
  assert.deepEqual(navigationFor(officer).map(g => g.group), ['My Workspace']);
  assert.equal(items(officer)[0], '/my-requests');
  assert(items(advisor).includes('/my-requests'));
  assert(items(advisor).includes('/my-documents'));
  assert(!items(admin).includes('/my-documents'));
  assert(!items(admin).includes('/my-requests'));
  assert(!items({ ...officer, employee_id: null }).includes('/my-requests'));
  assert.equal(current(officer, '/my-requests', '?request=leave-12'), '/my-requests');
  assert(items(officer).includes('/my-leave'));
  assert(!items(advisor).includes('/my-leave'));
  assert(!items(reviewer).includes('/my-leave'));
  assert(items(reviewer).includes('/leave'));
  for (const user of [reviewer, acting, hr]) assert(items(user).includes('/my-approvals'));
  for (const user of [officer, advisor, corporate, reporting, supervisor]) assert(!items(user).includes('/my-approvals'));
  const decides = { ...supervisor, permissions: { ...supervisor.permissions, absence: ['read', 'update'] } };
  assert.equal(navigationFor(decides).find(g => g.group === 'Tasks & Approvals').items[0].to, '/my-approvals');
  assert(items(acting).includes('/leave'));
  assert(!items(supervisor).includes('/leave?tab=balances'));
  assert(items(supervisor).includes('/today'));
  assert(items(supervisor).includes('/my-team'));
  const standIn = { ...officer, scope: 'own', acting_for: [{ username: 's' }], permissions: { ...officer.permissions, reports: ['read'] } };
  assert(items(standIn).includes('/today'));
  for (const user of [standIn, acting, corporate, hr, admin, { ...supervisor, scope: 'organisation' }]) assert(!items(user).includes('/my-team'));
  assert(!items(corporate).includes('/payroll'));
  assert(items(admin).includes('/application-access'));
  assert.equal(current(hr, '/leave', '?tab=records'), '/leave?tab=balances');
  assert.equal(current(hr, '/leave', '?tab=types&request=91'), '/leave');
  assert.equal(current(reviewer, '/leave', '?tab=balances'), '/leave');
  assert.equal(leaveTab(new URLSearchParams('tab=types'), true), 'types');
  assert.equal(leaveTab(new URLSearchParams('tab=unknown'), true), 'approvals');
  assert.equal(current(reporting, '/organisation', ''), '/organisation?view=reporting-lines');
  assert.equal(current(officer, '/me', '?tab=days'), '/me');
  assert(!items({ ...advisor, employee_id: null }).includes('/me?tab=identity'));
  console.log('Navigation checks passed for 10 permission profiles.');
} finally {
  await server.close();
}
