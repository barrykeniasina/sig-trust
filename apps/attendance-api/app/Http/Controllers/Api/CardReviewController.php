<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CardClockIn;
use App\Models\EmployeePhoto;
use App\Services\Photos\PhotoStore;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Card clock-ins whose photo check needs a person: the tablet's face check did not report
 * a match (or its clock looked wrong). The reviewer compares the photo taken at the kiosk
 * with the employee's approved photo. Accept keeps the attendance event; reject stops it
 * counting. Supervisors see their department, HR everyone; nobody reviews their own.
 * A rejection made in error can be reopened: the clock-in counts again and waits for a
 * decision by someone other than the person who rejected it.
 */
class CardReviewController extends Controller
{
    public function __construct(private PhotoStore $photos) {}

    public function index(Request $request)
    {
        $status = $request->validate(['status' => 'nullable|in:needs_review,accepted,rejected'])['status'] ?? 'needs_review';
        $tz = config('attendance.timezone');
        $rows = $this->scoped($request)->with(['employee', 'terminal.site'])
            ->where('review', $status)
            ->orderBy($status === 'needs_review' ? 'occurred_at' : 'reviewed_at', $status === 'needs_review' ? 'asc' : 'desc')
            ->limit(100)->get();
        $reference = EmployeePhoto::whereIn('employee_id', $rows->pluck('employee_id')->unique()->values())
            ->where('status', 'approved')->get(['employee_id', 'source', 'reviewed_at'])->keyBy('employee_id');
        $withPhoto = $reference->map(fn () => true);

        return ['clock_ins' => $rows->map(fn (CardClockIn $c) => [
            'id' => strtolower($c->id),
            'employee_id' => $c->employee_id,
            'display_name' => $c->employee?->display_name,
            'event_type' => $c->event_type,
            'occurred_at' => $c->occurred_at->copy()->setTimezone($tz)->format('Y-m-d H:i:s'),
            'terminal' => $c->channel === 'web' ? 'Web clock-in' : $c->terminal?->name,
            'site' => $c->terminal?->site?->name,
            // Web clock-ins (1.1.25): where it came from, the head-turn prompt, the second photo.
            'channel' => $c->channel ?? 'kiosk',
            'network_type' => $c->network_type,
            'prompt' => $c->prompt,
            'prompt_result' => $c->prompt_result,
            'has_turn_photo' => $c->turn_photo !== null,
            'photo_deleted' => $c->photo_deleted_at !== null,
            'card_id' => $c->card_id,
            'recorded_offline' => $c->recorded_offline,
            'face_result' => $c->face_result,
            'face_score' => $c->face_score,
            'clock_skew_seconds' => $c->clock_skew_seconds,
            'has_reference_photo' => $withPhoto->has($c->employee_id),
            // The officer's own photo, not yet confirmed by HR (1.1.19).
            'reference_self_provided' => MyIdentityController::unconfirmed($reference->get($c->employee_id)),
            'own' => $request->user()->employee_id === $c->employee_id,
            'server_face_result' => $c->server_face_result,
            'server_face_score' => $c->server_face_score !== null ? (float) $c->server_face_score : null,
            'review' => $c->review,
            'reviewed_by' => $c->reviewed_by,
            'reviewed_at' => $c->reviewed_at?->copy()->setTimezone($tz)->format('Y-m-d H:i'),
            'review_note' => $c->review_note,
            'rejected_by' => $c->rejected_by,
            'reopened_by' => $c->reopened_by,
            'reopen_note' => $c->reopen_note,
            // The person who rejected it may not decide it again after it was reopened.
            'can_decide' => $c->review === 'needs_review' && $request->user()->employee_id !== $c->employee_id
                && $c->rejected_by !== Audit::actorFor($request->user()),
        ])];
    }

    /** The photo taken at the kiosk. */
    public function photo(Request $request, string $id)
    {
        $row = $this->scoped($request)->findOrFail($id);

        return PhotoStore::jpegResponse($this->photos->decrypt($row->photo));
    }

