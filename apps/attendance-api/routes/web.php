<?php

use App\Http\Controllers\Api\SigApplicationController;
use App\Http\Controllers\Api\ApplicationAccessController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\MyApprovalController;
use App\Http\Controllers\Api\MyDocumentController;
use App\Http\Controllers\Api\MyRequestController;
use App\Http\Controllers\Api\MyTeamController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\SupervisorConfirmationController;
use App\Http\Controllers\Api\ReportingController;
use App\Http\Controllers\Api\ReportingGroupController;
use App\Http\Controllers\Api\DirectoryLinkController;
use App\Http\Controllers\Api\AbsenceController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CardController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\CardReviewController;
use App\Http\Controllers\Api\CorrectionController;
use App\Http\Controllers\Api\EntraAuthController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\ModuleController;
use App\Http\Controllers\Api\MyIdentityController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrganisationController;
use App\Http\Controllers\Api\EntraGroupController;
use App\Http\Controllers\Api\PeopleController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\PayrollCheckController;
use App\Http\Controllers\Api\WalletAppController;
use App\Http\Controllers\Api\ViewAsController;
use App\Http\Controllers\Api\WorkflowController;
use Illuminate\Support\Facades\Route;

// Portal API, served by the gateway under https://localhost:9443/attendance/api/ (loopback
// only). Laravel applies the 'web' group (session cookie, CSRF via X-XSRF-TOKEN) to this file.
Route::prefix('attendance/api')->group(function () {
    Route::prefix('v1')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/auth/options', [AuthController::class, 'options']);
        // Microsoft Entra ID sign-in (browser navigations, answered with redirects).
        Route::middleware('throttle:entra')->group(function () {
            Route::get('/auth/entra/redirect', [EntraAuthController::class, 'redirect']);
            Route::get('/auth/entra/callback', [EntraAuthController::class, 'callback']);
        });
        // Self-registration (approved by HR or an administrator).
        Route::get('/registrations/departments', [RegistrationController::class, 'departments']);

        // "Get SIG Identity" (1.1.23): public, so a phone opens it straight from a QR code.
        Route::middleware('throttle:wallet-app')->group(function () {
            Route::get('/wallet-app', [WalletAppController::class, 'show']);
            Route::get('/wallet-app/SIG-Identity.apk', [WalletAppController::class, 'download']);
        });
        Route::middleware('throttle:registration')->post('/registrations', [RegistrationController::class, 'store']);

        // Signed in (any active account). Everything else is guarded by module and action:
        // perm:module,action (see App\Support\Modules and the Roles and permissions screen).
        Route::middleware('role')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::get('/view-as', [ViewAsController::class, 'index']);
            Route::post('/view-as', [ViewAsController::class, 'store']);
            Route::delete('/view-as', [ViewAsController::class, 'destroy']);
            Route::get('/directory-changes/supervisors', [SupervisorConfirmationController::class, 'index']);
            Route::post('/directory-changes/supervisors', [SupervisorConfirmationController::class, 'store']);
            Route::get('/org/employee-directory', [ReportingController::class, 'directory']);
            Route::post('/org/employee-directory/reviews', [ReportingController::class, 'decide']);
            Route::post('/org/employee-directory/matches', [DirectoryLinkController::class, 'matches']);
            Route::post('/org/employee-directory/onboard', [DirectoryLinkController::class, 'onboard']);
            Route::post('/org/employee-directory/links', [DirectoryLinkController::class, 'store']);
            Route::post('/org/employee-directory/links/{id}/details', [DirectoryLinkController::class, 'details'])->whereNumber('id');
            Route::delete('/org/employee-directory/links/{id}', [DirectoryLinkController::class, 'destroy'])->whereNumber('id');
            Route::get('/org/reporting-groups', [ReportingGroupController::class, 'index']);
            Route::post('/org/reporting-groups', [ReportingGroupController::class, 'store']);
            Route::delete('/org/reporting-groups/{id}', [ReportingGroupController::class, 'destroy'])->whereNumber('id');
            Route::put('/org/reporting-groups/{id}/directory', [ReportingGroupController::class, 'approve'])->whereNumber('id');
            // Workflows: approval steps, offices and teams. Scope is checked in the controller.
            Route::middleware('perm:workflows,read')->group(function () {
                Route::get('/workflows', [WorkflowController::class, 'index']);
                Route::get('/workflows/people', [WorkflowController::class, 'people']);
                Route::post('/workflows/{id}/try', [WorkflowController::class, 'try'])->whereNumber('id');
            });
            Route::middleware('perm:workflows,create')->group(function () {
                Route::post('/workflows', [WorkflowController::class, 'draft']);
                Route::put('/workflows/{id}', [WorkflowController::class, 'save'])->whereNumber('id');
                Route::delete('/workflows/{id}', [WorkflowController::class, 'discard'])->whereNumber('id');
                Route::post('/approval-parties', [WorkflowController::class, 'storeParty']);
                Route::put('/approval-parties/{id}', [WorkflowController::class, 'updateParty'])->whereNumber('id');
                Route::post('/approval-parties/{id}/members', [WorkflowController::class, 'addMember'])->whereNumber('id');
                Route::post('/approval-party-members/{id}/end', [WorkflowController::class, 'endMember'])->whereNumber('id');
            });
            Route::middleware('perm:workflows,update')->group(function () {
                Route::post('/workflows/tasks/{id}/reassign', [WorkflowController::class, 'reassign'])->whereNumber('id');
                Route::post('/workflows/{id}/publish', [WorkflowController::class, 'publish'])->whereNumber('id');
                Route::post('/workflows/{id}/retire', [WorkflowController::class, 'retire'])->whereNumber('id');
                Route::put('/workflows/second-person', [WorkflowController::class, 'secondPerson']);
            });
            Route::get('/modules', [ModuleController::class, 'index']);
            Route::put('/modules', [ModuleController::class, 'update']);
            Route::get('/application-access', [ApplicationAccessController::class, 'index']);
            Route::get('/application-access/{id}', [ApplicationAccessController::class, 'show'])->whereNumber('id');
            Route::middleware('throttle:20,1,access')->group(function () {
                Route::post('/application-access', [ApplicationAccessController::class, 'store']);
                Route::post('/application-access/test', [ApplicationAccessController::class, 'test']);
                Route::put('/application-access/emergency', [ApplicationAccessController::class, 'emergency']);
                Route::put('/application-access/{id}', [ApplicationAccessController::class, 'update'])->whereNumber('id');
                Route::delete('/application-access/{id}', [ApplicationAccessController::class, 'destroy'])->whereNumber('id');
                Route::post('/application-access/{id}/sync', [ApplicationAccessController::class, 'sync'])->whereNumber('id');
            });
            Route::get('/org/reporting-lines', [ReportingController::class, 'show']);
            Route::post('/org/reporting-lines/refresh', [ReportingController::class, 'refresh'])->middleware('throttle:3,1,reporting');
            // Filters and forms: limited to the people in the user's scope.
            Route::get('/reference', [AttendanceController::class, 'reference']);
            Route::get('/email-delivery', [NotificationController::class, 'history']);
            Route::get('/email-delivery/{id}', [NotificationController::class, 'preview'])->whereNumber('id');
            Route::get('/me/applications', [SigApplicationController::class, 'mine']);
            Route::get('/sig-applications', [SigApplicationController::class, 'index']);
            Route::get('/sig-applications/groups', [SigApplicationController::class, 'groups']);
            Route::post('/sig-applications', [SigApplicationController::class, 'save']);
            Route::put('/sig-applications/{id}', [SigApplicationController::class, 'save'])->whereNumber('id');
            // The bell: own notifications only.
            Route::get('/notices', [NoticeController::class, 'index']);
            Route::get('/notices/{id}/distribution', [NoticeController::class, 'distribution'])->whereNumber('id');
            Route::get('/notices/{id}/document', [NoticeController::class, 'document'])->whereNumber('id');
            Route::post('/notices', [NoticeController::class, 'store']);
            Route::put('/notices/{id}', [NoticeController::class, 'edit'])->whereNumber('id');
            Route::post('/notices/{id}/{action}', [NoticeController::class, 'transition'])
                ->whereNumber('id')->whereIn('action', ['publish', 'archive', 'retry']);
            Route::get('/home', [HomeController::class, 'index']);
            Route::get('/notifications', [NotificationController::class, 'index']);
            Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
            Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id');
        });

        // My attendance
        Route::middleware('perm:self_service,read')->group(function () {
            Route::get('/me/attendance', [AttendanceController::class, 'mine']);
            Route::get('/me/performance', [AttendanceController::class, 'myPerformance']);
            Route::get('/me/performance.pdf', [AttendanceController::class, 'myPerformancePdf']);
            // Clock in with QR (1.1.19): my photo and my QR card.
            Route::get('/me/identity', [MyIdentityController::class, 'show']);
            Route::get('/me/identity/photo', [MyIdentityController::class, 'photo']);
            Route::get('/me/identity/card', [MyIdentityController::class, 'card']);
            // Own web clock-in and clock-out with photos (1.1.25).
            Route::get('/me/clock', [\App\Http\Controllers\Api\WebClockController::class, 'state']);
        });
        Route::middleware('perm:self_service,create')->group(function () {
            Route::post('/corrections', [CorrectionController::class, 'store']);
            Route::middleware('throttle:credential-offer')->post('/me/credential-offer', [PeopleController::class, 'issueMine']);
            Route::middleware('throttle:credential-offer')->post('/me/identity/photo', [MyIdentityController::class, 'storePhoto']);
            Route::middleware('throttle:credential-offer')->post('/me/identity/card', [MyIdentityController::class, 'storeCard']);
            Route::middleware('throttle:web-clock')->post('/me/clock', [\App\Http\Controllers\Api\WebClockController::class, 'store']);
        });
        // My leave: a separate permission, so advisors can clock in without it.
        Route::middleware('perm:my_leave,read')->group(function () {
            Route::get('/me/leave-requests/{id}/certificate.pdf', [LeaveController::class, 'certificate'])->whereNumber('id');
            Route::get('/me/leave', [LeaveController::class, 'mine']);
            Route::get('/leave/days', [LeaveController::class, 'preview']);
        });
        Route::middleware('perm:my_leave,create')->group(function () {
            Route::post('/me/leave-requests/{id}/resubmit', [LeaveController::class, 'resubmit'])->whereNumber('id');
            Route::post('/me/leave-requests', [LeaveController::class, 'store']);
        });
        // My Requests and My Documents (own) and My Approvals (to decide): leave, corrections and reasons together. The controller checks the permission for each kind.
        Route::middleware('role')->group(function () {
            Route::get('/me/approvals', [MyApprovalController::class, 'index']);
            Route::get('/me/approvals/count', [MyApprovalController::class, 'count']);
            Route::get('/me/documents', [MyDocumentController::class, 'index']);
            Route::get('/me/requests', [MyRequestController::class, 'index']);
            Route::get('/me/requests/{source}/{id}', [MyRequestController::class, 'show'])
                ->whereIn('source', \App\Services\Requests\MyRequests::SOURCES)->whereNumber('id');
        });
        // Own or team corrections (the list is limited to what the user may see).
        Route::middleware('role')->get('/corrections', [CorrectionController::class, 'index']);
        // Cancel a leave request: own pending ones, or (leave administration) anyone's.
        Route::middleware('role')->post('/leave-requests/{id}/cancel', [LeaveController::class, 'cancel'])->whereNumber('id');

        // Absence reasons: own (self-service) or, with the Absence reasons module, for people in scope.
        // Each action checks the person and the permission itself.
        Route::middleware('role')->group(function () {
            Route::get('/absence-reasons', [AbsenceController::class, 'index']);
            Route::post('/absence-reasons', [AbsenceController::class, 'store']);
            Route::post('/absence-reasons/{id}/documents', [AbsenceController::class, 'addDocuments'])->whereNumber('id');
            Route::get('/absence-reasons/{id}/documents/{documentId}', [AbsenceController::class, 'document'])->whereNumber('id')->whereNumber('documentId');
            Route::post('/absence-reasons/{id}/decision', [AbsenceController::class, 'decide'])->whereNumber('id');
            Route::post('/absence-reasons/{id}/withdraw', [AbsenceController::class, 'withdraw'])->whereNumber('id');
        });

        // Calendar pilot. Administration is restricted to the built-in system administrator.
        Route::middleware('perm:users,update')->group(function () {
            Route::get('/settings/calendar', [CalendarController::class, 'settings']);
            Route::put('/settings/calendar', [CalendarController::class, 'settings']);
            Route::post('/settings/calendar/sync', [CalendarController::class, 'sync'])->middleware('throttle:calendar-sync');
        });
        Route::middleware('perm:self_service,read')->post('/me/calendar/dismiss', [CalendarController::class, 'dismiss']);
        Route::middleware('perm:my_leave,read')->post('/me/outlook-notices/{id}/{action}', [CalendarController::class, 'notice'])
            ->whereNumber('id')->whereIn('action', ['link', 'classify', 'dismiss']);
        Route::middleware(['perm:reports,read', 'perm:leave_approval,update', 'in_scope'])
            ->post('/people/{employeeId}/outlook-notices/{id}/{action}', [CalendarController::class, 'reviewNotice'])
            ->where('employeeId', '[A-Za-z0-9._-]{1,50}')->whereNumber('id')->whereIn('action', ['clarify', 'reviewed']);
        Route::middleware(['perm:reports,read', 'perm:leave_approval,update', 'in_scope', 'throttle:calendar-title'])
            ->post('/people/{employeeId}/calendar/title', [CalendarController::class, 'title'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');

        Route::middleware(['perm:reports,read', 'perm:leave_approval,update', 'in_scope'])
            ->post('/people/{employeeId}/calendar/review', [CalendarController::class, 'review'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');

        // Attendance reports
        Route::middleware('perm:reports,read')->group(function () {
            Route::get('/home/team', [HomeController::class, 'team']);
            // Supervisors' own team (checked inside).
            Route::get('/me/team', [MyTeamController::class, 'index']);
            Route::get('/me/team/today', [MyTeamController::class, 'today']);
            Route::get('/reports/today', [AttendanceController::class, 'today']);
            Route::get('/reports/attendance', [AttendanceController::class, 'report']);
            Route::get('/reports/attendance.pdf', [AttendanceController::class, 'attendancePdf']);
            Route::get('/reports/attendance.csv', [AttendanceController::class, 'exportCsv']);
            Route::get('/reports/summary', [AttendanceController::class, 'summary']);
            Route::get('/reports/summary.pdf', [AttendanceController::class, 'summaryPdf']);
            Route::get('/reports/summary.csv', [AttendanceController::class, 'summaryCsv']);
        });

        // One person's attendance snapshot
        Route::middleware(['perm:performance,read', 'in_scope'])->group(function () {
            Route::get('/people/{employeeId}/performance', [AttendanceController::class, 'person'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::get('/people/{employeeId}/performance.pdf', [AttendanceController::class, 'personPdf'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
        });

        // Corrections and photo checks
        Route::middleware('perm:attendance_review,read')->group(function () {
            Route::get('/card-reviews', [CardReviewController::class, 'index']);
            Route::get('/card-reviews/{id}/photo', [CardReviewController::class, 'photo'])->whereUuid('id');
            Route::get('/card-reviews/{id}/reference-photo', [CardReviewController::class, 'reference'])->whereUuid('id');
            Route::get('/card-reviews/{id}/turn-photo', [CardReviewController::class, 'turnPhoto'])->whereUuid('id');
        });
        Route::middleware('perm:attendance_review,update')->group(function () {
            Route::post('/card-reviews/{id}/decision', [CardReviewController::class, 'decide'])->whereUuid('id');
            Route::post('/card-reviews/{id}/reopen', [CardReviewController::class, 'reopen'])->whereUuid('id');
            Route::post('/corrections/{id}/decision', [CorrectionController::class, 'decide'])->whereNumber('id');
        });
        Route::middleware('perm:attendance_review,create')->post('/manual-events', [AttendanceController::class, 'storeManual']);

        // Leave approvals (supervisor decision) and leave administration (HR)
        Route::middleware('role')->get('/leave-requests/assigned', [LeaveController::class, 'assigned']);
        Route::middleware('perm:leave_approval,read')->get('/leave-requests', [LeaveController::class, 'index']);
        // The decision step (supervisor or HR) is checked in LeaveService.
        Route::middleware('role')->post('/leave-requests/{id}/decision', [LeaveController::class, 'decide'])->whereNumber('id');
        Route::middleware('perm:leave_admin,read')->group(function () {
            Route::get('/leave', [LeaveController::class, 'records']);
            Route::get('/leave/balances', [LeaveController::class, 'balances']);
            Route::get('/leave/types', [LeaveController::class, 'types']);
        });
        Route::middleware('perm:leave_admin,create')->group(function () {
            Route::post('/leave', [LeaveController::class, 'storeRecord']);
        });
        Route::middleware('perm:leave_admin,update')->group(function () {
            Route::put('/leave/balances/bulk', [LeaveController::class, 'bulkBalances']);
            Route::put('/leave/balances', [LeaveController::class, 'updateBalance']);
            Route::post('/leave/carry-over', [LeaveController::class, 'carryOver']);
        });
        Route::middleware('perm:leave_admin,delete')->post('/leave/{id}/cancel', [LeaveController::class, 'cancelRecord'])->whereNumber('id');

        // People and credentials
        Route::middleware('perm:people,read')->group(function () {
            Route::get('/people', [PeopleController::class, 'employees']);
            Route::get('/registry', [AdminController::class, 'registry']);
            Route::get('/people/unlinked-accounts', [PeopleController::class, 'unlinkedAccounts']);
            Route::middleware('in_scope')->get('/people/{employeeId}/photo', [PhotoController::class, 'show'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::middleware('in_scope')->get('/people/{employeeId}/cards', [CardController::class, 'index'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::get('/entra/status', [PeopleController::class, 'entraStatus']);
        });
        Route::middleware('perm:people,create')->group(function () {
            Route::post('/people', [PeopleController::class, 'store']);
            Route::middleware('in_scope')->post('/people/{employeeId}/credential-offer', [PeopleController::class, 'issue'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::middleware('in_scope')->post('/people/{employeeId}/cards', [CardController::class, 'store'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
        });
        Route::middleware('perm:people,update')->group(function () {
            // Employee photos for the face check at the kiosk (taken or confirmed in person).
            Route::middleware('in_scope')->post('/people/{employeeId}/photo', [PhotoController::class, 'capture'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::middleware('in_scope')->post('/people/{employeeId}/photo/decision', [PhotoController::class, 'decide'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::middleware('in_scope')->post('/people/{employeeId}/cards/{cardId}/reprint', [CardController::class, 'reprint'])
                ->where(['employeeId' => '[A-Za-z0-9._-]{1,50}', 'cardId' => '[A-Z0-9]{12}']);
            Route::post('/entra/sync', [PeopleController::class, 'entraSync']);
            Route::post('/org/entra-groups/{id}/sync', [EntraGroupController::class, 'sync'])->whereNumber('id');
            Route::middleware('in_scope')->put('/people/{employeeId}/email', [PeopleController::class, 'updateEmail'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            // HR disables or enables a staff record (deleting needs the delete permission).
            // One route each: two routes with the same method and path ("/people/{id}/{action}")
            // would replace each other, leaving only one of them.
            Route::middleware('in_scope')->post('/people/{employeeId}/disable', [PeopleController::class, 'disable'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::middleware('in_scope')->post('/people/{employeeId}/enable', [PeopleController::class, 'enable'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
        });
        Route::middleware(['perm:people,delete', 'in_scope'])->post('/people/{employeeId}/delete', [PeopleController::class, 'deleteRecord'])
            ->where('employeeId', '[A-Za-z0-9._-]{1,50}');
        Route::middleware(['perm:people,delete', 'in_scope'])->post('/people/{employeeId}/cards/{cardId}/cancel', [CardController::class, 'cancel'])
            ->where(['employeeId' => '[A-Za-z0-9._-]{1,50}', 'cardId' => '[A-Z0-9]{12}']);

        // Self-registrations
        Route::middleware('perm:registrations,read')->group(function () {
            Route::get('/registrations', [RegistrationController::class, 'index']);
            Route::get('/registrations/{id}/photo', [PhotoController::class, 'registration'])->whereNumber('id');
        });
        Route::middleware('perm:registrations,update')->post('/registrations/{id}/decision', [RegistrationController::class, 'decide'])->whereNumber('id');

        // Organisation
        Route::middleware('perm:organisation,read')->group(function () {
            Route::get('/org', [OrganisationController::class, 'index']);
            Route::get('/org/staff', [OrganisationController::class, 'staff']);
            Route::get('/org/entra-groups', [EntraGroupController::class, 'index']);
        });
        Route::middleware('perm:organisation,create')->post('/org/units', [OrganisationController::class, 'storeUnit']);
        Route::middleware('perm:organisation,update')->group(function () {
            Route::put('/org/units/{id}', [OrganisationController::class, 'updateUnit'])->whereNumber('id');
            // Entra ID groups attached to units (in the user's own units: checked inside).
            Route::post('/org/entra-groups', [EntraGroupController::class, 'store']);
            Route::put('/org/entra-groups/{id}', [EntraGroupController::class, 'update'])->whereNumber('id');
            Route::delete('/org/entra-groups/{id}', [EntraGroupController::class, 'destroy'])->whereNumber('id');
            Route::middleware('in_scope:unplaced')->put('/people/{employeeId}/placement', [OrganisationController::class, 'updatePlacement'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
        });

        // Work schedules and public holidays
        Route::middleware('perm:schedules,read')->group(function () {
            Route::get('/schedules', [ScheduleController::class, 'index']);
            Route::get('/shifts', [AdminController::class, 'shifts']);
        });
        Route::middleware('perm:schedules,create')->group(function () {
            Route::post('/schedules', [ScheduleController::class, 'store']);
            Route::post('/holidays', [ScheduleController::class, 'storeHoliday']);
        });
        Route::middleware('perm:schedules,create')->post('/leave/types', [LeaveController::class, 'storeType']);
        Route::middleware('perm:schedules,update')->group(function () {
            Route::put('/schedules/{id}', [ScheduleController::class, 'update'])->whereNumber('id');
            Route::put('/leave/types/{id}', [LeaveController::class, 'updateType'])->whereNumber('id');
        });
        Route::middleware('perm:schedules,delete')->delete('/holidays/{id}', [ScheduleController::class, 'destroyHoliday'])->whereNumber('id');

        // Payroll headcount check
        Route::middleware('perm:payroll_check,read')->group(function () {
            Route::get('/payroll/runs', [PayrollCheckController::class, 'index']);
            Route::get('/payroll/runs/{id}', [PayrollCheckController::class, 'show'])->whereNumber('id');
            Route::get('/payroll/runs/{id}/findings.csv', [PayrollCheckController::class, 'exportCsv'])->whereNumber('id');
        });
        Route::middleware(['perm:payroll_check,create', 'throttle:payroll-upload'])->post('/payroll/runs', [PayrollCheckController::class, 'store']);
        Route::middleware('perm:payroll_check,update')->post('/payroll/runs/{id}/reviews', [PayrollCheckController::class, 'review'])->whereNumber('id');
        Route::middleware('perm:payroll_check,delete')->delete('/payroll/runs/{id}', [PayrollCheckController::class, 'destroy'])->whereNumber('id');

        // Kiosks, sites and kiosk settings
        Route::middleware('perm:devices,read')->group(function () {
            Route::get('/terminals', [AdminController::class, 'terminals']);
            Route::get('/sites', [AdminController::class, 'sites']);
            Route::get('/settings/kiosk-shared-fields', [AdminController::class, 'kioskSharedFields']);
        });
        Route::middleware('perm:devices,create')->group(function () {
            Route::post('/terminals', [AdminController::class, 'storeTerminal']);
            Route::post('/sites', [AdminController::class, 'storeSite']);
        });
        Route::middleware('perm:devices,delete')->delete('/sites/{id}', [AdminController::class, 'destroySite'])->whereNumber('id');
        Route::middleware('perm:devices,update')->group(function () {
            Route::post('/terminals/{id}/{status}', [AdminController::class, 'setTerminalStatus'])
                ->whereUuid('id')->whereIn('status', ['disable', 'enable']);
            Route::put('/settings/kiosk-shared-fields', [AdminController::class, 'updateKioskSharedFields']);
            Route::put('/settings/wallet-download', [WalletAppController::class, 'update']);
        });

        // User accounts, roles and permissions
        Route::middleware('perm:users,read')->get('/users', [AdminController::class, 'users']);
        Route::middleware('perm:users,create')->post('/users', [AdminController::class, 'storeUser']);
        Route::middleware('perm:users,update')->group(function () {
            Route::put('/users/{id}', [AdminController::class, 'updateUser'])->whereNumber('id');
            Route::post('/users/{id}/active', [AdminController::class, 'setUserActive'])->whereNumber('id');
        });
        Route::middleware('perm:users,delete')->delete('/users/{id}', [AdminController::class, 'destroyUser'])->whereNumber('id');
        Route::middleware('perm:roles,read')->get('/roles', [RoleController::class, 'index']);
        Route::middleware('perm:roles,create')->post('/roles', [RoleController::class, 'store']);
        Route::middleware('perm:roles,update')->put('/roles/{id}', [RoleController::class, 'update'])->whereNumber('id');
        Route::middleware('perm:roles,delete')->delete('/roles/{id}', [RoleController::class, 'destroy'])->whereNumber('id');

        // Acting supervisors (stand-ins): supervisors for themselves, HR and administrators for
        // supervisors in their organisation (checked inside).
        Route::get('/acting', [\App\Http\Controllers\Api\ActingController::class, 'index']);
        Route::get('/acting/candidates', [\App\Http\Controllers\Api\ActingController::class, 'candidates']);
        Route::post('/acting', [\App\Http\Controllers\Api\ActingController::class, 'store']);
        Route::post('/acting/{id}/cancel', [\App\Http\Controllers\Api\ActingController::class, 'cancel'])->whereNumber('id');

        // Deleted items (soft delete): whoever may delete an item may restore it (checked inside).
        Route::get('/deleted', [\App\Http\Controllers\Api\DeletedController::class, 'index']);
        Route::post('/deleted/{type}/{id}/restore', [\App\Http\Controllers\Api\DeletedController::class, 'restore'])
            ->whereIn('type', ['holiday', 'payroll_run', 'role', 'employee', 'account', 'site'])->where('id', '[A-Za-z0-9._-]{1,50}');

        // Audit trail
        Route::middleware('perm:audit,read')->get('/audit', [AdminController::class, 'audit']);
    });
});
