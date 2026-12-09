<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Credentials\CredentialOfferService;
use App\Services\Credentials\OfferRefused;
use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraDirectorySync;
use App\Services\Identity\EntraException;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Employees from every source, wallet credential offers, and the Entra ID sync. */
class PeopleController extends Controller
{
    public function __construct(private CredentialOfferService $offers) {}

    public function employees()
    {
        $accounts = User::whereNotNull('employee_id')->get(['employee_id', 'username', 'auth_source'])->keyBy('employee_id');

        return ['employees' => Employee::with('department')->orderBy('display_name')->get()->map(fn (Employee $e) => [
            'employee_id' => $e->employee_id,
            'display_name' => $e->display_name,
            'department' => $e->department?->name,
            'employment_status' => $e->employment_status,
            'source' => $e->source,
            'email' => $e->email,
            'entra_linked' => $e->entra_object_id !== null,
            'account' => ($a = $accounts->get($e->employee_id)) ? ['username' => $a->username, 'auth_source' => $a->auth_source] : null,
        ])];
    }

    /** HR or an administrator issues a credential offer to show to the officer in person. */
    public function issue(Request $request, string $employeeId)
    {
        $employee = Employee::with('department')->findOrFail($employeeId);

        return $this->offer($employee, Audit::actorFor($request->user()), 'issued_by_staff');
    }

    /** Officer self-service: an offer for the signed-in officer's own employee record. */
    public function issueMine(Request $request)
    {
        if (! config('attendance.credential.self_service')) {
            return response()->json(['error' => 'SELF_SERVICE_DISABLED'], 404);
        }
        $employee = $request->user()->employee()->with('department')->first();
        if (! $employee) {
            return response()->json(['error' => 'NO_EMPLOYEE_RECORD'], 409);
        }

        return $this->offer($employee, Audit::actorFor($request->user()), 'self_service');
    }

    private function offer(Employee $employee, string $actor, string $channel)
    {
        try {
            $offer = $this->offers->create($employee);
        } catch (OfferRefused $e) {
            Audit::record($actor, 'credential.offer_refused', 'employee:'.$employee->employee_id, ['reason' => $e->reason]);

            return response()->json(['error' => $e->reason], $e->status());
        }
        Audit::record($actor, 'credential.offer_created', 'employee:'.$employee->employee_id,
            ['channel' => $channel, 'expires_in' => $offer['expires_in']]);

        return response()->json($offer + ['display_name' => $employee->display_name], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function entraStatus()
    {
        $last = DB::table('audit_events')->where('action', 'entra.synced')->orderByDesc('id')->first(['occurred_at', 'actor', 'metadata']);

        return [
            'enabled' => EntraClient::enabled(),
            'group_scoped' => filled(config('attendance.entra.sync_group_id')),
            'employee_id_attribute' => config('attendance.entra.employee_id_attribute'),
            'auto_provision' => (bool) config('attendance.entra.auto_provision'),
            'redirect_uri' => config('attendance.entra.redirect_uri'),
            'employees' => Employee::where('source', 'entra')->count(),
            'last_sync' => $last ? [
                'at' => \Illuminate\Support\Carbon::parse($last->occurred_at, 'UTC')->setTimezone(config('attendance.timezone'))->format('Y-m-d H:i'),
                'by' => $last->actor,
                'counts' => json_decode($last->metadata ?? '{}', true),
            ] : null,
        ];
    }

    public function entraSync(Request $request, EntraDirectorySync $sync)
    {
        if (! EntraClient::enabled()) {
            return response()->json(['error' => 'ENTRA_DISABLED'], 409);
        }
        try {
            return ['counts' => $sync->syncAll(Audit::actorFor($request->user()))];
        } catch (EntraException $e) {
            report($e);

            return response()->json(['error' => $e->reason], 503);
        }
    }
}
