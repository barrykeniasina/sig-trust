<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeCard;
use App\Models\EmployeePhoto;
use App\Services\Attendance\CardClockInService;
use App\Services\Cards\CardRejected;
use App\Services\Cards\CardTokens;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Printed QR cards. HR and administrators issue, reprint and cancel them in the portal;
 * registered kiosks fetch the keys and refused-card list, and check a scanned card.
 */
class CardController extends Controller
{
    public function __construct(private CardTokens $cards) {}

    /** Card history for one employee, newest first. */
    public function index(string $employeeId)
    {
        Employee::findOrFail($employeeId);

        return ['cards' => EmployeeCard::where('employee_id', $employeeId)->orderByDesc('issued_at')->limit(20)->get()
            ->map(fn (EmployeeCard $c) => $this->describe($c))];
    }

    /** Print a new card: needs an active employee with an approved photo. Replaces the current card. */
    public function store(Request $request, string $employeeId)
    {
        $actor = $request->user();
        if ($actor->employee_id === $employeeId) {
            return response()->json(['error' => 'OWN_CARD_NOT_ALLOWED'], 403);
        }
        $employee = Employee::with('department')->findOrFail($employeeId);
        if (! $employee->isActive()) {
            return response()->json(['error' => 'EMPLOYEE_INACTIVE'], 409);
        }
        if (! EmployeePhoto::where('employee_id', $employeeId)->where('status', 'approved')->exists()) {
            return response()->json(['error' => 'PHOTO_REQUIRED'], 409);
        }
        $who = Audit::actorFor($actor);
        [$card, $token, $replaced] = $this->cards->issue($employee, $who);
        Audit::record($who, 'card.issued', 'employee:'.$employeeId, ['card' => $card->card_id, 'replaced' => $replaced]);

        return response()->json($this->printable($card, $employee, $token), 201)->header('Cache-Control', 'no-store');
    }

    /** Print the active card again (same QR). */
    public function reprint(Request $request, string $employeeId, string $cardId)
    {
        $actor = $request->user();
        if ($actor->employee_id === $employeeId) {
            return response()->json(['error' => 'OWN_CARD_NOT_ALLOWED'], 403);
        }
        $card = EmployeeCard::where('employee_id', $employeeId)->findOrFail($cardId);
        if ($card->status !== 'active') {
            return response()->json(['error' => 'CARD_NOT_ACTIVE'], 409);
        }
        try {
            $token = $this->cards->token($card);
        } catch (CardRejected $e) {
            return response()->json(['error' => $e->reason], 409);
        }
        Audit::record(Audit::actorFor($actor), 'card.reprinted', 'employee:'.$employeeId, ['card' => $card->card_id]);

        return response()->json($this->printable($card, $card->employee()->with('department')->first(), $token))
            ->header('Cache-Control', 'no-store');
    }

    /** Cancel a lost or withdrawn card. Kiosks refuse it from their next update. */
    public function cancel(Request $request, string $employeeId, string $cardId)
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:500']);
        $who = Audit::actorFor($request->user());

        return DB::transaction(function () use ($employeeId, $cardId, $data, $who) {
            $card = EmployeeCard::lockForUpdate()->where('employee_id', $employeeId)->findOrFail($cardId);
            if ($card->status !== 'active') {
                return response()->json(['error' => 'CARD_NOT_ACTIVE'], 409);
            }
            $card->fill(['status' => 'cancelled', 'ended_at' => now(), 'ended_by' => $who, 'end_reason' => $data['reason']])->save();
            Audit::record($who, 'card.cancelled', 'employee:'.$employeeId, ['card' => $card->card_id]);

            return $this->describe($card);
        });
    }

    // --- Registered kiosks -------------------------------------------------------------

    /** Public card keys and refused cards, for checking cards without the network. */
    public function trust()
    {
        return response()->json($this->cards->trustList())->header('Cache-Control', 'no-store');
    }

    /**
     * Clock-ins from the kiosk tablet app, in batches of up to 10 (each carries a photo).
     * Each has an ID made by the tablet: sending the same one again returns the first result.
     * sent_at is the tablet's clock when sending, used to spot a wrong tablet clock.
     */
    public function clockIns(Request $request, CardClockInService $service)
    {
        $data = $request->validate([
            'sent_at' => 'required|date',
            'events' => 'required|array|min:1|max:10',
            'events.*.id' => 'required|uuid',
            'events.*.token' => 'required|string|max:1024',
            'events.*.action' => 'required|in:IN,OUT',
            'events.*.occurred_at' => 'required|date',
            'events.*.photo' => 'nullable|string|max:700000',
            'events.*.face_result' => 'required|in:not_checked,match,no_match,no_face',
            'events.*.face_score' => 'nullable|numeric|between:0,1',
            'events.*.offline' => 'boolean',
        ]);
        $terminal = $request->attributes->get('terminal');
        $skew = (int) round(\Illuminate\Support\Carbon::parse($data['sent_at'])->getTimestamp() - microtime(true));
        $results = array_map(fn ($item) => $service->record($terminal, $item, $skew), $data['events']);

        return response()->json([
            'results' => $results,
            'server_time' => now('UTC')->toIso8601ZuluString('millisecond'),
            'clock_skew_seconds' => $skew,
        ]);
    }

    /** Check a scanned card online, without recording anything. */
    public function check(Request $request)
    {
        $data = $request->validate(['token' => 'required|string|max:1024']);
        try {
            ['card' => $card, 'employee' => $employee] = $this->cards->verify($data['token']);
        } catch (CardRejected $e) {
            return response()->json(['valid' => false, 'reason' => $e->reason, 'card_id' => $e->card?->card_id]);
        }

        return [
            'valid' => true,
            'card_id' => $card->card_id,
            'employee_id' => $employee->employee_id,
            'display_name' => $employee->display_name,
            'expires_at' => $card->expires_at->toIso8601ZuluString(),
        ];
    }

    private function describe(EmployeeCard $c): array
    {
        $tz = config('attendance.timezone');

        return [
            'card_id' => $c->card_id,
            'number' => $c->printedNumber(),
            'status' => $c->status,
            'issued_at' => $c->issued_at->setTimezone($tz)->format('Y-m-d H:i'),
            'expires_on' => $c->expires_at->setTimezone($tz)->format('Y-m-d'),
            'issued_by' => $c->issued_by,
            'ended_at' => $c->ended_at?->setTimezone($tz)->format('Y-m-d H:i'),
            'ended_by' => $c->ended_by,
            'end_reason' => $c->end_reason,
        ];
    }

    private function printable(EmployeeCard $card, Employee $employee, string $token): array
    {
        return $this->describe($card) + [
            'token' => $token,
            'employee_id' => $employee->employee_id,
            'display_name' => $employee->display_name,
            'department' => $employee->department?->name,
            'division' => $employee->division,
            'organisation' => $employee->organisation ?: config('attendance.credential.default_organisation'),
        ];
    }
}
