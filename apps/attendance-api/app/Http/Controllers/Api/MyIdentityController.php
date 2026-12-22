<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeCard;
use App\Models\EmployeePhoto;
use App\Services\Cards\CardRejected;
use App\Services\Cards\CardTokens;
use App\Services\Faces\FaceService;
use App\Services\Photos\PhotoStore;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * My attendance, "Clock in with QR" (1.1.19): the officer's own photo and QR card.
 *
 *  - Photo: only when HR has no approved photo on record. Taken with the device camera
 *    (the page offers no file upload). It is used for the kiosk face check at once, but is
 *    "self-provided" until HR confirms it with the officer in front of them: until then every
 *    kiosk clock-in goes to review. Once a photo is on record the officer cannot change it.
 *  - QR: the same signed QR as the printed card. The officer sees their active card, and may
 *    create one only when they have none (HR replaces a lost card, which cancels the old QR).
 */
class MyIdentityController extends Controller
{
    public function __construct(private PhotoStore $photos, private FaceService $faces, private CardTokens $cards) {}

    /** What the officer has: photo state and card, without the QR itself. */
    public function show(Request $request)
    {
        $employee = $this->employee($request);
        if (! $employee) {
            return ['employee' => false];
        }
        $photo = $this->approved($employee->employee_id);
        $pending = EmployeePhoto::where('employee_id', $employee->employee_id)->where('status', 'pending')->exists();
        $card = $this->activeCard($employee->employee_id);
        $tz = config('attendance.timezone');

        return [
            'employee' => true,
            'active' => $employee->isActive(),
            'photo' => [
                // none | pending (sent when registering, waiting for HR) | self (taken here, not yet
                // confirmed by HR) | confirmed (taken or confirmed by HR)
                'state' => $photo ? (self::unconfirmed($photo) ? 'self' : 'confirmed') : ($pending ? 'pending' : 'none'),
                'taken_at' => $photo?->captured_at?->setTimezone($tz)->format('Y-m-d H:i'),
                'face' => match ($photo?->face_model) { null => null, 'none' => 'not_found', default => 'found' },
            ],
            'card' => $card ? ['number' => $card->printedNumber(), 'expires_on' => $card->expires_at->setTimezone($tz)->format('Y-m-d')] : null,
        ];
    }

    /** The officer's own photo on record (or the one waiting for HR). */
    public function photo(Request $request)
    {
        $employee = $this->employee($request);
        $photo = $employee ? ($this->approved($employee->employee_id)
            ?? EmployeePhoto::where('employee_id', $employee->employee_id)->where('status', 'pending')->orderByDesc('id')->first()) : null;

        return $photo ? $this->photos->response($photo) : response()->json(['error' => 'NO_PHOTO'], 404);
    }

    /** Take my photo: only when none is on record. A photo without a usable face is refused. */
    public function storePhoto(Request $request)
    {
        $employee = $this->employee($request);
        if (! $employee) {
            return response()->json(['error' => 'NO_EMPLOYEE_RECORD'], 409);
        }
        if (! $employee->isActive()) {
            return response()->json(['error' => 'EMPLOYEE_INACTIVE'], 409);
        }
        if ($this->approved($employee->employee_id)) {
            return response()->json(['error' => 'PHOTO_ON_RECORD'], 409);
        }
        $jpeg = $this->photos->normalise($request->input('photo'));
        // Checked before saving: a photo the kiosk cannot match is no use. When the face
        // service is down the photo is kept and sig:face-templates finishes it later.
        $template = $this->faces->template($jpeg);
        if ($template !== null && ! $template['face']) {
            return response()->json(['error' => 'NO_FACE_FOUND'], 422);
        }
        $id = $employee->employee_id;
        $who = Audit::actorFor($request->user());

        return DB::transaction(function () use ($id, $jpeg, $template, $who) {
            // One at a time per person, so two quick clicks cannot both save a photo.
            Employee::lockForUpdate()->whereKey($id)->first();
            if (EmployeePhoto::where('employee_id', $id)->where('status', 'approved')->exists()) {
                return response()->json(['error' => 'PHOTO_ON_RECORD'], 409);
            }
            // A photo sent with the account request and still waiting is replaced by this one.
            $replaced = EmployeePhoto::lockForUpdate()->where('employee_id', $id)->where('status', 'pending')->get();
            foreach ($replaced as $old) {
                PhotoStore::discard($old, 'replaced', $who);
            }
            $photo = EmployeePhoto::create($this->photos->attributes($jpeg) + [
                'employee_id' => $id,
                'status' => 'approved',
                'source' => 'self_service',
                'captured_by' => $who,
                'captured_at' => now(),
            ] + ($template === null ? [] : [
                'face_template' => PhotoStore::encrypt(base64_decode($template['template'], true)),
                'face_model' => $template['model'],
            ]));
            Audit::record($who, 'photo.self_captured', 'employee:'.$id, ['photo' => $photo->id, 'replaced' => $replaced->count()]);

            return response()->json(['status' => 'self', 'face' => $template === null ? 'unavailable' : 'found'], 201);
        });
    }

