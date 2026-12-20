<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeCard;
use App\Models\EmployeePhoto;
use App\Models\User;
use App\Services\Credentials\CredentialOfferService;
use App\Services\Credentials\OfferRefused;
use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraDirectorySync;
use App\Services\Identity\EntraException;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Employees from every source, wallet credential offers, and the Entra ID sync. */
class PeopleController extends Controller
{
    public function __construct(private CredentialOfferService $offers) {}

    /** Employees within the user's scope (HR and administrators: their organisation). */
    public function employees(Request $request)
    {
        $accounts = User::whereNotNull('employee_id')->get(['employee_id', 'username', 'auth_source'])->keyBy('employee_id');
        $photos = EmployeePhoto::whereNotNull('employee_id')->whereIn('status', ['approved', 'pending'])
            ->get(['employee_id', 'status', 'face_model'])->groupBy('employee_id');
        $cards = EmployeeCard::where('status', 'active')->get()->keyBy('employee_id');
        $tz = config('attendance.timezone');

        return ['employees' => Employee::with('department')
            ->tap(fn ($q) => $request->user()->limitToVisible($q))
            ->orderBy('display_name')->get()->map(fn (Employee $e) => [
            'employee_id' => $e->employee_id,
            'display_name' => $e->display_name,
            'department' => $e->department?->name,
            'employment_status' => $e->employment_status,
            'source' => $e->source,
            'email' => $e->email,
            'entra_linked' => $e->entra_object_id !== null,
            'account' => ($a = $accounts->get($e->employee_id)) ? ['username' => $a->username, 'auth_source' => $a->auth_source] : null,
            'photo' => [
                'approved' => (bool) $photos->get($e->employee_id)?->contains('status', 'approved'),
                'pending' => (bool) $photos->get($e->employee_id)?->contains('status', 'pending'),
                // Face check: found (template made), not_found (no usable face: retake the
                // photo), or null (not computed yet).
                'face' => match ($photos->get($e->employee_id)?->firstWhere('status', 'approved')?->face_model) {
                    null => null,
                    'none' => 'not_found',
                    default => 'found',
                },
            ],
            'card' => ($c = $cards->get($e->employee_id)) ? [
                'card_id' => $c->card_id,
                'number' => $c->printedNumber(),
                'expires_on' => $c->expires_at->setTimezone($tz)->format('Y-m-d'),
            ] : null,
        ])];
    }

    /** Accounts not linked to any employee record (any role: supervisors clock in too). */
    public function unlinkedAccounts(Request $request)
    {
        $units = $request->user()->unitIds();

        return ['accounts' => User::whereNull('employee_id')
            ->when($units !== null, fn ($q) => $q->whereIn('department_id', $units ?: [0]))
            ->orderBy('username')
            ->get(['id', 'username', 'display_name', 'role', 'auth_source'])];
    }

    /**
     * HR or an administrator enters an employee by hand (source "manual"): for staff not in
     * the registry file or Entra ID. Optionally links an existing officer account to it.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'employee_id' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:employees,employee_id', 'unique:employees,hr_reference'],
            'display_name' => 'required|string|max:200',
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'division' => 'nullable|string|max:200',
            'organisation' => 'nullable|string|max:200',
            'email' => 'nullable|email:rfc|max:254',
            'account_id' => ['nullable', 'integer', Rule::exists('users', 'id')->whereNull('employee_id')],
        ], [
            'employee_id.unique' => 'An employee with this number already exists.',
            'employee_id.regex' => 'Use letters, numbers, dot, dash or underscore only.',
            'account_id.exists' => 'That account is already linked to an employee.',
        ]);
        $data['email'] = isset($data['email']) ? strtolower(trim($data['email'])) : null;
        if ($data['email'] !== null && self::emailTaken($data['email'])) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['email' => ['Another employee has this email already.']]], 422);
        }
        $actor = $request->user();
        if (! $actor->coversUnit((int) $data['department_id'])) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['department_id' => ['Choose a unit in your organisation.']]], 422);
        }
        if (! empty($data['account_id']) && ! $actor->coversUnit(User::find($data['account_id'])?->department_id)) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['account_id' => ['That account is not in your organisation.']]], 422);
        }

        return DB::transaction(function () use ($data, $actor) {
            $employee = Employee::create([
                'employee_id' => $data['employee_id'],
                'hr_reference' => $data['employee_id'],
                'display_name' => $data['display_name'],
                'department_id' => $data['department_id'],
                'division' => $data['division'] ?? null ?: null,
                'organisation' => $data['organisation'] ?? null ?: null,
                'email' => $data['email'] ?? null,
                'employment_status' => 'active',
                'source' => 'manual',
            ]);
            $linked = null;
            if (! empty($data['account_id'])) {
                $linked = User::lockForUpdate()->find($data['account_id']);
                $linked->employee_id = $employee->employee_id;
                $linked->save();
                Audit::record(Audit::actorFor($actor), 'user.linked', 'user:'.$linked->username, ['employee' => $employee->employee_id]);
            }
            Audit::record(Audit::actorFor($actor), 'employee.created', 'employee:'.$employee->employee_id, ['source' => 'manual']);

            return response()->json(['employee_id' => $employee->employee_id, 'linked_account' => $linked?->username], 201);
        });
    }

    /**
     * HR sets or changes an employee's work email. A Microsoft account without an employee number
     * in Entra ID is linked to the employee with the same email (EntraDirectorySync), so each email
     * belongs to one employee only.
     */
    public function updateEmail(Request $request, string $employeeId)
    {
        $employee = Employee::findOrFail($employeeId);
        $data = $request->validate(['email' => 'nullable|email:rfc|max:254']);
        $email = filled($data['email'] ?? null) ? strtolower(trim($data['email'])) : null;
        if ($employee->source === 'entra') {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['email' => ['This email comes from Entra ID: change it there.']]], 422);
        }
        if ($email !== null && self::emailTaken($email, $employee->employee_id)) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['email' => ['Another employee has this email already.']]], 422);
        }
        $old = $employee->email;
        if (strtolower((string) $old) !== (string) $email) {
            $employee->forceFill(['email' => $email])->save();
            Audit::record(Audit::actorFor($request->user()), 'employee.email_changed', 'employee:'.$employee->employee_id, ['from' => $old, 'to' => $email]);
        }

        return ['employee_id' => $employee->employee_id, 'email' => $email];
    }

    private static function emailTaken(string $email, ?string $except = null): bool
    {
        return Employee::whereRaw('LOWER(email) = ?', [$email])
            ->when($except !== null, fn ($q) => $q->where('employee_id', '!=', $except))->exists();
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
        // The directory sync touches everyone: the Administrator (full access) only.
        if ($request->user()->scope() !== 'all') {
            return response()->json(['error' => 'SUPER_ADMIN_ONLY'], 403);
        }
        try {
            return ['counts' => $sync->syncAll(Audit::actorFor($request->user()))];
        } catch (EntraException $e) {
            report($e);

            return response()->json(['error' => $e->reason], 503);
        }
    }
}
