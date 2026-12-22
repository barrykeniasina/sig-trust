<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeePhoto;
use App\Services\Faces\FaceService;
use App\Services\Photos\PhotoStore;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Employee photos for the face check at the kiosk (HR and administrators).
 *
 * A photo the officer took when registering is "pending" until HR confirms it with the
 * officer in front of them. A photo the officer took in My attendance (1.1.19) is used at once
 * but stays "self-provided" until HR confirms it the same way. A photo HR takes in person
 * is approved at once. Nobody can
 * take or confirm their own photo. Only the image itself is ever returned, never cached.
 */
class PhotoController extends Controller
{
    public function __construct(private PhotoStore $photos, private FaceService $faces) {}

    /** The employee's approved photo, or with ?status=pending the one waiting for confirmation. */
    public function show(Request $request, string $employeeId)
    {
        $status = $request->query('status') === 'pending' ? 'pending' : 'approved';
        $photo = EmployeePhoto::where('employee_id', $employeeId)->where('status', $status)->orderByDesc('id')->first();

        return $photo ? $this->photos->response($photo) : response()->json(['error' => 'NO_PHOTO'], 404);
    }

    /** The photo sent with a registration request. */
    public function registration(Request $request, int $id)
    {
        $registration = \App\Models\RegistrationRequest::find($id);
        if (! $registration || ! $request->user()->coversUnit($registration->department_id)) {
            return response()->json(['error' => 'NO_PHOTO'], 404);
        }
        $photo = EmployeePhoto::where('registration_request_id', $id)->orderByDesc('id')->first();

        return $photo ? $this->photos->response($photo) : response()->json(['error' => 'NO_PHOTO'], 404);
    }

    /** HR takes the photo in person: it replaces any earlier photo and is approved at once. */
    public function capture(Request $request, string $employeeId)
    {
        $actor = $request->user();
        if ($actor->employee_id === $employeeId) {
            return response()->json(['error' => 'OWN_PHOTO_NOT_ALLOWED'], 403);
        }
        $employee = Employee::findOrFail($employeeId);
        if (! $employee->isActive()) {
            return response()->json(['error' => 'EMPLOYEE_INACTIVE'], 409);
        }
        $jpeg = $this->photos->normalise($request->input('photo'));
        $who = Audit::actorFor($actor);

        $result = DB::transaction(function () use ($employee, $jpeg, $who) {
            $replaced = $this->replaceCurrent($employee->employee_id, $who);
            $photo = EmployeePhoto::create($this->photos->attributes($jpeg) + [
                'employee_id' => $employee->employee_id,
                'status' => 'approved',
                'source' => 'hr_capture',
                'captured_by' => $who,
                'captured_at' => now(),
                'reviewed_by' => $who,
                'reviewed_at' => now(),
            ]);
            Audit::record($who, 'photo.captured', 'employee:'.$employee->employee_id,
                ['photo' => $photo->id, 'replaced' => $replaced]);

            return $photo;
        });

        // The face template is made after the commit (the face service may take a moment).
        return response()->json(['status' => 'approved', 'face' => $this->faces->refresh($result)], 201);
    }

    /** HR confirms (or rejects) the photo the officer sent, with the officer in front of them. */
    public function decide(Request $request, string $employeeId)
    {
        $data = $request->validate([
            'decision' => 'required|in:approve,reject',
            'note' => 'nullable|string|max:500',
        ]);
        $actor = $request->user();
        if ($actor->employee_id === $employeeId) {
            return response()->json(['error' => 'OWN_PHOTO_NOT_ALLOWED'], 403);
        }
        $who = Audit::actorFor($actor);

        $result = DB::transaction(function () use ($employeeId, $data, $who) {
            $photo = EmployeePhoto::lockForUpdate()->where('employee_id', $employeeId)->where('status', 'pending')
                ->orderByDesc('id')->first()
                // Or the photo the officer took themselves, not yet confirmed.
                ?? EmployeePhoto::lockForUpdate()->where('employee_id', $employeeId)->where('status', 'approved')
                    ->where('source', 'self_service')->whereNull('reviewed_at')->first();
            if (! $photo) {
                return response()->json(['error' => 'NO_PHOTO'], 404);
            }
            if ($photo->status === 'approved' && $data['decision'] === 'approve') {
                $photo->fill(['reviewed_by' => $who, 'reviewed_at' => now(), 'review_note' => $data['note'] ?? null])->save();
                Audit::record($who, 'photo.confirmed', 'employee:'.$employeeId, ['photo' => $photo->id]);

                return ['status' => 'approved', 'face' => $photo->face_model === null ? 'unavailable' : ($photo->face_model === 'none' ? 'not_found' : 'found')];
            }
            if ($data['decision'] === 'reject') {
                PhotoStore::discard($photo, 'rejected', $who, $data['note'] ?? null);
                Audit::record($who, 'photo.rejected', 'employee:'.$employeeId, ['photo' => $photo->id]);

                return ['status' => 'rejected'];
            }
            $replaced = $this->replaceCurrent($employeeId, $who, except: $photo->id);
            $photo->fill(['status' => 'approved', 'reviewed_by' => $who, 'reviewed_at' => now(),
                'review_note' => $data['note'] ?? null])->save();
            Audit::record($who, 'photo.approved', 'employee:'.$employeeId, ['photo' => $photo->id, 'replaced' => $replaced]);

            return $photo;
        });

        // The face template is made after the commit (the face service may take a moment).
        return $result instanceof EmployeePhoto
            ? ['status' => 'approved', 'face' => $this->faces->refresh($result)]
            : $result;
    }

    /** Retire the approved photo and any other pending ones. Returns how many were retired. */
    private function replaceCurrent(string $employeeId, string $who, ?int $except = null): int
    {
        $rows = EmployeePhoto::lockForUpdate()->where('employee_id', $employeeId)
            ->whereIn('status', ['approved', 'pending'])
            ->when($except, fn ($q) => $q->where('id', '!=', $except))->get();
        foreach ($rows as $row) {
            PhotoStore::discard($row, 'replaced', $who);
        }

        return $rows->count();
    }
}
