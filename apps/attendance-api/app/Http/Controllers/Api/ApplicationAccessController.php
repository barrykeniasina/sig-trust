<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Services\Identity\ApplicationAccess;
use App\Services\Identity\EntraException;
use App\Services\Organisation\OrgStructure;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Administration → Application access. Administrator only. No secret is ever returned. */
final class ApplicationAccessController
{
    private const MESSAGES = [
        'ENTRA_NOT_SET_UP' => 'The Entra connection is not set up in the server settings.',
        'REPORTING_SCOPE_INVALID' => 'The Entra connection settings are incomplete.',
        'GROUP_INVALID' => 'Enter the group\'s Object ID.',
        'GROUP_NOT_FOUND' => 'Entra has no group with this Object ID in this tenant.',
        'NOT_SECURITY_GROUP' => 'This is not a security group.',
        'ACCESS_REFUSED' => 'Entra refused to let Workforce read this group.',
        'GRAPH_UNAVAILABLE' => 'Microsoft Entra could not be reached. Try again shortly.',
        'GRAPH_INCOMPLETE' => 'Entra sent an incomplete member list, so it was not used.',
        'GROUP_EMPTY' => 'Entra now shows no members. The last complete list is kept until someone checks the group.',
        'TENANT_CHANGED' => 'The Entra tenant in the server settings has changed. Save the group again.',
        'CHANGED_MEANWHILE' => 'Someone else changed these settings. Reload the page.',
        'GROUP_IN_USE' => 'This group is already used by another ministry.',
        'MINISTRY_HAS_GROUP' => 'This ministry already has an access group. Change that one instead.',
        'NOT_A_MINISTRY' => 'Choose an active ministry.',
        'NOT_FOUND' => 'This access group was removed. Reload the page.',
        'SYNC_RUNNING' => 'A sync is already running. Try again shortly.',
    ];

    public function __construct(private ApplicationAccess $access, private OrgStructure $org) {}

