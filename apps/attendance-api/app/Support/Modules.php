<?php

namespace App\Support;

/**
 * The modules of SIG Workforce and what Create, Read, Update and Delete mean in
 * each. A role holds any of the four actions per module (role_permissions). Which
 * people a role sees is its scope: own (only themselves), team (their unit, the units
 * below it, and everyone who reports to them), organisation (the ministry, division or
 * unit assigned to the account and everything below it: HR and ministry administrators),
 * or all (the Administrator and auditors).
 */
final class Modules
{
    public const ACTIONS = ['create', 'read', 'update', 'delete'];

    /** module => [name, group, [action => meaning]]; actions not listed do not apply. */
    public const ALL = [
        'self_service' => ['My attendance', 'Overview', [
            'create' => 'Clock in and out on the web, request corrections, give reasons, get a wallet credential',
            'read' => 'See own attendance',
        ]],
        'my_leave' => ['My leave', 'Overview', [
            'create' => 'Request leave and correct returned requests',
            'read' => 'See own leave, balances and leave forms',
        ]],
        'reports' => ['Attendance reports', 'Overview', [
            'read' => 'View and export attendance reports (within scope)',
        ]],
        'performance' => ['Attendance performance', 'Overview', [
            'read' => "See each person's measures, bands and the watch list in the Summary report (within scope)",
        ]],
        'attendance_review' => ['Corrections and photo checks', 'Workflows', [
            'create' => 'Record manual clock-ins and clock-outs',
            'read' => 'See correction requests and photo checks (within scope)',
            'update' => 'Decide corrections and photo checks (within scope)',
        ]],
        'absence' => ['Absence and lateness reasons', 'Workflows', [
            'create' => "Record why someone was absent or late, with a doctor's report or other document (within scope)",
            'read' => 'See absence and lateness reasons and their documents (within scope)',
            'update' => 'Accept or reject absence and lateness reasons (within scope; never one they recorded)',
        ]],
        'leave_approval' => ['Leave approvals', 'Workflows', [
            'read' => 'See leave requests (within scope)',
            'update' => 'Give the supervisor decision (within scope)',
        ]],
        'leave_admin' => ['Leave administration', 'Workflows', [
            'create' => 'Record leave directly',
            'read' => 'See balances, leave records and leave types',
            'update' => 'Give the HR decision, set balances, carry over',
            'delete' => 'Cancel approved leave and leave records',
        ]],
        'directory_changes' => ['Manager changes', 'Workflows', [
            'update' => 'Confirm Entra supervisors and act on manager changes (within scope)',
        ]],
        'notice_board' => ['Announcement board and circulars', 'Announcements & Circulars', [
            'read' => 'Read addressed notices on Home and the board, download circulars and receive notice emails',
        ]],
        'notices' => ['Manage notices', 'Announcements & Circulars', [
            'read' => 'View draft, scheduled and archived notices within scope',
            'create' => 'Write and edit drafts within scope',
            'update' => 'Publish and withdraw notices within scope. Only the Administrator can publish to all staff',
        ]],
        'notice_email' => ['Email distribution', 'Announcements & Circulars', [
            'update' => 'Preview recipients, send email, attach PDFs and retry failures. Requires Manage notices Read and Update',
        ]],
        'workflows' => ['Workflows', 'Administration', [
            'create' => 'Draft workflows, record office holders and teams (within scope)',
            'read' => 'See workflows, offices and teams (within scope)',
            'update' => 'Publish and retire workflows, reassign steps nobody can take (within scope)',
        ]],
        'people' => ['People and credentials', 'People', [
            'create' => 'Add employees, issue wallet credentials, print QR cards',
            'read' => 'See employees, photos and cards',
            'update' => 'Take and confirm photos, reprint cards, sync Entra ID',
            'delete' => 'Cancel QR cards',
        ]],
        'registrations' => ['Self-registrations', 'People', [
            'read' => 'See registration requests',
            'update' => 'Approve or reject registration requests',
        ]],
        'organisation' => ['Organisation', 'People', [
            'create' => 'Add units (within scope; ministries: everyone scope only)',
            'read' => 'See units and placements (within scope)',
            'update' => 'Change units, place new staff in a unit, move people (within scope)',
        ]],
        'reporting_lines' => ['Reporting lines', 'People', [
            'read' => 'See the reporting chart (within scope, where the Directory module is on)',
            'update' => 'Refresh from Entra; link Entra groups to units (everyone scope only)',
        ]],
        'directory' => ['Employee directory', 'People', [
            'create' => 'Link directory members to employee records (within scope)',
            'read' => 'See the employee directory (within scope, where the Directory module is on)',
            'update' => 'Review placements, remove staff links (within scope); approve groups (everyone scope only)',
        ]],
        'schedules' => ['Schedules, holidays and leave types', 'People', [
            'create' => 'Add schedules, public holidays and leave types',
            'read' => 'See schedules and holidays',
            'update' => 'Change schedules and leave types',
            'delete' => 'Remove public holidays',
        ]],
        'payroll_check' => ['Payroll headcount check', 'People', [
            'create' => 'Upload payroll staff lists',
            'read' => 'See headcount results',
            'update' => 'Record the outcome of each finding',
            'delete' => 'Remove an uploaded payroll list',
        ]],
        'devices' => ['Kiosks, sites and kiosk settings', 'Administration', [
            'create' => 'Register kiosks and sites',
            'read' => 'See kiosks, sites and settings',
            'update' => 'Enable or disable kiosks, change kiosk settings',
            'delete' => 'Delete sites (restored under Deleted items)',
        ]],
        'users' => ['User accounts', 'Administration', [
            'create' => 'Create accounts (within scope)',
            'read' => 'See accounts (within scope)',
            'update' => 'Change roles, enable or disable accounts (within scope)',
            'delete' => 'Delete accounts (restored under Deleted items)',
        ]],
        'roles' => ['Roles and permissions', 'Administration', [
            'create' => 'Add roles',
            'read' => 'See roles and their permissions',
            'update' => 'Change what roles may do',
            'delete' => 'Remove unused roles',
        ]],
        'audit' => ['Audit trail', 'Administration', [
            'read' => 'See the audit trail',
        ]],
    ];

