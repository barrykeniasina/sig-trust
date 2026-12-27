<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AbsenceDocument;
use App\Models\AbsenceReason;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\DailySummaryService;
use App\Services\Notifications\Notifier;
use App\Services\Photos\DocumentImage;
use App\Services\Photos\PhotoStore;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Absence and lateness reasons. Officers give the reason for their own absent days, or for
 * arriving late on a day flagged "late" (kind "late", one day); supervisors and HR
 * record it for people in their scope (for example from a doctor's report handed in).
 * Someone else with the "Absence reasons" update permission accepts or rejects it: never
 * the person who recorded it, never for their own absence. Accepted reasons show the days
 * as "explained absence" in reports. Documents are PNG or JPG images, shrunk and encrypted.
 */
class AbsenceController extends Controller
{
    /** Documents per reason. */
    private const MAX_DOCUMENTS = 5;

    /** GET /absence-reasons: own reasons, or (Absence reasons: read) those of people in scope. */
    public function index(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'status' => 'nullable|in:pending,accepted,rejected,withdrawn,all',
            'kind' => 'nullable|in:absence,late,all',
            'mine' => 'nullable|boolean',
        ]);
        $status = $data['status'] ?? 'all';
        $query = AbsenceReason::with(['employee.department', 'submitter', 'decider', 'documents'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(($data['kind'] ?? 'all') !== 'all', fn ($q) => $q->where('kind', $data['kind']))
            ->when($request->integer('request'), fn ($q, $id) => $q->whereKey($id))
            ->orderByDesc('created_at')
            ->limit(300);
        if ($request->boolean('mine') || ! $user->may('absence', 'read')) {
            $query->where('employee_id', $user->employee_id ?? '');
        } else {
            $user->limitToVisible($query);
        }

        return [
            'reasons' => $query->get()->map(fn (AbsenceReason $r) => $this->toPublic($r, $user))->values(),
            'kinds' => collect(AbsenceReason::REASONS)->map(fn ($label, $code) => [
                'code' => $code, 'label' => $label, 'needs_document' => in_array($code, AbsenceReason::NEEDS_DOCUMENT, true),
            ])->values(),
            'late_kinds' => collect(AbsenceReason::LATE_REASONS)->map(fn ($label, $code) => [
                'code' => $code, 'label' => $label, 'needs_document' => false,
            ])->values(),
            'limits' => ['max_days' => AbsenceReason::MAX_DAYS, 'max_age_days' => AbsenceReason::MAX_AGE_DAYS,
                'max_documents' => self::MAX_DOCUMENTS, 'max_side' => DocumentImage::MAX_SIDE],
        ];
    }

    /** POST /absence-reasons (multipart): dates, reason, note and up to MAX_DOCUMENTS images. */
    public function store(Request $request, DailySummaryService $summaries)
    {
        $user = $request->user();
        $kind = $request->input('kind') === 'late' ? 'late' : 'absence';
        if ($kind === 'late') {
            $request->merge(['end_date' => $request->input('start_date')]); // one day
        }
        $data = $request->validate([
            'kind' => 'nullable|in:absence,late',
            'employee_id' => 'nullable|string|max:50',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'reason' => ['required', Rule::in(array_keys(AbsenceReason::reasonsFor($kind)))],
            'note' => 'nullable|string|max:1000',
            'documents' => 'nullable|array|max:'.self::MAX_DOCUMENTS,
            'documents.*' => 'file|max:2048',
        ], ['documents.*.max' => 'Each document may be at most 2 MB.']);

        $employeeId = $data['employee_id'] ?? null;
        $own = ! $employeeId || $employeeId === $user->employee_id;
        if ($own) {
            if (! $user->employee_id) {
                return response()->json(['error' => 'NO_EMPLOYEE_RECORD'], 403);
            }
            if (! $user->may('self_service', 'create')) {
                return response()->json(['error' => 'FORBIDDEN'], 403);
            }
            $employeeId = $user->employee_id;
        } elseif (! $user->may('absence', 'create') || ! $this->inScope($user, $employeeId)) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }
        if (! Employee::where('employee_id', $employeeId)->exists()) {
            throw ValidationException::withMessages(['employee_id' => 'Choose a person from the list.']);
        }

        $tz = config('attendance.timezone');
        $today = Carbon::now($tz)->startOfDay();
        $start = Carbon::createFromFormat('Y-m-d', $data['start_date'], $tz)->startOfDay();
        $end = Carbon::createFromFormat('Y-m-d', $data['end_date'], $tz)->startOfDay();
        if ($end->gt($today)) {
            throw ValidationException::withMessages(['end_date' => 'Give reasons for days that have passed (today at the latest). Planned time away is leave.']);
        }
        if ($start->lt($today->copy()->subDays(AbsenceReason::MAX_AGE_DAYS))) {
            throw ValidationException::withMessages(['start_date' => 'The absence must be within the last '.AbsenceReason::MAX_AGE_DAYS.' days.']);
        }
        if ($start->diffInDays($end) >= AbsenceReason::MAX_DAYS) {
            throw ValidationException::withMessages(['end_date' => 'One reason covers at most '.AbsenceReason::MAX_DAYS.' days. For a longer absence, record sick leave.']);
        }
        if ($kind === 'late') {
            // Only for a day with a late arrival on record.
            $day = $summaries->summarise([(string) $employeeId], $start, $start)[0] ?? null;
            if (! $day || ! array_intersect(['late', 'late_explained'], $day['flags'])) {
                throw ValidationException::withMessages(['start_date' => 'No late arrival is recorded on that day.']);
            }
        }
        $files = $request->file('documents', []);
        if ($kind === 'absence' && in_array($data['reason'], AbsenceReason::NEEDS_DOCUMENT, true) && ! $files) {
            throw ValidationException::withMessages(['documents' => "Attach a photo or scan of the doctor's report."]);
        }
        // Shrink first: a refused image stops the whole request before anything is saved.
        $images = [];
        foreach ($files as $i => $file) {
            $images[] = [$file, DocumentImage::shrink($file, "documents.$i")];
        }

        $result = DB::transaction(function () use ($user, $data, $kind, $employeeId, $start, $end, $images) {
            $overlap = AbsenceReason::where('employee_id', $employeeId)->where('kind', $kind)->whereIn('status', AbsenceReason::OPEN)
                ->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())
                ->lockForUpdate()->exists();
            if ($overlap) {
                return null;
            }
            $reason = AbsenceReason::create([
                'employee_id' => $employeeId,
                'kind' => $kind,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'reason' => $data['reason'],
                'note' => $data['note'] ?? null,
                'status' => 'pending',
                'submitted_by' => $user->id,
            ]);
            foreach ($images as [$file, $image]) {
                $this->saveDocument($reason, $file, $image, $user);
            }

            return $reason;
        });
        if (! $result) {
            return response()->json(['error' => 'ABSENCE_OVERLAP'], 409);
        }
        Audit::record(Audit::actorFor($user), 'absence.submitted', 'absence:'.$result->id, [
            'employee' => $employeeId, 'kind' => $kind, 'reason' => $data['reason'], 'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'documents' => count($images), 'acting_for' => $own ? null : $user->actingForEmployee((string) $employeeId)?->username,
        ]);

        app(Notifier::class)->safely(function (Notifier $n) use ($result, $user, $own) {
            $result->load('employee');
            [$what, $detail] = $this->describe($result);
            $n->send($n->approvers('absence', 'update', (string) $result->employee_id, [$user->id]), 'absence.submitted',
                $what.' from '.($result->employee?->display_name ?? $result->employee_id).' to decide', $detail, '/absence');
            if (! $own) {
                $n->send($n->accountsOf((string) $result->employee_id, [$user->id]), 'absence.recorded',
                    $user->display_name.' recorded a '.strtolower($what).' for you', $detail, '/absence');
            }
        });

        return response()->json(['id' => $result->id], 201);
    }

    /** "Absence reason" or "Lateness reason", and "reason · dates" for notifications. */
    private function describe(AbsenceReason $r): array
    {
        return [$r->kind === 'late' ? 'Lateness reason' : 'Absence reason',
            AbsenceReason::labelFor($r->kind, $r->reason).' · '.Notifier::dates($r->start_date->toDateString(), $r->end_date->toDateString())];
    }

    /** POST /absence-reasons/{id}/documents: add pages while the reason is pending (e.g. the report came later). */
    public function addDocuments(Request $request, int $id)
    {
        $user = $request->user();
        $request->validate([
            'documents' => 'required|array|min:1|max:'.self::MAX_DOCUMENTS,
            'documents.*' => 'file|max:2048',
        ], ['documents.*.max' => 'Each document may be at most 2 MB.']);
        $reason = AbsenceReason::withCount('documents')->find($id);
        if (! $reason || ! $this->canEdit($user, $reason)) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }
        if ($reason->status !== 'pending') {
            return response()->json(['error' => 'ALREADY_DECIDED'], 409);
        }
        $files = $request->file('documents');
        if ($reason->documents_count + count($files) > self::MAX_DOCUMENTS) {
            throw ValidationException::withMessages(['documents' => 'At most '.self::MAX_DOCUMENTS.' documents per absence.']);
        }
        $images = [];
        foreach ($files as $i => $file) {
            $images[] = [$file, DocumentImage::shrink($file, "documents.$i")];
        }
        foreach ($images as [$file, $image]) {
            $this->saveDocument($reason, $file, $image, $user);
        }
        Audit::record(Audit::actorFor($user), 'absence.document_added', 'absence:'.$reason->id, ['documents' => count($images)]);

        return response()->json(['documents' => $reason->documents_count + count($images)], 201);
    }

    /** GET /absence-reasons/{id}/documents/{documentId}: the shrunk image, for those who may see the reason. */
    public function document(Request $request, int $id, int $documentId)
    {
        $user = $request->user();
        $reason = AbsenceReason::find($id);
        $document = $reason ? AbsenceDocument::where('absence_reason_id', $reason->id)->find($documentId) : null;
        if (! $document || ! $this->canSee($user, $reason)) {
            return response()->json(['error' => 'NOT_FOUND'], 404);
        }
        Audit::record(Audit::actorFor($user), 'absence.document_viewed', 'absence:'.$reason->id, ['document' => $document->id]);

        return response(PhotoStore::decryptValue($document->content), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'inline; filename="absence-'.$reason->id.'-'.$document->id.'.jpg"',
        ]);
    }

    /** POST /absence-reasons/{id}/decision: accept or reject (a note is required to reject). */
    public function decide(Request $request, int $id)
    {
        $user = $request->user();
        $data = $request->validate([
            'decision' => 'required|in:accept,reject',
            'note' => 'required_if:decision,reject|nullable|string|max:1000',
        ], ['note.required_if' => 'Say why the reason is not accepted.']);

        $result = DB::transaction(function () use ($user, $data, $id) {
            $reason = AbsenceReason::lockForUpdate()->find($id);
            if (! $reason || ! $this->canDecide($user, $reason)) {
                return response()->json(['error' => 'FORBIDDEN'], 403);
            }
            if ($reason->status !== 'pending') {
                return response()->json(['error' => 'ALREADY_DECIDED'], 409);
            }
            $reason->status = $data['decision'] === 'accept' ? 'accepted' : 'rejected';
            $reason->decided_by = $user->id;
            $reason->decided_at = Carbon::now('UTC');
            $reason->decision_note = $data['note'] ?? null;
            $reason->save();
            Audit::record(Audit::actorFor($user), 'absence.'.$reason->status, 'absence:'.$reason->id,
                ['employee' => $reason->employee_id, 'acting_for' => $user->actingForEmployee((string) $reason->employee_id)?->username]);

            return ['status' => $reason->status];
        });
        if (is_array($result)) {
            app(Notifier::class)->safely(function (Notifier $n) use ($id, $user) {
                $reason = AbsenceReason::with('employee')->find($id);
                [$what, $detail] = $this->describe($reason);
                $outcome = $reason->status === 'accepted' ? 'accepted' : 'not accepted';
                $to = $n->accountsOf((string) $reason->employee_id, [$user->id])->pluck('id')->push((int) $reason->submitted_by)
                    ->reject(fn ($id) => $id === (int) $user->id);
                $n->send($to, 'absence.'.$reason->status, $what.' '.$outcome.' by '.$user->display_name,
                    ($reason->employee?->display_name ? $reason->employee->display_name.': ' : '').$detail.($reason->decision_note ? ' — '.$reason->decision_note : ''), '/absence');
            });
        }

        return $result;
    }

    /** POST /absence-reasons/{id}/withdraw: the person it is about, or whoever recorded it, while pending. */
    public function withdraw(Request $request, int $id)
    {
        $user = $request->user();

        return DB::transaction(function () use ($user, $id) {
            $reason = AbsenceReason::lockForUpdate()->find($id);
            if (! $reason || ! $this->canEdit($user, $reason)) {
                return response()->json(['error' => 'FORBIDDEN'], 403);
            }
            if ($reason->status !== 'pending') {
                return response()->json(['error' => 'ALREADY_DECIDED'], 409);
            }
            $reason->status = 'withdrawn';
            $reason->decided_by = $user->id;
            $reason->decided_at = Carbon::now('UTC');
            $reason->save();
            Audit::record(Audit::actorFor($user), 'absence.withdrawn', 'absence:'.$reason->id, ['employee' => $reason->employee_id]);

            return ['status' => 'withdrawn'];
        });
    }

    private function saveDocument(AbsenceReason $reason, $file, array $image, User $user): void
    {
        $name = preg_replace('/[^\pL\pN ._()-]+/u', '_', (string) $file->getClientOriginalName()) ?: 'document';
        AbsenceDocument::create([
            'absence_reason_id' => $reason->id,
            'original_name' => mb_substr($name, 0, 150),
            'bytes' => strlen($image['jpeg']),
            'width' => $image['width'],
            'height' => $image['height'],
            'sha256' => hash('sha256', $image['jpeg']),
            'content' => PhotoStore::encrypt($image['jpeg']),
            'uploaded_by' => $user->id,
        ]);
    }

    private function inScope(User $user, string $employeeId): bool
    {
        $scope = $user->visibleEmployeeIds();

        return $scope === null || in_array($employeeId, array_map('strval', $scope), true);
    }

    private function isOwn(User $user, AbsenceReason $reason): bool
    {
        return $user->employee_id !== null && (string) $reason->employee_id === (string) $user->employee_id;
    }

    private function canSee(User $user, AbsenceReason $reason): bool
    {
        return ($this->isOwn($user, $reason) && $user->may('self_service', 'read'))
            || ($user->may('absence', 'read') && $this->inScope($user, (string) $reason->employee_id));
    }

    /** Add documents or withdraw: the person it is about, whoever recorded it, or a recorder in scope. */
    private function canEdit(User $user, AbsenceReason $reason): bool
    {
        return $this->isOwn($user, $reason)
            || (int) $reason->submitted_by === (int) $user->id
            || ($user->may('absence', 'create') && $this->inScope($user, (string) $reason->employee_id));
    }

    /** Four eyes: never one's own absence, never a reason one recorded. */
    private function canDecide(User $user, AbsenceReason $reason): bool
    {
        return ! $this->isOwn($user, $reason)
            && (int) $reason->submitted_by !== (int) $user->id
            && $user->may('absence', 'update')
            && $this->inScope($user, (string) $reason->employee_id);
    }

    private function toPublic(AbsenceReason $r, User $user): array
    {
        $tz = config('attendance.timezone');

        return [
            'id' => $r->id,
            'employee_id' => $r->employee_id,
            'employee_name' => $r->employee?->display_name,
            'department' => $r->employee?->department?->name,
            'start_date' => $r->start_date->toDateString(),
            'end_date' => $r->end_date->toDateString(),
            'days' => $r->start_date->diffInDays($r->end_date) + 1,
            'kind' => $r->kind,
            'reason' => $r->reason,
            'reason_label' => AbsenceReason::labelFor($r->kind, $r->reason),
            'note' => $r->note,
            'status' => $r->status,
            'submitted_by' => $r->submitter?->display_name,
            'submitted_by_self' => $r->submitter?->employee_id !== null && $r->submitter?->employee_id === $r->employee_id,
            'created_at' => Carbon::parse($r->created_at)->setTimezone($tz)->format('Y-m-d H:i'),
            'decided_by' => $r->decider?->display_name,
            'decided_at' => $r->decided_at?->copy()->setTimezone($tz)->format('Y-m-d H:i'),
            'decision_note' => $r->decision_note,
            'documents' => $r->documents->map(fn (AbsenceDocument $d) => [
                'id' => $d->id, 'name' => $d->original_name, 'bytes' => $d->bytes, 'width' => $d->width, 'height' => $d->height,
            ])->values(),
            'can_decide' => $r->status === 'pending' && $this->canDecide($user, $r),
            'can_edit' => $r->status === 'pending' && $this->canEdit($user, $r),
        ];
    }
}
