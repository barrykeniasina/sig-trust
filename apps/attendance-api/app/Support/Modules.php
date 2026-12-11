<?php

namespace App\Support;

/**
 * The modules of SIG Smart Attendance and what Create, Read, Update and Delete mean in
 * each. A role holds any of the four actions per module (role_permissions). Which
 * people a role sees is its scope: own (only themselves), team (their unit, the units
 * below it, and everyone who reports to them), or all.
 */
final class Modules
{
    public const ACTIONS = ['create', 'read', 'update', 'delete'];

    /** module => [name, group, [action => meaning]]; actions not listed do not apply. */
    public const ALL = [
        'self_service' => ['My attendance and leave', 'Overview', [
            'create' => 'Request corrections and leave, get a wallet credential',
            'read' => 'See own attendance, leave and balances',
        ]],
        'reports' => ['Attendance reports', 'Overview', [
            'read' => 'View and export attendance reports (within scope)',
        ]],
        'attendance_review' => ['Corrections and photo checks', 'Workflows', [
            'create' => 'Record manual clock-ins and clock-outs',
            'read' => 'See correction requests and photo checks (within scope)',
            'update' => 'Decide corrections and photo checks (within scope)',
        ]],
        'leave_approval' => ['Leave approvals', 'Workflows', [
            'read' => 'See leave requests (within scope)',
            'update' => 'Give the supervisor decision (within scope)',
        ]],
        'leave_admin' => ['Leave administration', 'Workflows', [
            'create' => 'Record leave directly, add leave types',
            'read' => 'See balances, leave records and leave types',
            'update' => 'Give the HR decision, set balances, carry over, edit leave types',
            'delete' => 'Cancel approved leave and leave records',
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
            'create' => 'Add units',
            'read' => 'See units and placements',
            'update' => 'Change units and where people work',
        ]],
        'schedules' => ['Work schedules and holidays', 'People', [
            'create' => 'Add schedules and public holidays',
            'read' => 'See schedules and holidays',
            'update' => 'Change schedules',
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
        ]],
        'users' => ['User accounts', 'Administration', [
            'create' => 'Create accounts',
            'read' => 'See accounts',
            'update' => 'Change roles, enable or disable accounts',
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

    public const SCOPES = ['own', 'team', 'all'];

    /**
     * Built-in roles: code => [name, scope, description, [module => 'CRUD letters']].
     * Chosen so each role does its job and no more; administrators keep system set-up but
     * do not decide leave or attendance, auditors only read.
     */
    public const DEFAULT_ROLES = [
        'officer' => ['Officer', 'own', 'Clocks in, sees own attendance, requests corrections and leave.', [
            'self_service' => 'CR',
        ]],
        'supervisor' => ['Supervisor', 'team', 'Reviews and approves for their unit and the people who report to them.', [
            'self_service' => 'CR', 'reports' => 'R', 'attendance_review' => 'CRU', 'leave_approval' => 'RU',
        ]],
        'hr' => ['HR officer', 'all', 'Runs people, leave, schedules and the payroll check for the whole organisation.', [
            'self_service' => 'CR', 'reports' => 'R', 'attendance_review' => 'CRU', 'leave_approval' => 'RU',
            'leave_admin' => 'CRUD', 'people' => 'CRUD', 'registrations' => 'RU', 'organisation' => 'CRU',
            'schedules' => 'CRUD', 'payroll_check' => 'CRUD',
        ]],
        'admin' => ['Administrator', 'all', 'Sets up the system: accounts, roles, kiosks, structure. Does not decide leave or attendance.', [
            'self_service' => 'CR', 'reports' => 'R', 'leave_approval' => 'R', 'leave_admin' => 'R',
            'people' => 'CRUD', 'registrations' => 'RU', 'organisation' => 'CRU', 'schedules' => 'CRUD',
            'payroll_check' => 'R', 'devices' => 'CRU', 'users' => 'CRU', 'roles' => 'CRUD', 'audit' => 'R',
        ]],
        'auditor' => ['Auditor', 'all', 'Reads reports, the payroll check and the audit trail. Changes nothing.', [
            'self_service' => 'CR', 'reports' => 'R', 'leave_admin' => 'R', 'payroll_check' => 'R', 'audit' => 'R',
        ]],
    ];

    /** Permissions the administrator role always keeps, so nobody can lock everyone out. */
    public const ADMIN_LOCKED = ['users' => ['read', 'update'], 'roles' => ['read', 'update']];

    public static function applies(string $module, string $action): bool
    {
        return isset(self::ALL[$module][2][$action]);
    }
}
