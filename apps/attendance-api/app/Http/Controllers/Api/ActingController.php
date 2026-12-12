<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActingSupervisor;
use App\Models\Role;
use App\Models\User;
use App\Services\Organisation\OrgStructure;
use App\Services\Notifications\Notifier;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Acting supervisors. A supervisor names a stand-in for the days they are away; HR (and
 * administrators) can do it for supervisors in their organisation. The stand-in must work in
 * the same ministry. While in force, the stand-in sees the supervisor's team and does the
 * supervisor's work for it (see User::grants and User::visibleEmployeeIds).
 */
class ActingController extends Controller
{
    public function __construct(private readonly OrgStructure $org) {}

    /** GET /acting: my stand-ins, whom I stand in for, and (HR) the stand-ins of supervisors in my organisation. */
    public function index(Request $request)
    {
        $user = $request->user();
        $recent = Carbon::now(config('attendance.timezone'))->subDays(30)->toDateString();
        $base = fn () => ActingSupervisor::with(['supervisor', 'acting'])->where('ends_on', '>=', $recent)->orderByDesc('starts_on');
        $manages = $this->manages($user);
        $supervisors = $manages ? $this->supervisorsInScope($user) : collect();

        return [
            'is_supervisor' => $user->scope() === 'team',
            'manages' => $manages,
            'mine' => $base()->where('supervisor_user_id', $user->id)->get()->map->toPublic(),
            'covering' => $base()->where('acting_user_id', $user->id)->get()->map->toPublic(),
            'managed' => $manages
                ? $base()->whereIn('supervisor_user_id', $supervisors->pluck('id')->all() ?: [0])->limit(200)->get()->map->toPublic()
                : [],
            'supervisors' => $supervisors->map(fn (User $u) => ['id' => $u->id, 'display_name' => $u->display_name, 'username' => $u->username])->values(),
            'max_days' => ActingSupervisor::MAX_DAYS,
        ];
    }

    /** GET /acting/candidates?supervisor_user_id=: who may stand in (active accounts with an employee record, same ministry). */
    public function candidates(Request $request)
    {
        $user = $request->user();
        $supervisor = $this->supervisorFor($request, $user);
        if (! $supervisor instanceof User) {
            return $supervisor;
        }
        $root = $this->ministryOf($supervisor);

        return ['candidates' => User::where('active', true)->where('id', '!=', $supervisor->id)->whereNotNull('employee_id')
            ->with('employee')->orderBy('display_name')->get()
            ->filter(fn (User $u) => $root === null || $this->ministryOf($u) === $root)
            ->map(fn (User $u) => ['id' => $u->id, 'display_name' => $u->display_name, 'username' => $u->username, 'employee_id' => $u->employee_id])
            ->values()];
    }

