import { may, type User } from './auth';
import {
  BarChart3, LayoutGrid, Blocks, CalendarCheck, CalendarDays, CalendarPlus, ClipboardCheck, Clock,
  Megaphone, ContactRound, FileText, Files, FolderOpen, ListChecks, IdCard, KeyRound, Mail, Network, Scale, ScrollText, Settings,
  ShieldCheck, Trash2, UserCheck, Users, Workflow, type LucideIcon,
} from 'lucide-react';

// Route permissions remain independent of the shortcuts displayed in each menu.
type Access = (user: User) => boolean;
export const routeAccess = {
  '/applications': u => !!u.application_login,
  '/manage-applications': u => u.role === 'super_admin',
  '/announcements': u => may(u, 'notice_board'),
  '/manage-notices': u => u.scope !== 'own' && may(u, 'notices'),
  '/my-requests': (u) => !!u.employee_id && (may(u, 'my_leave') || may(u, 'self_service')),
  '/my-documents': (u) => !!u.employee_id && (may(u, 'my_leave') || may(u, 'self_service')),
  // The same rule as MyApprovals::sources: who may be asked to decide, not who may only read.
  '/my-approvals': (u) => may(u, 'leave_approval', 'update') || may(u, 'leave_admin', 'update') || !!u.approver || !!u.acting_for?.length
    || (may(u, 'attendance_review') && may(u, 'attendance_review', 'update')) || (may(u, 'absence') && may(u, 'absence', 'update')),
  '/me': (u) => may(u, 'self_service'),
  '/my-leave': (u) => may(u, 'my_leave') && !!u.employee_id,
  // Supervisors only. Standing in for one does not open it for now.
  '/my-team': (u) => u.scope === 'team' && may(u, 'reports'),
  '/today': (u) => may(u, 'reports') && (u.scope !== 'own' || !!u.acting_for?.length),
  '/reports': (u) => may(u, 'reports'),
  '/summary': (u) => may(u, 'reports'),
  '/directory-changes/supervisors': (u) => !!u.supervisor_confirmation,
  '/corrections': (u) => may(u, 'attendance_review') || (may(u, 'self_service', 'create') && !!u.employee_id),
  '/absence': (u) => may(u, 'absence') || (may(u, 'self_service', 'create') && !!u.employee_id),
  '/leave': (u) => may(u, 'leave_approval') || may(u, 'leave_admin') || !!u.approver || !!u.acting_for?.length,
  '/acting': (u) => u.scope === 'team' || may(u, 'leave_admin', 'update') || may(u, 'users', 'update') || !!u.acting_for?.length,
  '/people': (u) => may(u, 'people'),
  '/employee-directory': (u) => !!u.directory_access,
  '/organisation': (u) => may(u, 'organisation') || !!u.reporting_access,
  '/schedules': (u) => may(u, 'schedules'),
  '/payroll': (u) => may(u, 'payroll_check'),
  '/admin': (u) => may(u, 'devices') || may(u, 'users'),
  '/roles': (u) => may(u, 'roles'),
  '/workflows': (u) => may(u, 'workflows'),
  '/modules': (u) => u.role === 'super_admin',
  '/application-access': (u) => u.role === 'super_admin',
  '/email-delivery': (u) => u.role === 'super_admin',
  '/audit': (u) => may(u, 'audit'),
  '/deleted': (u) => may(u, 'schedules', 'delete') || may(u, 'payroll_check', 'delete') || may(u, 'roles', 'delete') || may(u, 'people', 'delete') || may(u, 'devices', 'delete'),
} satisfies Record<string, Access>;

type Path = keyof typeof routeAccess;
type Item = { to: string; label: string; icon: LucideIcon; show: Access };
export type Group = { group: string; items: Item[] };

function page(path: Path, label: string, icon: LucideIcon, visible?: Access, query = ''): Item {
  return { to: path + query, label, icon, show: u => routeAccess[path](u) && (!visible || visible(u)) };
}

