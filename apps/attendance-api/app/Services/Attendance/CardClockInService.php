<?php

namespace App\Services\Attendance;

use App\Models\AttendanceEvent;
use App\Models\CardClockIn;
use App\Models\EmployeeCard;
use App\Models\EmployeePhoto;
use App\Models\Terminal;
use App\Services\Cards\CardRejected;
use App\Services\Cards\CardTokens;
use App\Services\Faces\FaceService;
use App\Services\Photos\PhotoStore;
use App\Services\Notifications\Notifier;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records clock-ins sent by the kiosk tablet app (card + photo).
 *
 * The card is judged at the moment it was shown (occurred_at), so a clock-in recorded
 * offline before a card was cancelled still counts. A clock-in is recorded, but marked for
 * review, unless the face matched and the tablet's clock looked right: the agreed rule is
 * "needs review", never "refuse", when the face is in doubt.
 *
 * The server checks the photo itself against the approved photo (same models and code as
 * the tablet); its result decides. The tablet's own result is kept and only used when the
 * face service cannot be reached.
 */
final class CardClockInService
{
    /** Allowed difference between the tablet's clock and the server's before flagging. */
    public const CLOCK_TOLERANCE = 300;

    /** How old an offline clock-in may be when it finally arrives. */
    private const MAX_AGE_DAYS = 30;

    public function __construct(private CardTokens $cards, private PhotoStore $photos, private FaceService $faces) {}