    /** POST /acting {supervisor_user_id?, acting_user_id, starts_on, ends_on, note?} */
    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'supervisor_user_id' => 'nullable|integer',
            'acting_user_id' => 'required|integer|exists:users,id',
            'starts_on' => 'required|date_format:Y-m-d|after_or_equal:'.ActingSupervisor::today(),
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            'note' => 'nullable|string|max:300',
        ], ['starts_on.after_or_equal' => 'A stand-in starts today or later.']);
        $supervisor = $this->supervisorFor($request, $user);
        if (! $supervisor instanceof User) {
            return $supervisor;
        }
        if (Carbon::parse($data['starts_on'])->diffInDays(Carbon::parse($data['ends_on'])) >= ActingSupervisor::MAX_DAYS) {
            return $this->invalid('ends_on', 'A stand-in period can be at most '.ActingSupervisor::MAX_DAYS.' days.');
        }
        $acting = User::with('employee')->find($data['acting_user_id']);
        if ((int) $acting->id === (int) $supervisor->id) {
            return $this->invalid('acting_user_id', 'Choose someone other than the supervisor.');
        }
        if (! $acting->active || $acting->employee_id === null) {
            return $this->invalid('acting_user_id', 'Choose an active account linked to an employee.');
        }
        $root = $this->ministryOf($supervisor);
        if ($root !== null && $this->ministryOf($acting) !== $root) {
            return $this->invalid('acting_user_id', 'The stand-in must work in the same ministry.');
        }
        $overlap = ActingSupervisor::where('supervisor_user_id', $supervisor->id)->whereNull('cancelled_at')
            ->where('starts_on', '<=', $data['ends_on'])->where('ends_on', '>=', $data['starts_on'])->exists();
        if ($overlap) {
            return response()->json(['error' => 'ACTING_OVERLAP'], 409);
        }
        $row = ActingSupervisor::create([
            'supervisor_user_id' => $supervisor->id, 'acting_user_id' => $acting->id,
            'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'],
            'note' => filled($data['note'] ?? null) ? trim($data['note']) : null, 'created_by' => $user->id,
        ]);
        Audit::record(Audit::actorFor($user), 'acting.created', 'acting:'.$row->id, [
            'supervisor' => $supervisor->username, 'acting' => $acting->username, 'from' => $data['starts_on'], 'to' => $data['ends_on'],
        ]);
        app(Notifier::class)->safely(function (Notifier $n) use ($user, $supervisor, $acting, $data) {
            $dates = Notifier::dates($data['starts_on'], $data['ends_on']);
            $n->send(collect([$acting])->reject(fn ($u) => (int) $u->id === (int) $user->id), 'acting.created',
                'You stand in for '.$supervisor->display_name, $dates.': their team\'s reports, corrections, absence reasons and leave approvals.', '/acting');
            $n->send(collect([$supervisor])->reject(fn ($u) => (int) $u->id === (int) $user->id), 'acting.created',
                $acting->display_name.' stands in for you', $dates.' (set by '.$user->display_name.')', '/acting');
        });

        return response()->json($row->load(['supervisor', 'acting'])->toPublic(), 201);
    }

    /** POST /acting/{id}/cancel: by the supervisor, whoever set it up, or HR for the supervisor's organisation. */
    public function cancel(Request $request, int $id)
    {
        $user = $request->user();
        $row = ActingSupervisor::with(['supervisor', 'acting'])->findOrFail($id);
        $allowed = (int) $row->supervisor_user_id === (int) $user->id || (int) $row->created_by === (int) $user->id
            || ($this->manages($user) && $this->supervisorsInScope($user)->contains('id', (int) $row->supervisor_user_id));
        if (! $allowed) {
            return response()->json(['error' => 'NOT_FOUND'], 404);
        }
        if ($row->cancelled_at || $row->ends_on->toDateString() < ActingSupervisor::today()) {
            return response()->json(['error' => 'ACTING_NOT_ACTIVE'], 409);
        }
        $row->forceFill(['cancelled_at' => now(), 'cancelled_by' => $user->id])->save();
        Audit::record(Audit::actorFor($user), 'acting.cancelled', 'acting:'.$row->id, [
            'supervisor' => $row->supervisor?->username, 'acting' => $row->acting?->username,
        ]);
        app(Notifier::class)->safely(fn (Notifier $n) => $n->send(
            collect([$row->acting_user_id, $row->supervisor_user_id])->map(fn ($id) => (int) $id)->reject(fn ($id) => $id === (int) $user->id),
            'acting.cancelled', 'Stand-in cancelled by '.$user->display_name,
            ($row->acting?->display_name ?? 'Stand-in').' for '.($row->supervisor?->display_name ?? 'supervisor').', '
            .Notifier::dates($row->starts_on->toDateString(), $row->ends_on->toDateString()), '/acting'));

        return $row->toPublic();
    }

    /** HR and administrators set stand-ins for supervisors in their organisation. */
    private function manages(User $user): bool
    {
        return $user->may('leave_admin', 'update') || $user->may('users', 'update');
    }

    /** @return \Illuminate\Support\Collection<int, User> active supervisor accounts (team roles) in the user's organisation */
    private function supervisorsInScope(User $user)
    {
        $teamRoles = Role::where('scope', 'team')->pluck('code')->all() ?: [''];
        $units = $user->unitIds();
        $people = $units === null ? null : $user->ownVisibleEmployeeIds();

        return User::whereIn('role', $teamRoles)->where('active', true)
            ->when($units !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('department_id', $units ?: [0])
                ->orWhereInList('employee_id', $people ?? [])))
            ->orderBy('display_name')->get();
    }

    /** The supervisor the request is about: the user (if a supervisor), or one in HR's organisation. */
    private function supervisorFor(Request $request, User $user)
    {
        $id = $request->integer('supervisor_user_id') ?: null;
        if ($id === null || $id === (int) $user->id) {
            return $user->scope() === 'team' ? $user
                : response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['supervisor_user_id' => ['Choose the supervisor who will be away.']]], 422);
        }
        if (! $this->manages($user)) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }

        return $this->supervisorsInScope($user)->firstWhere('id', $id)
            ?? response()->json(['error' => 'NOT_FOUND'], 404);
    }

    /** Top unit (ministry) the account works in: its own unit, else its employee's unit. */
    private function ministryOf(User $user): ?int
    {
        $unit = $user->department_id ?? $user->employee?->department_id;
        $chain = $this->org->chain($unit);

        return $chain ? end($chain)->id : null;
    }

    private function invalid(string $field, string $message)
    {
        return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => [$field => [$message]]], 422);
    }
}
