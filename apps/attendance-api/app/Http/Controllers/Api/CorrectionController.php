<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEvent;
use App\Models\CorrectionRequest;
use App\Models\Site;
use App\Services\Notifications\Notifier;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Correction requests (ATT-06, ATT-07, ATT-08). Officers request; the department
 * supervisor (or HR, for escalation) decides. Approval never edits or deletes the
 * original event: it adds a correction event and/or a separate void record.
 */
class CorrectionController extends Controller
{
    private const KINDS = ['add' => 'Add a missing clock-in or clock-out', 'void' => 'Remove a clock-in or clock-out', 'replace' => 'Change a clock-in or clock-out'];

    public function index(Request $request)
    {
        $user = $request->user();
        $status = $request->validate(['status' => 'nullable|in:pending,approved,rejected,all'])['status'] ?? 'all';
        $tz = config('attendance.timezone');
        $query = CorrectionRequest::with(['employee', 'requester', 'decider', 'originalEvent'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->integer('request'), fn ($q, $id) => $q->whereKey($id))
            ->orderByDesc('created_at')
            ->limit(200);
        if ($request->boolean('mine') || ! $user->may('attendance_review', 'read')) {
            $query->where('employee_id', $user->employee_id ?? '');
        } else {
            $user->limitToVisible($query);
        }

        return ['requests' => $query->get()->map(fn (CorrectionRequest $c) => [
            'id' => $c->id,
            'employee_id' => $c->employee_id,
            'employee_name' => $c->employee?->display_name,
            'kind' => $c->kind,
            'original_event' => $c->originalEvent ? [
                'type' => $c->originalEvent->event_type,
                'at' => $c->originalEvent->occurred_at->copy()->setTimezone($tz)->format('Y-m-d H:i'),
            ] : null,
            'proposed_event_type' => $c->proposed_event_type,
            'proposed_at' => $c->proposed_occurred_at?->copy()->setTimezone($tz)->format('Y-m-d H:i'),
            'reason' => $c->reason,
            'status' => $c->status,
            'requested_by' => $c->requester?->display_name,
            'decided_by' => $c->decider?->display_name,
            'decision_note' => $c->decision_note,
            'created_at' => Carbon::parse($c->created_at)->setTimezone($tz)->format('Y-m-d H:i'),
            'can_decide' => $c->status === 'pending' && $this->canDecide($user, $c),
        ])];
    }

    public function store(Request $request)
    {
        $user = $request->user();
        if (! $user->employee_id) {
            return response()->json(['error' => 'NO_EMPLOYEE_RECORD'], 403);
        }
        $data = $request->validate([
            'kind' => 'required|in:add,void,replace',
            'original_event_id' => 'required_unless:kind,add|nullable|uuid',
            'proposed_event_type' => 'required_unless:kind,void|nullable|in:IN,OUT',
            'proposed_occurred_at' => 'required_unless:kind,void|nullable|date_format:Y-m-d\TH:i',
            'reason' => 'required|string|min:5|max:1000',
        ]);
        if ($data['kind'] !== 'add') {
            $event = AttendanceEvent::effective()->where('employee_id', $user->employee_id)->find($data['original_event_id']);
            if (! $event) {
                throw ValidationException::withMessages(['original_event_id' => 'Choose one of your own current events.']);
            }
        }
        $proposed = null;
        if ($data['kind'] !== 'void') {
            $proposed = Carbon::createFromFormat('Y-m-d\TH:i', $data['proposed_occurred_at'], config('attendance.timezone'))->utc();
            if ($proposed->isFuture()) {
                throw ValidationException::withMessages(['proposed_occurred_at' => 'The time cannot be in the future.']);
            }
        }
        $correction = CorrectionRequest::create([
            'employee_id' => $user->employee_id,
            'kind' => $data['kind'],
            'original_event_id' => $data['kind'] === 'add' ? null : $data['original_event_id'],
            'proposed_event_type' => $data['kind'] === 'void' ? null : $data['proposed_event_type'],
            'proposed_occurred_at' => $proposed,
            'reason' => $data['reason'],
            'status' => 'pending',
            'requested_by' => $user->id,
        ]);
        Audit::record(Audit::actorFor($user), 'correction.requested', 'correction:'.$correction->id, ['kind' => $data['kind']]);
        app(Notifier::class)->safely(fn (Notifier $n) => $n->send(
            $n->approvers('attendance_review', 'update', (string) $correction->employee_id, [$user->id]), 'correction.requested',
            'Correction request from '.($user->employee?->display_name ?? $user->display_name).' to decide',
            self::KINDS[$data['kind']].': '.mb_substr($data['reason'], 0, 200), '/corrections'));

        return response()->json(['id' => $correction->id], 201);
    }

    public function decide(Request $request, int $id)
    {
        $user = $request->user();
        $data = $request->validate([
            'decision' => 'required|in:approve,reject',
            'note' => 'required_if:decision,reject|nullable|string|max:1000',
        ]);

        $result = DB::transaction(function () use ($user, $data, $id) {
            $correction = CorrectionRequest::lockForUpdate()->find($id);
            if (! $correction || ! $this->canDecide($user, $correction)) {
                return response()->json(['error' => 'FORBIDDEN'], 403);
            }
            if ($correction->status !== 'pending') {
                return response()->json(['error' => 'ALREADY_DECIDED'], 409);
            }
            $now = Carbon::now('UTC');
            if ($data['decision'] === 'approve') {
                if ($correction->original_event_id) {
                    $alreadyVoided = DB::table('attendance_event_voids')->where('event_id', $correction->original_event_id)->exists();
                    if ($alreadyVoided) {
                        return response()->json(['error' => 'EVENT_ALREADY_CORRECTED'], 409);
                    }
                    DB::table('attendance_event_voids')->insert([
                        'event_id' => $correction->original_event_id,
                        'correction_request_id' => $correction->id,
                        'voided_at' => $now->format('Y-m-d H:i:s.v'),
                    ]);
                }
                if ($correction->kind !== 'void') {
                    $siteId = $correction->originalEvent?->site_id
                        ?? AttendanceEvent::where('employee_id', $correction->employee_id)->orderByDesc('occurred_at')->value('site_id')
                        ?? Site::where('active', true)->orderBy('id')->value('id');
                    $event = AttendanceEvent::create([
                        'employee_id' => $correction->employee_id,
                        'site_id' => $siteId,
                        'event_type' => $correction->proposed_event_type,
                        'occurred_at' => $correction->proposed_occurred_at,
                        'source' => 'correction',
                        'created_by' => $user->id,
                        'note' => 'Correction #'.$correction->id,
                        'recorded_at' => $now,
                    ]);
                    $correction->resulting_event_id = $event->id;
                }
            }
            $correction->status = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            $correction->decided_by = $user->id;
            $correction->decided_at = $now;
            $correction->decision_note = $data['note'] ?? null;
            $correction->save();
            Audit::record(Audit::actorFor($user), 'correction.'.$correction->status, 'correction:'.$correction->id,
                ['acting_for' => $user->actingForEmployee((string) $correction->employee_id)?->username]);

            return ['status' => $correction->status];
        });
        if (is_array($result)) {
            app(Notifier::class)->safely(function (Notifier $n) use ($id, $user) {
                $c = CorrectionRequest::find($id);
                $to = $n->accountsOf((string) $c->employee_id, [$user->id])->pluck('id')->push((int) $c->requested_by)
                    ->reject(fn ($id) => $id === (int) $user->id);
                $n->send($to, 'correction.'.$c->status, 'Correction request '.$c->status.' by '.$user->display_name,
                    self::KINDS[$c->kind].($c->decision_note ? ' — '.$c->decision_note : ''), '/corrections');
            });
        }

        return $result;
    }

    /** Anyone who may decide attendance reviews, for people in their scope; never their own request. */
    private function canDecide($user, CorrectionRequest $correction): bool
    {
        if ($correction->requested_by === $user->id || $correction->employee_id === $user->employee_id) {
            return false;
        }
        if (! $user->may('attendance_review', 'update')) {
            return false;
        }
        $scope = $user->visibleEmployeeIds();

        return $scope === null || in_array($correction->employee_id, $scope, true);
    }
}