    /** My QR: the active card's QR (the same as on the printed card). */
    public function card(Request $request)
    {
        $employee = $this->employee($request);
        $card = $employee ? $this->activeCard($employee->employee_id) : null;
        if (! $card) {
            return response()->json(['error' => 'NO_CARD'], 404);
        }
        try {
            $token = $this->cards->token($card);
        } catch (CardRejected $e) {
            return response()->json(['error' => $e->reason], 409);
        }
        Audit::record(Audit::actorFor($request->user()), 'card.shown_own', 'employee:'.$employee->employee_id, ['card' => $card->card_id]);

        return response()->json($this->printable($card, $employee, $token))->header('Cache-Control', 'no-store');
    }

    /** Create my QR card: only when I have none, an approved photo, and an active record. */
    public function storeCard(Request $request)
    {
        $employee = $this->employee($request);
        if (! $employee) {
            return response()->json(['error' => 'NO_EMPLOYEE_RECORD'], 409);
        }
        if (! $employee->isActive()) {
            return response()->json(['error' => 'EMPLOYEE_INACTIVE'], 409);
        }
        $id = $employee->employee_id;
        $who = Audit::actorFor($request->user());

        return DB::transaction(function () use ($employee, $id, $who) {
            Employee::lockForUpdate()->whereKey($id)->first();
            if ($this->activeCard($id)) {
                return response()->json(['error' => 'CARD_EXISTS'], 409);
            }
            if (! $this->approved($id)) {
                return response()->json(['error' => 'PHOTO_REQUIRED'], 409);
            }
            [$card, $token] = $this->cards->issue($employee, $who);
            Audit::record($who, 'card.self_issued', 'employee:'.$id, ['card' => $card->card_id]);

            return response()->json($this->printable($card, $employee, $token), 201)->header('Cache-Control', 'no-store');
        });
    }

    /** Taken by the officer here and not yet confirmed by HR. */
    public static function unconfirmed(?EmployeePhoto $photo): bool
    {
        return $photo !== null && $photo->source === 'self_service' && $photo->reviewed_at === null;
    }

    private function employee(Request $request): ?Employee
    {
        return $request->user()->employee()->with('department')->first();
    }

    private function approved(string $id): ?EmployeePhoto
    {
        return EmployeePhoto::where('employee_id', $id)->where('status', 'approved')->first();
    }

    private function activeCard(string $id): ?EmployeeCard
    {
        return EmployeeCard::where('employee_id', $id)->where('status', 'active')->where('expires_at', '>', now())
            ->orderByDesc('issued_at')->first();
    }

    private function printable(EmployeeCard $card, Employee $employee, string $token): array
    {
        $tz = config('attendance.timezone');

        return [
            'card_id' => $card->card_id,
            'number' => $card->printedNumber(),
            'status' => $card->status,
            'issued_at' => $card->issued_at->setTimezone($tz)->format('Y-m-d H:i'),
            'expires_on' => $card->expires_at->setTimezone($tz)->format('Y-m-d'),
            'token' => $token,
            'employee_id' => $employee->employee_id,
            'display_name' => $employee->display_name,
            'department' => $employee->department?->name,
            'division' => $employee->division,
            'organisation' => $employee->organisation ?: config('attendance.credential.default_organisation'),
        ];
    }
}