const groups: Group[] = [
  {
    group: 'My Workspace',
    items: [
      page('/my-requests', 'My Requests', Files),
      page('/my-documents', 'My Documents', FolderOpen),
      page('/me', 'My Attendance', CalendarCheck),
      page('/my-leave', 'My Leave', CalendarPlus),
      page('/announcements', 'Announcements & Circulars', Megaphone),
      page('/applications', 'SIG Applications', LayoutGrid),
      page('/me', 'My Identity', IdCard, u => !!u.employee_id, '?tab=identity'),
      page('/corrections', 'My Corrections', ClipboardCheck, u => !may(u, 'attendance_review')),
      page('/absence', 'My Absence & Lateness', FileText, u => !may(u, 'absence')),
    ],
  },
  {
    group: 'Tasks & Approvals',
    items: [
      page('/my-approvals', 'My Approvals', ListChecks),
      page('/leave', 'Leave Approvals', CalendarDays),
      page('/corrections', 'Attendance Corrections', ClipboardCheck, u => may(u, 'attendance_review')),
      page('/absence', 'Absence & Lateness', FileText, u => may(u, 'absence')),
      page('/directory-changes/supervisors', 'Supervisor Confirmations', UserCheck),
      page('/acting', 'Stand-ins', UserCheck),
    ],
  },
  {
    group: 'My Team',
    items: [
      page('/my-team', 'Team Overview & Calendar', Users),
      page('/today', 'Today’s Attendance', Clock),
      page('/organisation', 'Reporting Lines', Network, u => !!u.reporting_access, '?view=reporting-lines'),
    ],
  },
  {
    group: 'Workforce Management',
    items: [
      page('/people', 'People & Credentials', IdCard),
      page('/employee-directory', 'Employee Directory', ContactRound),
      page('/organisation', 'Organisation', Network, u => may(u, 'organisation')),
      page('/leave', 'Leave Management', CalendarDays, u => may(u, 'leave_admin'), '?tab=balances'),
      page('/schedules', 'Work Schedules', Clock),
      page('/payroll', 'Payroll Headcount Check', Scale),
    ],
  },
  {
    group: 'Reports & Insights',
    items: [
      page('/reports', 'Attendance Reports', BarChart3),
      page('/summary', 'Summary Reports', BarChart3),
    ],
  },
  {
    group: 'Administration',
    items: [
      page('/admin', 'Kiosks & Accounts', Settings),
      page('/roles', 'Roles & Permissions', ShieldCheck),
      page('/workflows', 'Approval Workflows', Workflow),
      page('/modules', 'Modules', Blocks),
      page('/application-access', 'Application Access', KeyRound),
      page('/manage-applications', 'Manage SIG Applications', LayoutGrid),
      page('/manage-notices', 'Manage Notices', Megaphone),
      page('/email-delivery', 'Email Delivery', Mail),
      page('/audit', 'Audit Trail', ScrollText),
      page('/deleted', 'Deleted Items', Trash2),
    ],
  },
];

export function navigationFor(user: User): Group[] {
  return groups.map(g => ({ ...g, items: g.items.filter(item => item.show(user)) })).filter(g => g.items.length);
}

export function leaveTab(params: URLSearchParams, canManage: boolean) {
  const tab = params.get('tab');
  return canManage && !params.has('request') && (tab === 'balances' || tab === 'records' || tab === 'types')
    ? tab : 'approvals';
}

export function activeItem(groups: Group[], pathname: string, search: string) {
  const params = new URLSearchParams(search);
  const links = groups.flatMap(group => group.items);
  const path = pathname.replace(/\/$/, '');
  const find = (to: string) => links.find(item => item.to === to);
  if (path === '/me' && params.get('tab') === 'identity') return find('/me?tab=identity') ?? find(path);
  if (path === '/organisation' && (params.get('view') === 'reporting-lines' || !find(path))) {
    return find('/organisation?view=reporting-lines') ?? find(path);
  }
  if (path === '/leave' && leaveTab(params, !!find('/leave?tab=balances')) !== 'approvals') {
    return find('/leave?tab=balances');
  }
  return find(path.startsWith('/reports/person/') ? '/reports' : path);
}
