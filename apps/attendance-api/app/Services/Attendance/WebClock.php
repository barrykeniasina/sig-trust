<?php

namespace App\Services\Attendance;

use App\Models\AttendanceEvent;
use App\Models\CardClockIn;
use App\Models\Employee;
use App\Models\EmployeePhoto;
use App\Models\Site;
use App\Models\User;
use App\Services\Faces\FaceService;
use App\Services\Notifications\Notifier;
use App\Services\Photos\PhotoStore;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Web clock-in and clock-out with a photo (1.1.25, docs/web-clock-and-location.md, phase A).
 *
 * The officer clocks in or out on My attendance with two photos from the computer's camera:
 * one facing the camera, matched to their HR-confirmed photo, and one with the head turned to
 * the side the page asked for (left or right, at random), so a photo held up to the camera does
 * not pass. A clock-in that is not a clear match, or whose head turn was not seen, still counts
 * and goes to Card reviews, as a kiosk card clock-in does: a poor camera does not lose a day.
 *
 * Where it came from is recorded from the address the server sees: on site (office and
 * provincial networks), remote (the VPN pool: allowed, marked "Remote") or unknown (no ranges
 * set yet, or another network). Nothing is refused for its network in phase A.
 */
class WebClock
{
    /** Events within this many hours back may belong to today's work day (overnight schedules). */
    private const LOOK_BACK_HOURS = 20;

    /** How long the head-turn prompt shown on the page stays valid. */
    private const PROMPT_MINUTES = 10;

    /**
     * Head turn, from the landmarks: how far the nose tip is from the middle of the eyes, in
     * eye distances (positive: towards the person's left, on a photo that is not mirrored).
     * About 0 facing the camera; the turned photo must reach TURNED, towards the asked side,
     * and have moved at least MOVED from the first photo.
     */
    public const TURNED = 0.25;

    public const MOVED = 0.2;

    /** The two photos must be of the same person (lenient: one of them is turned). */
    public const SAME_PERSON = 0.25;

    public function __construct(private PhotoStore $photos, private FaceService $faces) {}

    public static function enabled(): bool
    {
        return (bool) config('attendance.web_clock.enabled');
    }

    /** on site, remote or unknown, from the address the server sees. */
    public static function networkType(string $ip): string
    {
        return match (true) {
            ComputerSignInSync::inNetworks($ip, config('attendance.web_clock.onsite_networks')) => 'onsite',
            ComputerSignInSync::inNetworks($ip, config('attendance.web_clock.remote_networks')) => 'remote',
            default => 'unknown',
        };
    }

    /**
     * What My attendance shows: whether clocking here works (and why not), where this computer
     * counts as, the last clock-in or clock-out of the work day, which one comes next, and the
     * head-turn prompt for the next clock-in.
     */
    public function state(User $user, string $ip): array
    {
        $employee = $user->employee_id ? Employee::find($user->employee_id) : null;
        $refusal = $this->refusal($employee);
        $last = $employee ? $this->lastToday($employee) : null;
        $tz = config('attendance.timezone');

        return [
            'enabled' => self::enabled(),
            'allowed' => $refusal === null,
            'reason' => $refusal,
            'address' => $ip,
            'network' => self::networkType($ip),
            'last' => $last ? ['type' => $last->event_type, 'time' => $last->occurred_at->copy()->setTimezone($tz)->format('H:i'),
                'source' => $last->source] : null,
            'next' => $last?->event_type === 'IN' ? 'OUT' : 'IN',
            'prompt' => $refusal === null && config('attendance.web_clock.prompt') ? $this->newPrompt($user) : null,
            'has_reference_photo' => $employee !== null
                && EmployeePhoto::where('employee_id', $employee->employee_id)->where('status', 'approved')->exists(),
        ];
    }