    public const SCOPES = ['own', 'team', 'organisation', 'all'];

    /**
     * Roles with these scopes are given only by someone whose own scope is "all" (the
     * Administrator): HR officers and ministry administrators are assigned to their ministry,
     * division or unit centrally. Ministry administrators give officer and supervisor roles.
     */
    public const CENTRALLY_ASSIGNED_SCOPES = ['organisation', 'all'];

    /** The role that always keeps user and role management (see LOCKED). */
    public const LOCKED_ROLE = 'super_admin';

    /**
     * Built-in roles: code => [name, scope, description, [module => 'CRUD letters']].
     * Chosen so each role does its job and no more. HR and ministry administrators work within
     * their organisation; only the Administrator (code super_admin) has full access: everything
     * HR does in every ministry, plus system-wide settings (schedules, holidays, leave types,
     * kiosks, roles) and creating the HR officers of each ministry, division and unit.
     */
    public const DEFAULT_ROLES = [
        'officer' => ['Officer', 'own', 'Clocks in, sees own attendance, requests corrections and leave.', [
            'notice_board' => 'R', 'self_service' => 'CR', 'my_leave' => 'CR',
        ]],
        'advisor' => ['Advisor (attendance only)', 'own', 'Clocks in and out, sees own attendance and requests corrections. No leave in Workforce.', [
            'notice_board' => 'R', 'self_service' => 'CR',
        ]],
        'supervisor' => ['Supervisor', 'team', 'Reviews and approves for their unit and the people who report to them.', [
            'notice_board' => 'R', 'self_service' => 'CR', 'my_leave' => 'CR', 'reports' => 'R', 'performance' => 'R', 'attendance_review' => 'CRU', 'absence' => 'CRU', 'leave_approval' => 'RU',
        ]],
        'hr' => ['HR officer', 'organisation', 'Runs people, leave, placements and the payroll check for their ministry or division.', [
            'notice_board' => 'R', 'self_service' => 'CR', 'my_leave' => 'CR', 'reports' => 'R', 'performance' => 'R', 'attendance_review' => 'CRU', 'absence' => 'CRU', 'leave_approval' => 'RU',
            'leave_admin' => 'CRUD', 'people' => 'CRUD', 'registrations' => 'RU', 'organisation' => 'CRU',
            'schedules' => 'R', 'payroll_check' => 'CRUD',
        ]],
        'corporate_services' => ['Corporate Services officer', 'organisation', 'Sees attendance reports, staff, teams, schedules and leave records of their ministry or division. Changes nothing.', [
            'notice_board' => 'R', 'self_service' => 'CR', 'my_leave' => 'CR', 'reports' => 'R', 'performance' => 'R', 'leave_admin' => 'R', 'people' => 'R', 'organisation' => 'R', 'schedules' => 'R',
        ]],
        'admin' => ['Ministry administrator', 'organisation', 'Sets up their ministry or division: units, people and officer and supervisor accounts. Decides absence and lateness reasons; does not decide leave or corrections.', [
            'notice_board' => 'R', 'self_service' => 'CR', 'my_leave' => 'CR', 'reports' => 'R', 'performance' => 'R', 'absence' => 'RU', 'leave_approval' => 'R', 'leave_admin' => 'R',
            'people' => 'CRUD', 'registrations' => 'RU', 'organisation' => 'CRU', 'schedules' => 'R',
            'payroll_check' => 'R', 'users' => 'CRU',
        ]],
        'super_admin' => ['Administrator', 'all', 'Full access: everything HR does, in every ministry. Sets up ministries, divisions and units, creates the HR officers of each, and runs system-wide settings, kiosks and roles.', [
            'notice_board' => 'R', 'self_service' => 'CR', 'my_leave' => 'CR', 'reports' => 'R', 'performance' => 'R', 'attendance_review' => 'CRU', 'absence' => 'CRU', 'leave_approval' => 'RU',
            'leave_admin' => 'CRUD', 'people' => 'CRUD', 'registrations' => 'RU', 'organisation' => 'CRU',
            'reporting_lines' => 'RU', 'directory' => 'CRU', 'directory_changes' => 'U', 'workflows' => 'CRU', 'notices' => 'CRU', 'notice_email' => 'U',
            'schedules' => 'CRUD', 'payroll_check' => 'CRUD', 'devices' => 'CRUD', 'users' => 'CRUD', 'roles' => 'CRUD', 'audit' => 'R',
        ]],
        'auditor' => ['Auditor', 'all', 'Reads reports, the payroll check and the audit trail. Changes nothing.', [
            'notice_board' => 'R', 'self_service' => 'CR', 'my_leave' => 'CR', 'reports' => 'R', 'leave_admin' => 'R', 'payroll_check' => 'R', 'audit' => 'R',
        ]],
    ];

    /** Permissions the Administrator role (super_admin) always keeps, so nobody can lock everyone out. */
    public const ADMIN_LOCKED = ['users' => ['read', 'update'], 'roles' => ['read', 'update']];

    public static function applies(string $module, string $action): bool
    {
        return isset(self::ALL[$module][2][$action]);
    }
}