    private function authorize(Request $request): void
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
    }

    private static function message(string $reason): string
    {
        return self::MESSAGES[$reason] ?? 'Entra could not be read ('.$reason.').';
    }

    private function refuse(string $reason)
    {
        return response()->json(['error' => $reason, 'errors' => ['access' => [self::message($reason)]]], match ($reason) {
            'CHANGED_MEANWHILE', 'GROUP_IN_USE', 'MINISTRY_HAS_GROUP' => 409, 'NOT_FOUND' => 404, default => 422,
        });
    }

    private function guarded(callable $action)
    {
        try {
            return $action() ?? response()->noContent();
        } catch (EntraException $e) {
            return $this->refuse($e->reason);
        }
    }

    private function row(object $g): array
    {
        return ['id' => (int) $g->id, 'unit_id' => $g->unit_id === null ? null : (int) $g->unit_id,
            'ministry' => $g->unit_id === null ? null : $this->org->path((int) $g->unit_id),
            'group_id' => $g->group_id, 'group_name' => $g->group_name, 'mode' => $g->mode,
            'interval_minutes' => (int) $g->interval_minutes, 'max_age_hours' => (int) $g->max_age_hours, 'revision' => (int) $g->revision,
            'attempted_at' => $g->attempted_at, 'synced_at' => $g->synced_at,
            'failure' => $g->failure ? self::message($g->failure) : null, 'members' => $this->access->size($g)];
    }

    public function index(Request $request)
    {
        $this->authorize($request);
        $groups = $this->access->groups();
        $used = $groups->pluck('unit_id')->map(fn ($id) => $id === null ? null : (int) $id)->all();

        return response()->json([
            'tenant' => ApplicationAccess::tenant() ?: null,
            'microsoft_sign_in' => \App\Services\Identity\EntraClient::enabled(),
            'groups' => $groups->map(fn ($g) => $this->row($g)),
            'ministries' => $this->access->ministries()->reject(fn ($u) => in_array((int) $u->id, $used, true))
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->name])->sortBy('name')->values(),
            'emergency_user_id' => $this->access->emergency(),
            'emergency_accounts' => User::where(['role' => Modules::LOCKED_ROLE, 'auth_source' => 'local', 'active' => true])
                ->orderBy('username')->get(['id', 'username']),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** One ministry's group: the comparison and its recent sign-ins. */
    public function show(Request $request, int $id)
    {
        $this->authorize($request);
        $group = $this->access->group($id) ?? abort(404);
        // Sign-ins by people who belong to no ministry are shown with every group.
        $checks = fn () => DB::table('access_checks')->where(fn ($q) => $q->whereNull('unit_id')
            ->when($group->unit_id !== null, fn ($q) => $q->orWhere('unit_id', $group->unit_id)));

        return response()->json(['group' => $this->row($group)] + $this->access->compare($group) + [
            'week' => $checks()->where('created_at', '>=', now()->subDays(7)->format('Y-m-d H:i:s.v'))->groupBy('outcome')
                ->selectRaw('outcome, count(*) as total')->pluck('total', 'outcome')->map(fn ($n) => (int) $n),
            'checks' => $checks()->orderByDesc('id')->limit(100)->get(['id', 'username', 'method', 'outcome', 'reason', 'created_at']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function test(Request $request)
    {
        $this->authorize($request);
        $data = $request->validate(['group_id' => 'required|uuid']);

        return $this->guarded(function () use ($request, $data) {
            $found = $this->access->test($data['group_id']);
            Audit::record(Audit::actorFor($request->user()), 'access.connection_tested', 'application:workforce', ['group' => strtolower($data['group_id'])]);

            return ['name' => $found['name'], 'from_ad' => $found['synced'], 'members' => count($found['members']), 'nested' => $found['nested']];
        });
    }

    private const SETTINGS = [
        'group_id' => 'required|uuid',
        'interval_minutes' => 'required|integer:strict|between:5,1440',
        'max_age_hours' => 'required|integer:strict|between:1,168',
        'reference' => DirectoryLinkController::REFERENCE,
    ];

    public function store(Request $request)
    {
        $this->authorize($request);
        // unit_id null is the whole-of-government group, so it must be sent on purpose.
        $data = $request->validate(['unit_id' => 'present|nullable|integer:strict|min:1', 'mode' => ['required', Rule::in(ApplicationAccess::MODES)]] + self::SETTINGS);

        return $this->guarded(fn () => response()->json(['id' => $this->access->add($data, $request->user())], 201));
    }

    public function update(Request $request, int $id)
    {
        $this->authorize($request);
        $data = $request->validate(['revision' => 'required|integer:strict|min:1', 'mode' => ['required', Rule::in(ApplicationAccess::MODES)]] + self::SETTINGS);

        return $this->guarded(fn () => $this->access->save($id, $data, $request->user()));
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorize($request);
        $data = $request->validate(['reference' => DirectoryLinkController::REFERENCE]);

        return $this->guarded(fn () => $this->access->remove($id, $data['reference'], $request->user()));
    }

    public function sync(Request $request, int $id)
    {
        $this->authorize($request);

        return $this->guarded(function () use ($request, $id) {
            $failure = $this->access->sync($id, Audit::actorFor($request->user()));

            return $failure ? $this->refuse($failure) : null;
        });
    }

    public function emergency(Request $request)
    {
        $this->authorize($request);
        $data = $request->validate([
            'user_id' => ['present', 'nullable', 'integer:strict',
                Rule::exists('users', 'id')->where('role', Modules::LOCKED_ROLE)->where('auth_source', 'local')->where('active', true)],
            'reference' => DirectoryLinkController::REFERENCE,
        ]);
        $this->access->setEmergency($data['user_id'], $data['reference'], $request->user());

        return response()->noContent();
    }
}