    /**
     * Records the clock-in or clock-out with its photos. Returns [event, duplicate, review]
     * or throws WebClockRefused.
     */
    public function clock(User $user, string $ip, string $type, mixed $photo, mixed $turnPhoto, ?string $promptId = null): array
    {
        $employee = $user->employee_id ? Employee::find($user->employee_id) : null;
        if (($refusal = $this->refusal($employee)) !== null) {
            throw new WebClockRefused($refusal);
        }
        $usePrompt = (bool) config('attendance.web_clock.prompt');
        $prompt = $usePrompt && $promptId !== null && preg_match('/^[A-Za-z0-9]{20}$/', $promptId) ? Cache::pull($this->promptKey($user, $promptId)) : null;
        if ($usePrompt && ! in_array($prompt, ['left', 'right'], true)) {
            throw new WebClockRefused('PROMPT_EXPIRED');
        }
        $siteId = config('attendance.web_clock.site_id') ?: Site::where('active', true)->orderBy('id')->value('id');
        if (! $siteId || ! Site::whereKey($siteId)->exists()) {
            throw new WebClockRefused('NO_SITE');
        }
        $front = $this->photos->normalise($photo, 'photo');
        $turned = $usePrompt ? $this->photos->normalise($turnPhoto, 'turn_photo') : null;
        $check = $this->check($employee->employee_id, $front, $turned, $prompt);
        $unconfirmed = EmployeePhoto::where('employee_id', $employee->employee_id)->where('status', 'approved')
            ->where('source', 'self_service')->whereNull('reviewed_at')->exists();
        $needsReview = $check['face'] !== 'match' || ($usePrompt && $check['prompt'] !== 'passed') || $unconfirmed;
        $network = self::networkType($ip);
        $now = Carbon::now('UTC');

        return DB::transaction(function () use ($employee, $user, $type, $now, $siteId, $ip, $network, $front, $turned, $prompt, $check, $needsReview) {
            DB::statement("DECLARE @r int; EXEC @r = sp_getapplock @Resource = ?, @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 5000; IF @r < 0 THROW 51000, 'attendance lock timeout', 1;",
                ['sig-attendance:'.$employee->employee_id]);
            // Pressed twice (or the kiosk a moment ago): the same clock-in, not another one.
            $window = (int) config('attendance.duplicate_window');
            $duplicate = AttendanceEvent::effective()->where('employee_id', $employee->employee_id)->where('event_type', $type)
                ->where('occurred_at', '>=', $now->copy()->subSeconds($window))->orderByDesc('occurred_at')->first();
            if ($duplicate) {
                return [$duplicate, true, 'none'];
            }
            $where = ['onsite' => 'on site', 'remote' => 'remote', 'unknown' => 'unknown network'][$network];
            $event = AttendanceEvent::create([
                'employee_id' => $employee->employee_id,
                'site_id' => $siteId,
                'event_type' => $type,
                'occurred_at' => $now,
                'source' => 'web',
                'created_by' => $user->id,
                'note' => 'Web clock-'.($type === 'IN' ? 'in' : 'out')." ($where)",
                'recorded_at' => $now,
            ]);
            $row = CardClockIn::create([
                'id' => (string) Str::uuid(),
                'channel' => 'web',
                'employee_id' => $employee->employee_id,
                'event_type' => $type,
                'occurred_at' => $now,
                'received_at' => $now,
                'recorded_offline' => false,
                'outcome' => 'recorded',
                'face_result' => $check['face'],
                'face_score' => $check['score'],
                'server_face_result' => $check['face'],
                'server_face_score' => $check['score'],
                'review' => $needsReview ? 'needs_review' : 'none',
                'photo' => PhotoStore::encrypt($front),
                'turn_photo' => $turned !== null ? PhotoStore::encrypt($turned) : null,
                'network_type' => $network,
                'client_address' => mb_substr($ip, 0, 45),
                'prompt' => $prompt,
                'prompt_result' => $prompt ? $check['prompt'] : null,
                'event_id' => $event->id,
            ]);
            Audit::record(Audit::actorFor($user), 'event.web_clock', 'event:'.$event->id, ['employee' => $employee->employee_id,
                'type' => $type, 'network' => $network, 'face' => $check['face'], 'prompt' => $row->prompt_result, 'review' => $row->review]);
            if ($row->review === 'needs_review') {
                $employeeId = (string) $employee->employee_id;
                app(Notifier::class)->safely(fn (Notifier $n) => $n->send($n->approvers('attendance_review', 'update', $employeeId),
                    'card_review', 'Photo checks to do', 'Latest: '.($employee->display_name ?? $employeeId).', web '.$type.' at '
                    .$now->copy()->setTimezone(config('attendance.timezone'))->format('D j M H:i'), '/corrections', 'card_review'));
            }

            return [$event, false, $row->review];
        });
    }