    /** @param array $item one validated event from the tablet */
    public function record(Terminal $terminal, array $item, ?int $skew): array
    {
        $existing = CardClockIn::with('employee')->find($item['id']);
        if ($existing) {
            if (strtolower($existing->terminal_id) !== strtolower($terminal->id)) {
                return ['id' => $item['id'], 'outcome' => 'refused', 'reason' => 'ID_CONFLICT'];
            }

            return $this->describe($existing) + ['resent' => true];
        }

        $now = Carbon::now('UTC');
        $at = Carbon::parse($item['occurred_at'])->utc();
        $base = [
            'id' => $item['id'],
            'terminal_id' => $terminal->id,
            'event_type' => $item['action'],
            'occurred_at' => $at,
            'received_at' => $now,
            'recorded_offline' => (bool) ($item['offline'] ?? false),
            'clock_skew_seconds' => $skew,
            'face_result' => $item['face_result'],
            'face_score' => $item['face_score'] ?? null,
        ];
        $refuse = function (string $reason, ?EmployeeCard $card = null) use ($base, $terminal) {
            $row = CardClockIn::create($base + ['outcome' => 'refused', 'refusal_reason' => $reason, 'review' => 'none',
                'card_id' => $card?->card_id, 'employee_id' => $card?->employee_id]);
            Audit::record('terminal:'.$terminal->id, 'card_clock.refused', 'card_clock:'.$row->id,
                ['reason' => $reason, 'card' => $card?->card_id]);

            return $this->describe($row->load('employee'));
        };

        if ($at->gt($now->copy()->addDay()) || $at->lt($now->copy()->subDays(self::MAX_AGE_DAYS))) {
            return $refuse('OCCURRED_AT_INVALID');
        }
        try {
            $claims = $this->cards->verifySignature($item['token'], $at->getTimestamp());
        } catch (CardRejected $e) {
            return $refuse($e->reason);
        }
        $card = EmployeeCard::with('employee')->find($claims['cid']);
        if (! $card || $card->employee_id !== $claims['sub']) {
            return $refuse('CARD_UNKNOWN');
        }
        if ($card->status !== 'active' && $card->ended_at && $card->ended_at->lte($at)) {
            return $refuse($card->status === 'replaced' ? 'CARD_REPLACED' : 'CARD_CANCELLED', $card);
        }
        if (! $card->employee?->isActive()) {
            return $refuse('EMPLOYEE_INACTIVE', $card);
        }
        try {
            $jpeg = $this->photos->normalise($item['photo'] ?? null);
        } catch (ValidationException) {
            return $refuse('PHOTO_INVALID', $card);
        }

        $server = $this->faces->check($jpeg, $card->employee_id);
        $base += ['server_face_result' => $server['result'] ?? null, 'server_face_score' => $server['score'] ?? null];
        $face = $server['result'] ?? $item['face_result'];
        // A photo the officer took themselves counts only once HR has confirmed it (1.1.19).
        $unconfirmed = EmployeePhoto::where('employee_id', $card->employee_id)->where('status', 'approved')
            ->where('source', 'self_service')->whereNull('reviewed_at')->exists();
        $needsReview = $face !== 'match' || $unconfirmed || ($skew !== null && abs($skew) > self::CLOCK_TOLERANCE);

        return DB::transaction(function () use ($base, $card, $terminal, $at, $now, $jpeg, $needsReview) {
            $employeeId = $card->employee_id;
            DB::statement("DECLARE @r int; EXEC @r = sp_getapplock @Resource = ?, @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 5000; IF @r < 0 THROW 51000, 'attendance lock timeout', 1;",
                ['sig-attendance:'.$employeeId]);
            $window = (int) config('attendance.duplicate_window');
            $duplicate = AttendanceEvent::effective()
                ->where('employee_id', $employeeId)
                ->where('event_type', $base['event_type'])
                ->whereBetween('occurred_at', [$at->copy()->subSeconds($window), $at->copy()->addSeconds($window)])
                ->orderBy('occurred_at')
                ->first();
            $event = $duplicate ?? AttendanceEvent::create([
                'employee_id' => $employeeId,
                'site_id' => $terminal->site_id,
                'terminal_id' => $terminal->id,
                'event_type' => $base['event_type'],
                'occurred_at' => $at,
                'source' => 'card',
                'note' => 'Card '.$card->printedNumber().($base['recorded_offline'] ? ' (recorded offline)' : ''),
                'recorded_at' => $now,
            ]);
            $row = CardClockIn::create($base + $this->photos->attributesFor('photo', $jpeg) + [
                'card_id' => $card->card_id,
                'employee_id' => $employeeId,
                'outcome' => $duplicate ? 'duplicate' : 'recorded',
                // A duplicate adds nothing to attendance, so there is nothing to review.
                'review' => $duplicate ? 'none' : ($needsReview ? 'needs_review' : 'none'),
                'event_id' => $event->id,
            ]);
            Audit::record('terminal:'.$terminal->id, 'card_clock.'.$row->outcome, 'card_clock:'.$row->id,
                ['card' => $card->card_id, 'employee' => $employeeId, 'review' => $row->review, 'offline' => $base['recorded_offline'],
                    'face' => ['tablet' => $base['face_result'], 'server' => $base['server_face_result']]]);
            if ($row->review === 'needs_review') {
                // One bell entry per reviewer, with a count, however many kiosk clock-ins wait.
                app(Notifier::class)->safely(fn (Notifier $n) => $n->send($n->approvers('attendance_review', 'update', (string) $employeeId),
                    'card_review', 'Photo checks to do', 'Latest: '.($row->employee?->display_name ?? $employeeId).', '.$base['event_type'].' at '
                    .$at->copy()->setTimezone(config('attendance.timezone'))->format('D j M H:i'), '/corrections', 'card_review'));
            }

            return $this->describe($row->load('employee'));
        });
    }

    public function describe(CardClockIn $row): array
    {
        return array_filter([
            'id' => strtolower($row->id), // SQL Server returns GUIDs in upper case
            'outcome' => $row->outcome,
            'reason' => $row->refusal_reason,
            'employee_id' => $row->employee_id,
            'display_name' => $row->outcome === 'refused' ? null : $row->employee?->display_name,
            'event_type' => $row->event_type,
            'review' => $row->review,
        ], fn ($v) => $v !== null);
    }
}
