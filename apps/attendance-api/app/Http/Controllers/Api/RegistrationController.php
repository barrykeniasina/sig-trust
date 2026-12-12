<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeePhoto;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\Photos\PhotoStore;
use App\Services\Notifications\Notifier;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * Self-registration for officers without an Entra ID account. A request creates
 * nothing usable: HR or an administrator checks the person against HR records and
 * approves it, which creates (or links) the employee record and an officer account.
 *
 * The request carries a photo of the officer, taken with consent. Approving the request
 * attaches it to the employee as "pending": HR confirms it in person later (PhotoController).
 * Rejecting the request deletes the image.
 */
class RegistrationController extends Controller
{
    public function __construct(private PhotoStore $photos) {}

    public function store(Request $request)
    {
        if (! config('attendance.self_registration')) {
            return response()->json(['error' => 'REGISTRATION_DISABLED'], 404);
        }
        $data = $request->validate([
            'employee_id' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'display_name' => 'required|string|max:200',
            'email' => 'required|email:rfc|max:254',
            'username' => [
                'required', 'string', 'min:3', 'max:100', 'alpha_dash', 'unique:users,username',
                Rule::unique('registration_requests', 'username')->where('status', 'pending'),
            ],
            'password' => 'required|string|min:12|max:200|confirmed',
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'organisation' => 'nullable|string|max:200',
            'division' => 'nullable|string|max:200',
            'photo' => 'required|string',
            'photo_consent' => 'accepted',
        ], [
            'username.unique' => 'That username is not available.',
            'employee_id.regex' => 'Use letters, numbers, dot, dash or underscore only.',
            'photo.required' => 'Take a photo of yourself.',
            'photo_consent.accepted' => 'Agree to the use of your photo to continue.',
        ]);
        $jpeg = $this->photos->normalise($data['photo']);
        $registration = DB::transaction(function () use ($data, $jpeg, $request) {
            $registration = RegistrationRequest::create([
                'employee_id' => $data['employee_id'],
                'display_name' => $data['display_name'],
                'email' => $data['email'],
                'username' => $data['username'],
                'password_hash' => Hash::make($data['password']),
                'department_id' => $data['department_id'],
                'organisation' => ($data['organisation'] ?? null) ?: config('attendance.credential.default_organisation'),
                'division' => $data['division'] ?? '',
                'status' => 'pending',
                'ip_address' => $request->ip(),
            ]);
            EmployeePhoto::create($this->photos->attributes($jpeg) + [
                'registration_request_id' => $registration->id,
                'status' => 'pending',
                'source' => 'self_registration',
                'captured_by' => 'registration:'.$registration->id,
                'captured_at' => now(),
            ]);

            return $registration;
        });
        Audit::record('anonymous', 'registration.requested', 'registration:'.$registration->id,
            ['employee' => $data['employee_id'], 'photo' => true, 'photo_consent' => true]);
        app(Notifier::class)->safely(function (Notifier $n) use ($registration) {
            // Whoever approves registrations for the chosen unit (it is within their organisation).
            $roles = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')->whereNull('roles.deleted_at')
                ->where('module', 'registrations')->where('can_update', true)->pluck('roles.code')->all();
            $to = User::where('active', true)->whereIn('role', $roles ?: [''])->get()->filter(function (User $u) use ($registration) {
                $units = $u->unitIds();

                return $units === null || in_array((int) $registration->department_id, array_map('intval', $units), true);
            });
            $n->send($to, 'registration.requested', 'Self-registration from '.$registration->display_name.' to approve',
                'Employee number '.$registration->employee_id, '/people', 'registrations');
        });

        return response()->json(['status' => 'pending'], 201);
    }

    /** Departments for the public form (names only). */
    public function departments()
    {
        return ['departments' => DB::table('departments')->where('active', true)->orderBy('name')->get(['id', 'name'])];
    }