    /**
     * The face match of the first photo and the head-turn check of the second:
     * ['face' => match|no_match|no_face|not_checked, 'score' => ?float,
     *  'prompt' => passed|failed|no_face|not_checked].
     */
    public function check(string $employeeId, string $front, ?string $turned, ?string $prompt): array
    {
        $photo = EmployeePhoto::where('employee_id', $employeeId)->where('status', 'approved')->first();
        $reference = $photo ? $this->faces->storedTemplate($photo) : null;
        $a = $this->faces->template($front);
        $result = ['face' => 'not_checked', 'score' => null, 'prompt' => 'not_checked'];
        if ($a === null) {
            return $result; // the face service cannot be reached: a person checks it
        }
        if (! $a['face']) {
            return ['face' => 'no_face', 'score' => null, 'prompt' => $prompt ? 'no_face' : 'not_checked'];
        }
        if ($reference !== null) {
            $score = FaceService::similarity($reference, $a['template']);
            $result = ['face' => $score >= FaceService::MATCH_THRESHOLD ? 'match' : 'no_match', 'score' => round($score, 4)] + $result;
        }
        if (! $prompt || $turned === null) {
            return $result;
        }
        $b = $this->faces->template($turned);
        if ($b === null) {
            return $result;
        }
        if (! $b['face']) {
            return ['prompt' => 'no_face'] + $result;
        }
        $result['prompt'] = self::turnedAsAsked($a, $b, $prompt) ? 'passed' : 'failed';

        return $result;
    }

    /** The second face is the same person as the first, with the head turned to the asked side. */
    public static function turnedAsAsked(array $front, array $turned, string $prompt): bool
    {
        $y1 = self::yaw($front['landmarks'] ?? null);
        $y2 = self::yaw($turned['landmarks'] ?? null);
        if ($y1 === null || $y2 === null) {
            return false;
        }
        $sign = $prompt === 'left' ? 1 : -1;

        return $sign * $y2 >= self::TURNED && $sign * ($y2 - $y1) >= self::MOVED
            && FaceService::similarity($front['template'], $turned['template']) >= self::SAME_PERSON;
    }

    /**
     * The head turn from the face service's landmarks (right eye, left eye, nose tip, ...):
     * the nose tip's distance from the middle of the eyes, in eye distances. Positive when the
     * head turns to the person's left on a photo that is not mirrored.
     */
    public static function yaw(mixed $landmarks): ?float
    {
        if (! is_array($landmarks) || count($landmarks) < 3) {
            return null;
        }
        [$right, $left, $nose] = $landmarks;
        $eyes = abs((float) $left[0] - (float) $right[0]);
        if ($eyes < 1) {
            return null;
        }

        return ((float) $nose[0] - ((float) $left[0] + (float) $right[0]) / 2) / $eyes;
    }

    /** Why this person cannot clock in on the web, or null. */
    private function refusal(?Employee $employee): ?string
    {
        return match (true) {
            ! self::enabled() => 'WEB_CLOCK_OFF',
            $employee === null => 'NO_EMPLOYEE_RECORD',
            $employee->isHeld() => 'EMPLOYEE_DISABLED',
            ! $employee->isActive() => 'STAFF_RECORD_INACTIVE',
            default => null,
        };
    }

    /**
     * A new head-turn prompt for this person's next clock-in: ['id', 'direction']. The page
     * sends the id back with the photos (each open page has its own prompt).
     */
    private function newPrompt(User $user): array
    {
        $id = Str::random(20);
        $direction = random_int(0, 1) ? 'left' : 'right';
        Cache::put($this->promptKey($user, $id), $direction, now()->addMinutes(self::PROMPT_MINUTES));

        return ['id' => $id, 'direction' => $direction];
    }

    private function promptKey(User $user, string $id): string
    {
        return 'web-clock-prompt:'.$user->id.':'.$id;
    }

    /** The person's latest clock-in or clock-out of the current work day, if any. */
    public function lastToday(Employee $employee): ?AttendanceEvent
    {
        $tz = config('attendance.timezone');
        $now = Carbon::now($tz);
        $calendar = WorkCalendar::for([$employee->employee_id], $now->copy()->subDay()->toDateString(), $now->toDateString());
        $today = $calendar->workDateOf($employee, $now);
        $last = AttendanceEvent::effective()->where('employee_id', $employee->employee_id)
            ->where('occurred_at', '>=', $now->copy()->utc()->subHours(self::LOOK_BACK_HOURS))->orderByDesc('occurred_at')->first();

        return $last && $calendar->workDateOf($employee, $last->occurred_at->copy()->setTimezone($tz)) === $today ? $last : null;
    }

    /** Clears web clock-in photos older than the keeping period, unless still under review. */
    public static function clearOldPhotos(): int
    {
        $days = max(1, (int) config('attendance.web_clock.photo_days'));

        return DB::table('card_clock_ins')->where('channel', 'web')->whereNull('photo_deleted_at')
            ->where('occurred_at', '<', Carbon::now('UTC')->subDays($days))->where('review', '!=', 'needs_review')
            ->update(['photo' => null, 'turn_photo' => null, 'photo_deleted_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.v')]);
    }
}
