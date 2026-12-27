<?php

namespace App\Services\Requests;

use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One officer's own documents: Annual Leave certificates issued to them, and what was attached to
 * their absence reasons. A list only. Nothing is stored twice: certificates are made when they are
 * downloaded, and every file opens through its existing link, which checks the access again.
 */
final class MyDocuments
{
    public const KINDS = ['certificate', 'attachment'];

    /** @return list<string> the kinds this account can have; the same permissions as the links */
    public static function kinds(User $user): array
    {
        $sources = MyRequests::sources($user);

        return array_values(array_filter(self::KINDS, fn ($kind) => in_array($kind === 'certificate' ? 'leave' : 'absence', $sources, true)));
    }

    /** @return Collection<int, array<string, mixed>> newest first */
    public function all(User $user): Collection
    {
        return collect(self::kinds($user))->flatMap(fn ($kind) => $kind === 'certificate' ? $this->certificates($user) : $this->attachments($user))
            ->sortBy([['at', 'desc'], ['id', 'desc']])->values();
    }

    private function certificates(User $user): Collection
    {
        return LeaveRequest::with(['type', 'currentRecord'])->where('employee_id', (string) $user->employee_id)->where('status', 'approved')
            ->get(['id', 'employee_id', 'leave_type_id', 'start_date', 'end_date', 'status', 'created_at'])->toBase()
            ->filter(fn (LeaveRequest $r) => $r->hasCertificate())
            ->map(fn (LeaveRequest $r) => $this->row('certificate', (int) $r->id, 'leave', (int) $r->id, 'AL-'.$r->id,
                'Annual Leave certificate and approval letter',
                // The dates and the day it was issued, as printed.
                MyRequests::dates($r->currentRecord->start_date, $r->currentRecord->end_date), $r->currentRecord->created_at, null));
    }

    private function attachments(User $user): Collection
    {
        // Never the content column: each file is an encrypted image.
        return DB::table('absence_documents as d')->join('absence_reasons as r', 'r.id', '=', 'd.absence_reason_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.uploaded_by')->where('r.employee_id', (string) $user->employee_id)
            ->get(['d.id', 'd.absence_reason_id', 'd.original_name', 'd.created_at', 'd.uploaded_by', 'r.kind', 'r.start_date', 'r.end_date', 'u.display_name'])
            ->map(fn ($d) => $this->row('attachment', (int) $d->id, 'absence', (int) $d->absence_reason_id, 'AR-'.$d->absence_reason_id, $d->original_name,
                ($d->kind === 'late' ? 'Lateness reason, ' : 'Absence reason, ').MyRequests::dates(Carbon::parse($d->start_date), Carbon::parse($d->end_date)),
                $d->created_at, (int) $d->uploaded_by === (int) $user->id ? null : $d->display_name));
    }

    private function row(string $kind, int $id, string $source, int $request, string $reference, string $title, string $detail, $at, ?string $by): array
    {
        return ['kind' => $kind, 'id' => $id, 'source' => $source, 'request_id' => $request, 'reference' => $reference, 'title' => $title,
            'detail' => $detail, 'at' => Carbon::parse($at)->timestamp, 'date' => substr((string) MyRequests::when($at), 0, 10), 'added_by' => $by];
    }
}