    /** The second photo of a web clock-in: the head turned to the side the page asked for. */
    public function turnPhoto(Request $request, string $id)
    {
        $row = $this->scoped($request)->findOrFail($id);

        return PhotoStore::jpegResponse($this->photos->decrypt($row->turn_photo));
    }

    /** The employee's approved photo, to compare with. */
    public function reference(Request $request, string $id)
    {
        $row = $this->scoped($request)->findOrFail($id);
        $photo = EmployeePhoto::where('employee_id', $row->employee_id)->where('status', 'approved')->first();

        return $photo ? $this->photos->response($photo) : response()->json(['error' => 'NO_PHOTO'], 404);
    }

    public function decide(Request $request, string $id)
    {
        $data = $request->validate([
            'decision' => 'required|in:accept,reject',
            'note' => 'required_if:decision,reject|nullable|string|max:500',
        ]);
        $user = $request->user();
        $who = Audit::actorFor($user);

        return DB::transaction(function () use ($request, $id, $data, $user, $who) {
            $row = $this->scoped($request)->lockForUpdate()->findOrFail($id);
            if ($user->employee_id === $row->employee_id) {
                return response()->json(['error' => 'SELF_ENTRY_NOT_ALLOWED'], 403);
            }
            if ($row->review !== 'needs_review') {
                return response()->json(['error' => 'ALREADY_DECIDED'], 409);
            }
            if ($row->rejected_by === $who) {
                return response()->json(['error' => 'SAME_REVIEWER'], 403);
            }
            $row->fill([
                'review' => $data['decision'] === 'accept' ? 'accepted' : 'rejected',
                'reviewed_by' => $who,
                'reviewed_at' => now(),
                'review_note' => $data['note'] ?? null,
            ])->save();
            Audit::record($who, 'card_clock.'.$row->review, 'card_clock:'.$row->id,
                ['employee' => $row->employee_id, 'event' => $row->event_id,
                    'acting_for' => $row->employee_id ? $user->actingForEmployee((string) $row->employee_id)?->username : null]);

            return ['review' => $row->review];
        });
    }

    /**
     * Reopen a rejected photo check (the rejection was a mistake). The clock-in counts again
     * at once and waits for a decision by a different reviewer. If someone already added a
     * manual entry for the same clock-in, the response warns: remove one of them.
     */
    public function reopen(Request $request, string $id)
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:500']);
        $user = $request->user();
        $who = Audit::actorFor($user);

        return DB::transaction(function () use ($request, $id, $data, $user, $who) {
            $row = $this->scoped($request)->lockForUpdate()->findOrFail($id);
            if ($user->employee_id === $row->employee_id) {
                return response()->json(['error' => 'SELF_ENTRY_NOT_ALLOWED'], 403);
            }
            if ($row->review !== 'rejected') {
                return response()->json(['error' => 'NOT_REJECTED'], 409);
            }
            $row->fill([
                'review' => 'needs_review',
                'rejected_by' => $row->reviewed_by,
                'reopened_by' => $who,
                'reopened_at' => now(),
                'reopen_note' => $data['reason'],
            ])->save();
            Audit::record($who, 'card_clock.reopened', 'card_clock:'.$row->id,
                ['employee' => $row->employee_id, 'event' => $row->event_id, 'rejected_by' => $row->rejected_by]);
            // Another counting event of the same type within 30 minutes (e.g. a manual entry
            // added to make up for the rejection) would now be counted twice.
            $overlap = \App\Models\AttendanceEvent::effective()
                ->where('employee_id', $row->employee_id)->where('event_type', $row->event_type)
                ->where('id', '!=', $row->event_id)
                ->whereBetween('occurred_at', [$row->occurred_at->copy()->subMinutes(30), $row->occurred_at->copy()->addMinutes(30)])
                ->exists();

            return ['review' => 'needs_review', 'possible_duplicate' => $overlap];
        });
    }

    /** Rows this user may see: recorded clock-ins of employees in their scope. */
    private function scoped(Request $request)
    {

        return CardClockIn::query()->where('outcome', 'recorded')
            ->tap(fn ($q) => $request->user()->limitToVisible($q));
    }
}
