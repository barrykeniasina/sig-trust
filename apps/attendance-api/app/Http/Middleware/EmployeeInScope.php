<?php

namespace App\Http\Middleware;

use App\Models\Employee;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes with {employeeId}: the person must be within the user's scope. Outside it the
 * answer is 404, as if the person did not exist. With "unplaced", people not yet placed in
 * any unit are also allowed (HR adds new staff to a unit of their organisation).
 */
class EmployeeInScope
{
    public function handle(Request $request, Closure $next, string $option = ''): Response
    {
        $user = $request->user();
        $id = (string) $request->route('employeeId');
        if ($user->coversEmployee($id)) {
            return $next($request);
        }
        if ($option === 'unplaced' && $user->seesUnplaced()
            && Employee::where('employee_id', $id)->whereNull('department_id')->exists()) {
            return $next($request);
        }

        return response()->json(['error' => 'NOT_FOUND'], 404);
    }
}
