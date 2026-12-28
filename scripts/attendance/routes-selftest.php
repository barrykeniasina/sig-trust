<?php
// Routes self-test: each action of the People, Organisation and account pages reaches its
// controller through the router (two routes with the same method and path replace each other,
// which the controller tests cannot see). Run inside the attendance-api container:
// docker exec -i <api> php < scripts/attendance/routes-selftest.php. Nothing is changed.

use Illuminate\Http\Request;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL')." $name".($ok || $detail === '' ? '' : " ($detail)")."\n";
    $failures += $ok ? 0 : 1;
}

$routes = app('router')->getRoutes();
$base = '/attendance/api/v1';
$expect = [
    ['GET', '/me/applications', 'SigApplicationController@mine', ['role']],
    ['GET', '/sig-applications', 'SigApplicationController@index', ['role']],
    ['GET', '/sig-applications/groups', 'SigApplicationController@groups', ['role']],
    ['POST', '/sig-applications', 'SigApplicationController@save', ['role']],
    ['PUT', '/sig-applications/1', 'SigApplicationController@save', ['role']],
    ['GET', '/me/documents', 'MyDocumentController@index', ['role']],
    ['GET', '/me/team', 'MyTeamController@index', ['perm:reports,read']],
    ['GET', '/me/team/today', 'MyTeamController@today', ['perm:reports,read']],
    ['GET', '/me/approvals', 'MyApprovalController@index', ['role']],
    ['GET', '/me/approvals/count', 'MyApprovalController@count', ['role']],
    ['GET', '/me/requests', 'MyRequestController@index', ['role']],
    ['GET', '/me/requests/leave/12', 'MyRequestController@show', ['role']],
    ['GET', '/me/clock', 'WebClockController@state', ['perm:self_service,read']],
    ['POST', '/me/clock', 'WebClockController@store', ['perm:self_service,create', 'throttle:web-clock']],
    ['GET', '/card-reviews/0b0e5f3e-1c1d-4a4a-9a9a-1b2c3d4e5f60/turn-photo', 'CardReviewController@turnPhoto', ['perm:attendance_review,read']],
    ['POST', '/people/AB.001/calendar/review', 'CalendarController@review', ['perm:reports,read', 'perm:leave_approval,update', 'in_scope']],
    ['GET', '/reports/attendance.pdf', 'AttendanceController@attendancePdf', ['perm:reports,read']],
    ['GET', '/settings/calendar', 'CalendarController@settings', ['perm:users,update']],
    ['PUT', '/settings/calendar', 'CalendarController@settings', ['perm:users,update']],
    ['POST', '/settings/calendar/sync', 'CalendarController@sync', ['perm:users,update']],
    ['POST', '/me/calendar/dismiss', 'CalendarController@dismiss', ['perm:self_service,read']],
    ['POST', '/me/outlook-notices/12/link', 'CalendarController@notice', ['perm:my_leave,read']],
    ['POST', '/me/outlook-notices/12/classify', 'CalendarController@notice', ['perm:my_leave,read']],
    ['POST', '/me/outlook-notices/12/dismiss', 'CalendarController@notice', ['perm:my_leave,read']],
    ['POST', '/people/AB.001/outlook-notices/12/clarify', 'CalendarController@reviewNotice', ['perm:reports,read', 'perm:leave_approval,update', 'in_scope']],
    ['POST', '/people/AB.001/outlook-notices/12/reviewed', 'CalendarController@reviewNotice', ['perm:reports,read', 'perm:leave_approval,update', 'in_scope']],
    ['POST', '/people/AB.001/calendar/title', 'CalendarController@title', ['perm:reports,read', 'perm:leave_approval,update', 'in_scope']],
    ['POST', '/people/ICTS-JSTANLEY/disable', 'PeopleController@disable', ['in_scope']],
    ['POST', '/people/AB001/enable', 'PeopleController@enable', ['in_scope']],
    ['POST', '/people/AB001/delete', 'PeopleController@deleteRecord', ['perm:people,delete', 'in_scope']],
    ['PUT', '/people/AB001/email', 'PeopleController@updateEmail', ['in_scope']],
    ['POST', '/people', 'PeopleController@store', []],
    ['POST', '/deleted/employee/AB001/restore', 'DeletedController@restore', []],
    ['DELETE', '/sites/2', 'AdminController@destroySite', ['perm:devices,delete']],
    ['POST', '/deleted/site/2/restore', 'DeletedController@restore', []],
    ['POST', '/deleted/account/12/restore', 'DeletedController@restore', []],
    ['PUT', '/users/12', 'AdminController@updateUser', ['perm:users,update']],
    ['POST', '/users/12/active', 'AdminController@setUserActive', ['perm:users,update']],
    ['DELETE', '/users/12', 'AdminController@destroyUser', ['perm:users,delete']],
    ['POST', '/users', 'AdminController@storeUser', ['perm:users,create']],
    ['GET', '/org', 'OrganisationController@index', []],
    ['GET', '/people/AB.001/performance', 'AttendanceController@person', ['perm:performance,read', 'in_scope']],
    ['GET', '/people/AB.001/performance.pdf', 'AttendanceController@personPdf', ['perm:performance,read', 'in_scope']],
    ['GET', '/me/performance', 'AttendanceController@myPerformance', ['perm:self_service,read']],
    ['GET', '/me/performance.pdf', 'AttendanceController@myPerformancePdf', ['perm:self_service,read']],
    ['GET', '/reports/today', 'AttendanceController@today', ['perm:reports,read']],
    ['GET', '/reports/summary', 'AttendanceController@summary', ['perm:reports,read']],
    ['GET', '/reports/summary.pdf', 'AttendanceController@summaryPdf', ['perm:reports,read']],
    ['GET', '/reports/summary.csv', 'AttendanceController@summaryCsv', ['perm:reports,read']],
    ['GET', '/directory-changes/supervisors', 'SupervisorConfirmationController@index', []],
    ['POST', '/org/employee-directory/onboard', 'DirectoryLinkController@onboard', []],
    ['POST', '/org/employee-directory/links/1/details', 'DirectoryLinkController@details', []],
    ['POST', '/directory-changes/supervisors', 'SupervisorConfirmationController@store', []],
    ['PUT', '/leave/balances/bulk', 'LeaveController@bulkBalances', ['perm:leave_admin,update']],
    ['GET', '/leave-requests/assigned', 'LeaveController@assigned', ['role']],
    ['POST', '/me/leave-requests/1/resubmit', 'LeaveController@resubmit', ['perm:my_leave,create']],
    ['POST', '/workflows/tasks/1/reassign', 'WorkflowController@reassign', ['perm:workflows,update']],
    ['GET', '/workflows', 'WorkflowController@index', ['perm:workflows,read']],
    ['POST', '/workflows', 'WorkflowController@draft', ['perm:workflows,create']],
    ['PUT', '/workflows/3', 'WorkflowController@save', ['perm:workflows,create']],
    ['PUT', '/workflows/second-person', 'WorkflowController@secondPerson', ['perm:workflows,update']],
    ['POST', '/workflows/3/publish', 'WorkflowController@publish', ['perm:workflows,update']],
    ['POST', '/approval-parties/3/members', 'WorkflowController@addMember', ['perm:workflows,create']],
    ['GET', '/application-access', 'ApplicationAccessController@index', []],
    ['GET', '/application-access/3', 'ApplicationAccessController@show', []],
    ['POST', '/application-access', 'ApplicationAccessController@store', []],
    ['PUT', '/application-access/3', 'ApplicationAccessController@update', []],
    ['PUT', '/application-access/emergency', 'ApplicationAccessController@emergency', []],
    ['POST', '/application-access/3/sync', 'ApplicationAccessController@sync', []],
    ['GET', '/view-as', 'ViewAsController@index', ['role']],
    ['POST', '/view-as', 'ViewAsController@store', ['role']],
    ['DELETE', '/view-as', 'ViewAsController@destroy', ['role']],
    ['GET', '/modules', 'ModuleController@index', []],
    ['PUT', '/modules', 'ModuleController@update', []],
    ['PUT', '/org/reporting-groups/3/directory', 'ReportingGroupController@approve', []],
    ['POST', '/org/entra-groups', 'EntraGroupController@store', []],
    ['DELETE', '/org/entra-groups/3', 'EntraGroupController@destroy', []],
];
foreach ($expect as [$method, $path, $action, $middleware]) {
    try {
        $route = $routes->match(Request::create($base.$path, $method));
        $uses = class_basename((string) $route->getActionName());
        $missing = array_diff($middleware, $route->gatherMiddleware());
        check("$method $path → $action", $uses === $action && $missing === [],
            $uses.($missing ? ' without '.implode(', ', $missing) : ''));
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        check("$method $path → $action", false, 'no route ('.$e->getStatusCode().')');
    }
}

echo $failures === 0 ? "All route checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