    /** Requests for units within the reviewer's organisation. */
    public function index(Request $request)
    {
        $units = $request->user()->unitIds();
        $rows = RegistrationRequest::with('department')
            ->when($units !== null, fn ($q) => $q->whereIn('department_id', $units ?: [0]))
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->limit(100)->get();
        $employees = Employee::whereIn('employee_id', $rows->pluck('employee_id'))->get()->keyBy('employee_id');
        $linked = User::whereIn('employee_id', $rows->pluck('employee_id'))->pluck('employee_id')->flip();
        $photos = EmployeePhoto::whereIn('registration_request_id', $rows->pluck('id'))->whereNotNull('image')
            ->pluck('registration_request_id')->flip();

        return ['registrations' => $rows->map(function (RegistrationRequest $r) use ($employees, $linked, $photos) {
            $match = $employees->get($r->employee_id);

            return [
                'id' => $r->id,
                'employee_id' => $r->employee_id,
                'display_name' => $r->display_name,
                'email' => $r->email,
                'username' => $r->username,
                'department' => $r->department?->name,
                'organisation' => $r->organisation,
                'division' => $r->division,
                'status' => $r->status,
                'requested_at' => $r->created_at?->setTimezone(config('attendance.timezone'))->format('Y-m-d H:i'),
                'decided_by' => $r->decided_by,
                'decision_note' => $r->decision_note,
                // Help the reviewer: is this employee number already known, and to whom?
                'existing_employee' => $match ? [
                    'display_name' => $match->display_name,
                    'source' => $match->source,
                    'employment_status' => $match->employment_status,
                ] : null,
                'employee_has_account' => $linked->has($r->employee_id),
                'has_photo' => $photos->has($r->id),
            ];
        })];
    }

    public function decide(Request $request, int $id)
    {
        $data = $request->validate([
            'decision' => 'required|in:approve,reject',
            'note' => 'nullable|string|max:500',
        ]);
        $actor = $request->user();

        return DB::transaction(function () use ($id, $data, $actor) {
            $registration = RegistrationRequest::lockForUpdate()->findOrFail($id);
            if (! $actor->coversUnit($registration->department_id)) {
                return response()->json(['error' => 'NOT_FOUND'], 404);
            }
            if ($registration->status !== 'pending') {
                return response()->json(['error' => 'ALREADY_DECIDED'], 409);
            }
            if ($data['decision'] === 'approve') {
                if (User::where('username', $registration->username)->exists()) {
                    return response()->json(['error' => 'USERNAME_TAKEN'], 409);
                }
                if (User::where('employee_id', $registration->employee_id)->exists()) {
                    return response()->json(['error' => 'EMPLOYEE_HAS_ACCOUNT'], 409);
                }
                $employee = Employee::lockForUpdate()->find($registration->employee_id);
                if ($employee && ! $employee->isActive()) {
                    return response()->json(['error' => 'EMPLOYEE_INACTIVE'], 409);
                }
                if (! $employee) {
                    // Not in the registry or Entra ID: the approver vouches for the person.
                    Employee::create([
                        'employee_id' => $registration->employee_id,
                        'hr_reference' => $registration->employee_id,
                        'display_name' => $registration->display_name,
                        'department_id' => $registration->department_id,
                        'employment_status' => 'active',
                        'source' => 'self',
                        'email' => $registration->email,
                        'organisation' => $registration->organisation,
                        'division' => $registration->division ?: null,
                    ]);
                }
                $user = User::create([
                    'username' => $registration->username,
                    'display_name' => $registration->display_name,
                    'password' => $registration->password_hash,
                    'role' => 'officer',
                    'employee_id' => $registration->employee_id,
                    'active' => true,
                    'auth_source' => 'local',
                    'email' => $registration->email,
                ]);
                Audit::record(Audit::actorFor($actor), 'user.created', 'user:'.$user->username,
                    ['role' => 'officer', 'via' => 'registration:'.$registration->id, 'new_employee' => ! $employee]);
                // The photo now belongs to the employee, still pending HR's in-person check.
                EmployeePhoto::where('registration_request_id', $registration->id)->where('status', 'pending')
                    ->update(['employee_id' => $registration->employee_id]);
            } else {
                foreach (EmployeePhoto::where('registration_request_id', $registration->id)->get() as $photo) {
                    PhotoStore::discard($photo, 'rejected', Audit::actorFor($actor), 'Registration rejected');
                }
            }
            $registration->fill([
                'status' => $data['decision'] === 'approve' ? 'approved' : 'rejected',
                'decided_by' => $actor->username,
                'decided_at' => now(),
                'decision_note' => $data['note'] ?? null,
                'password_hash' => '', // no longer needed once decided
            ])->save();
            Audit::record(Audit::actorFor($actor), 'registration.'.$registration->status, 'registration:'.$registration->id,
                ['employee' => $registration->employee_id]);

            return ['status' => $registration->status];
        });
    }
}
