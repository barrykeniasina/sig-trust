<?php

namespace App\Services\Microsoft;

use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Attendance\WorkCalendar;
use App\Services\Notifications\Notifier;
use App\Support\Audit;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Outlook notices and leave reconciliation (A2.2). A notice is a scheduled automatic reply or an
 * eligible all-day event. It never approves anything or implies a leave type: its status comes from
 * the approved records and pending requests that cover each working day, worked out when read.
 * Only digests, dates and the officer's and reviewer's own entries are stored.
 */
final class OutlookNotices
{
    /** All-day kinds an officer may act on (as in My Leave suggestions). */
    public const KINDS = ['holiday', 'leave', 'away', 'duty', 'training', 'travel', 'remote'];

    public const LABELS = [
        'clarify' => 'Needs clarification',
        'clarification_requested' => 'Clarification requested',
        'not_leave' => 'Officer: not leave or duty',
        'pending_supervisor' => 'Pending supervisor',
        'pending_hr' => 'Pending HR',
        'approved_leave' => 'Approved leave',
        'approved_duty' => 'Approved duty',
        'partial' => 'Partly covered',
        'conflict' => 'Conflicting types',
        'attendance_conflict' => 'Clock-in during approved leave or duty',
        'no_working_days' => 'No working days affected',
    ];

    public const GROUPS = [
        'clarify' => 'unresolved', 'clarification_requested' => 'unresolved', 'partial' => 'unresolved',
        'not_leave' => 'explained', 'pending_supervisor' => 'pending', 'pending_hr' => 'pending',
        'approved_leave' => 'approved', 'approved_duty' => 'approved', 'conflict' => 'conflicting',
        'attendance_conflict' => 'conflicting', 'no_working_days' => 'explained',
    ];

    public const FILTERS = ['unresolved', 'pending', 'approved', 'explained', 'conflicting'];

    private static function minute(?string $value): string
    {
        return substr((string) $value, 0, 16);
    }

    private static function local(int $timestamp, string $tz): string
    {
        return Carbon::createFromTimestamp($timestamp, $tz)->format('Y-m-d H:i:s');
    }

    /** First and last calendar day. The end is exclusive, so a midnight end adds no day. */
    public static function dates(object $notice): array
    {
        return [substr($notice->starts_at, 0, 10), Carbon::parse(self::minute($notice->ends_at))->subMinute()->toDateString()];
    }

    private static function decided(object $notice, Collection $linked): bool
    {
        return $linked->has($notice->id) || $notice->classification !== null || $notice->clarification_at !== null;
    }

    /**
     * After a complete, successful read only. A failed scan never reaches here, so it can never
     * look like a cancellation. A changed or removed notice with decisions is flagged for review;
     * one without decisions is simply refreshed.
     */
    public static function capture(string $id, string $identity, Carbon $now, array $events, bool $replyError): void
    {
        $tz = $now->timezoneName;
        $utc = now('UTC')->toDateTimeString();
        $window = $now->copy()->startOfDay()->subDays(CalendarReader::LOOKBACK)->format('Y-m-d H:i');
        $items = array_filter($events, fn ($e) => $e['kind'] === 'automatic_reply'
            || ($e['all_day'] && in_array($e['kind'], self::KINDS, true)));
        DB::transaction(function () use ($id, $identity, $now, $tz, $utc, $window, $items, $replyError) {
            $existing = DB::table('outlook_notices')->where('employee_id', $id)->where('mailbox_key', $identity)
                ->whereNull('gone_at')->lockForUpdate()->get();
            $linked = DB::table('outlook_notice_links')->whereIn('notice_id', $existing->pluck('id')->all() ?: [0])
                ->pluck('notice_id')->flip();
            $seen = [];
            foreach ($items as $event) {
                $start = self::local($event['start'], $tz);
                $end = self::local($event['end'], $tz);
                if ($event['kind'] === 'automatic_reply') {
                    // Graph has one schedule. A new range overlapping the last one is the same absence.
                    $match = $existing->first(fn ($n) => $n->source === 'automatic_reply' && ! isset($seen[$n->id])
                        && self::minute($n->starts_at) < substr($end, 0, 16) && self::minute($n->ends_at) > substr($start, 0, 16));
                    $series = $match->series_key ?? hash('sha256', 'reply|'.$identity.'|'.$event['start']);
                } else {
                    $series = hash('sha256', 'calendar|'.$identity.'|'.$event['id']);
                    $match = $existing->firstWhere('series_key', $series);
                }
                $match ??= DB::table('outlook_notices')->where('series_key', $series)->lockForUpdate()->first();
                $occurrence = hash('sha256', $series.'|'.$event['kind'].'|'.$event['start'].'|'.$event['end']);
                $values = ['kind' => $event['kind'], 'all_day' => $event['all_day'], 'starts_at' => $start, 'ends_at' => $end,
                    'occurrence_key' => $occurrence, 'last_seen_at' => $utc, 'gone_at' => null];
                if (! $match) {
                    DB::table('outlook_notices')->insert($values + ['employee_id' => $id, 'mailbox_key' => $identity,
                        'series_key' => $series, 'source' => $event['kind'] === 'automatic_reply' ? 'automatic_reply' : 'calendar',
                        'first_seen_at' => $utc]);

                    continue;
                }
                $seen[$match->id] = true;
                if (($match->occurrence_key !== $occurrence || $match->gone_at !== null)
                    && (self::decided($match, $linked) || DB::table('outlook_notice_links')->where('notice_id', $match->id)->exists())) {
                    $values['changed_at'] = $utc;
                }
                DB::table('outlook_notices')->where('id', $match->id)->update($values);
            }
            foreach ($existing as $notice) {
                if (isset($seen[$notice->id])) {
                    continue;
                }
                if ($notice->source === 'automatic_reply') {
                    // Graph shows only the current setting: a finished schedule stays as it was.
                    if ($replyError || self::minute($notice->ends_at) <= $now->format('Y-m-d H:i')) {
                        continue;
                    }
                } elseif (self::minute($notice->ends_at) <= $window) {
                    continue; // before the read window, so absent rather than removed
                }
                DB::table('outlook_notices')->where('id', $notice->id)->update(['gone_at' => $utc]
                    + (self::decided($notice, $linked) ? ['changed_at' => $utc] : []));
            }
        }, 3);
    }

    /** Approved records and pending requests per working day: [employee][date] => cover. */
    private static function coverage(array $ids, string $from, string $to): array
    {
        $cover = [];
        $kind = fn ($type, ?string $code) => $type?->kind ?? (in_array($code, ['official_duty', 'remote'], true) ? 'duty' : 'leave');
        $add = function ($item, array $value) use (&$cover, $from, $to) {
            $first = max($item->start_date->toDateString(), $from);
            $last = min($item->end_date->toDateString(), $to);
            foreach (CarbonPeriod::create($first, $last) as $day) {
                $date = $day->toDateString();
                $cover[(string) $item->employee_id][$date] ??= $value; // records are read first and win
            }
        };
        if (! $ids || $from > $to) {
            return [];
        }
        foreach (LeaveRecord::current()->with('type')->whereInList('employee_id', $ids)
            ->where('start_date', '<=', $to)->where('end_date', '>=', $from)->get() as $record) {
            $add($record, ['state' => 'approved', 'kind' => $kind($record->type, $record->category), 'request' => $record->leave_request_id]);
        }
        foreach (LeaveRequest::with('type')->whereIn('status', LeaveRequest::PENDING)->whereInList('employee_id', $ids)
            ->where('start_date', '<=', $to)->where('end_date', '>=', $from)->get() as $request) {
            $add($request, ['state' => $request->status, 'kind' => $kind($request->type, null), 'request' => $request->id]);
        }

        return $cover;
    }

    private static function compatible(string $notice, string $kind): bool
    {
        return match ($notice) {
            'holiday', 'leave' => $kind === 'leave',
            'duty', 'training', 'travel', 'remote' => $kind === 'duty',
            default => true, // an automatic reply or Out of office says nothing about the reason
        };
    }

    private static function dayStatus(object $notice, ?array $cover, ?array $row = null): string
    {
        if ($cover) {
            if (! self::compatible($notice->kind, $cover['kind'])) {
                return 'conflict';
            }
            if ($cover['state'] === 'approved') {
                return $row && $row['first_in'] !== null ? 'attendance_conflict' : 'approved_'.$cover['kind'];
            }

            return $cover['state'];
        }
        if ($notice->classification === 'neither') {
            return 'not_leave';
        }

        return self::clarificationOpen($notice) ? 'clarification_requested' : 'clarify';
    }

    private static function clarificationOpen(object $notice): bool
    {
        return $notice->clarification_at !== null && $notice->clarification_resolved_at === null;
    }

    private static function flags(object $notice): array
    {
        [$first, $last] = self::dates($notice);
        $flags = [];
        if ($notice->changed_at !== null) { // cleared when a reviewer has checked the change
            $flags[] = $notice->gone_at !== null ? 'removed' : 'changed';
        }
        if (! $notice->all_day && $first === $last) {
            $flags[] = 'partial_day';
        }

        return $flags;
    }

    private static function display(object $notice): string
    {
        [$first, $last] = self::dates($notice);
        if ($notice->all_day) {
            return $first === $last ? $first : $first.' – '.$last;
        }

        return self::minute($notice->starts_at).' – '.self::minute($notice->ends_at);
    }

    private static function statusLabel(string $status, array $flags): string
    {
        return self::LABELS[$status].(in_array('changed', $flags, true) ? ' · source changed'
            : (in_array('removed', $flags, true) ? ' · removed in Outlook' : ''));
    }

    private static function reviewer(User $user, string $employeeId): bool
    {
        return $user->may('reports', 'read') && $user->may('leave_approval', 'update')
            && $user->coversEmployee($employeeId) && (string) $user->employee_id !== $employeeId;
    }

    private static function links(array $noticeIds): Collection
    {
        return DB::table('outlook_notice_links')->whereIntegerInRaw('notice_id', $noticeIds)->orderBy('leave_request_id')->get()->groupBy('notice_id');
    }

    /** My Leave. Gone notices without decisions are not shown. */
    public static function forOfficer(string $id, Carbon $now): array
    {
        $source = app(CalendarPilot::class)->reportSource($id, $now);
        if (! $source) {
            return [];
        }
        $earliest = $now->copy()->subDays(\App\Services\Leave\LeaveService::MAX_DAYS_BACK)->startOfDay()->format('Y-m-d H:i:s');
        $notices = DB::table('outlook_notices')->where('employee_id', $id)->where('mailbox_key', $source['identity'])->where('ends_at', '>', $earliest)
            ->whereNull('dismissed_at')->orderBy('starts_at')->limit(50)->get();
        $links = self::links($notices->pluck('id')->all());
        $notices = $notices->filter(fn ($n) => $n->gone_at === null || self::decided($n, $links))->values();
        if ($notices->isEmpty()) {
            return [];
        }
        $from = $notices->min(fn ($n) => self::dates($n)[0]);
        $to = $notices->max(fn ($n) => self::dates($n)[1]);
        $to = min($to, Carbon::parse($from)->addDays(400)->toDateString());
        $cover = self::coverage([$id], $from, $to)[$id] ?? [];
        $employee = Employee::find($id);
        $calendar = WorkCalendar::for([$id], $from, $to);
        $out = [];
        foreach ($notices as $notice) {
            [$first, $last] = self::dates($notice);
            $statuses = [];
            foreach (CarbonPeriod::create($first, min($last, $to)) as $day) {
                $date = $day->toDateString();
                if ($employee && $calendar->isWorkDay($employee, $date)) {
                    $statuses[$date] = self::dayStatus($notice, $cover[$date] ?? null);
                }
            }
            $uncovered = array_keys(array_filter($statuses, fn ($s) => self::GROUPS[$s] === 'unresolved' || $s === 'not_leave'));
            $status = match (true) {
                ! $statuses => 'no_working_days',
                in_array('conflict', $statuses, true) => 'conflict',
                $uncovered && count($uncovered) < count($statuses) => 'partial',
                (bool) $uncovered => reset($statuses),
                in_array('pending_supervisor', $statuses, true) => 'pending_supervisor',
                in_array('pending_hr', $statuses, true) => 'pending_hr',
                default => reset($statuses),
            };
            $flags = self::flags($notice);
            $out[] = [
                'id' => $notice->id, 'source' => $notice->source, 'kind' => $notice->kind,
                'label' => CalendarHistory::LABELS[$notice->kind] ?? $notice->kind, 'all_day' => (bool) $notice->all_day,
                'start' => self::minute($notice->starts_at), 'end' => self::minute($notice->ends_at),
                'start_date' => $first, 'end_date' => $last, 'dates' => self::display($notice),
                'status' => $status, 'status_label' => self::statusLabel($status, $flags), 'group' => self::GROUPS[$status],
                'working_days' => count($statuses), 'uncovered' => $status === 'partial' ? $uncovered : [],
                'flags' => $flags, 'requests' => ($links->get($notice->id) ?? collect())->pluck('leave_request_id')->map(fn ($v) => (int) $v)->values(),
                'classification' => $notice->classification, 'officer_note' => $notice->officer_note,
                'clarification' => $notice->clarification_at === null ? null : [
                    'note' => $notice->clarification_note, 'at' => self::minute(Carbon::parse($notice->clarification_at, 'UTC')->setTimezone($now->timezoneName)->toDateTimeString()),
                    'open' => self::clarificationOpen($notice),
                ],
            ];
        }

        return $out;
    }

    /**
     * Reports and Today. The caller has scoped the rows and checked the reviewer permission.
     * Rows gain 'reconciliation': the notices covering that working day and their status.
     */
    public static function attach(array $rows, CalendarPilot $pilot, User $user, Carbon $now, ?string $filter): array
    {
        $ids = array_values(array_intersect($pilot->ids(), array_map('strval', array_unique(array_column($rows, 'employee_id')))));
        $notices = collect();
        $cover = [];
        if ($ids && $rows) {
            $from = min(array_column($rows, 'date'));
            $to = max(array_column($rows, 'date'));
            $notices = DB::table('outlook_notices')->whereInList('employee_id', $ids)
                ->where('starts_at', '<', Carbon::parse($to)->addDay()->toDateString())->where('ends_at', '>', $from)->get();
            $links = self::links($notices->pluck('id')->all());
            $notices = $notices->filter(fn ($n) => $n->gone_at === null || self::decided($n, $links))->groupBy('employee_id');
            $cover = self::coverage($ids, $from, $to);
        }
        $today = $now->toDateString();
        $sources = [];
        $result = [];
        foreach ($rows as $row) {
            $id = (string) $row['employee_id'];
            $entries = [];
            foreach (($row['work_day'] ?? true) ? ($notices->get($id) ?? []) : [] as $notice) {
                [$first, $last] = self::dates($notice);
                if ($row['date'] < $first || $row['date'] > $last) {
                    continue;
                }
                $status = self::dayStatus($notice, $cover[$id][$row['date']] ?? null, $row);
                $flags = self::flags($notice);
                $source = $sources[$id] ??= $pilot->reportSource($id, $now) ?? [];
                if (($source['identity'] ?? null) !== $notice->mailbox_key || ($row['date'] >= $today && ! $source['fresh'])) {
                    $flags[] = 'source_unavailable';
                }
                $group = array_intersect($flags, ['changed', 'removed']) ? 'conflicting' : self::GROUPS[$status];
                $reviewer = self::reviewer($user, $id);
                $entries[] = [
                    'notice_id' => $notice->id, 'kind' => $notice->kind, 'dates' => self::display($notice),
                    'label' => CalendarHistory::LABELS[$notice->kind] ?? $notice->kind,
                    'status' => $status, 'status_label' => self::statusLabel($status, $flags), 'group' => $group, 'flags' => $flags,
                    'clarification' => $notice->clarification_at === null || ! $reviewer ? null
                        : ['note' => $notice->clarification_note, 'open' => self::clarificationOpen($notice)],
                    'officer_note' => $reviewer ? $notice->officer_note : null,
                    'can_clarify' => $reviewer && ! self::clarificationOpen($notice) && in_array($group, ['unresolved', 'explained', 'conflicting'], true),
                    'can_acknowledge' => $reviewer && (bool) array_intersect($flags, ['changed', 'removed']),
                ];
            }
            if ($filter && ! in_array($filter, array_column($entries, 'group'), true)) {
                continue;
            }
            $row['reconciliation'] = $entries;
            $result[] = $row;
        }

        return $result;
    }

    /** Exports: status and notice dates only. Never notes. */
    public static function text(array $row): string
    {
        return implode(' | ', array_map(fn ($e) => $e['status_label'].' ('.$e['label'].' '.$e['dates'].')', $row['reconciliation'] ?? []));
    }

    private static function own(User $user, int $noticeId): object
    {
        abort_unless($user->employee_id, 403);
        $notice = DB::table('outlook_notices')->where('id', $noticeId)->where('employee_id', (string) $user->employee_id)->lockForUpdate()->first();
        abort_unless($notice && $notice->mailbox_key === (app(CalendarPilot::class)
            ->reportSource((string) $notice->employee_id, now(config('attendance.timezone')))['identity'] ?? null), 404);

        return $notice;
    }

    /** One clarification: record the outcome and tell the reviewer who asked (no notes in the message). */
    private static function resolve(object $notice, User $user, string $outcome): void
    {
        if (! self::clarificationOpen($notice)) {
            return;
        }
        DB::table('outlook_notices')->where('id', $notice->id)->update([
            'clarification_resolved_at' => now('UTC')->toDateTimeString(), 'clarification_outcome' => $outcome,
        ]);
        Audit::record(Audit::actorFor($user), 'outlook.clarification_resolved', 'employee:'.$notice->employee_id,
            ['notice' => $notice->id, 'outcome' => $outcome]);
        $asker = (int) $notice->clarification_by;
        DB::afterCommit(fn () => app(Notifier::class)->safely(fn (Notifier $n) => $n->send(
            User::where('id', $asker)->where('active', true)->get(), 'outlook.clarification_resolved',
            'Outlook absence explained by '.$user->display_name,
            (CalendarHistory::LABELS[$notice->kind] ?? 'Outlook notice').' · '.self::display($notice).' · '.[
                'linked' => 'linked to a request', 'requested' => 'request submitted', 'explained' => 'not leave or duty',
            ][$outcome], '/reports')));
    }

    /** Called inside the submission transaction, after the request is created. */
    public static function linkSubmitted(User $user, int $noticeId, LeaveRequest $request): void
    {
        $notice = self::own($user, $noticeId);
        self::insertLink($notice, $request, $user);
        self::resolve($notice, $user, 'requested');
    }

    /** The request dates must touch the notice. Officers may correct dates, not choose others. */
    public static function overlaps(object $notice, string $from, string $to): bool
    {
        [$first, $last] = self::dates($notice);

        return $from <= $last && $to >= $first;
    }

    /** Would these dates still touch every notice the request is linked to? */
    public static function linkedOverlap(int $requestId, string $from, string $to): bool
    {
        $pilot = app(CalendarPilot::class);
        if (! $pilot->enabled()) {
            return true;
        }

        return DB::table('outlook_notices')->whereIn('id', DB::table('outlook_notice_links')->where('leave_request_id', $requestId)->select('notice_id'))
            ->get()->every(function ($notice) use ($pilot, $from, $to) {
                $source = $pilot->reportSource((string) $notice->employee_id, now(config('attendance.timezone')));

                return ($source['identity'] ?? null) !== $notice->mailbox_key || self::overlaps($notice, $from, $to);
            });
    }

    public static function ownNotice(User $user, int $noticeId): object
    {
        return self::own($user, $noticeId);
    }

    private static function insertLink(object $notice, LeaveRequest $request, User $user): void
    {
        abort_unless((string) $request->employee_id === (string) $notice->employee_id
            && self::overlaps($notice, $request->start_date->toDateString(), $request->end_date->toDateString()), 422);
        abort_if(DB::table('outlook_notice_links')->where('notice_id', $notice->id)->where('leave_request_id', $request->id)->exists(), 409);
        DB::table('outlook_notice_links')->insert(['notice_id' => $notice->id, 'leave_request_id' => $request->id,
            'linked_by' => $user->id, 'linked_at' => now('UTC')->toDateTimeString()]);
        Audit::record(Audit::actorFor($user), 'outlook.linked', 'leave-request:'.$request->id, ['notice' => $notice->id]);
    }

    public static function link(User $user, int $noticeId, int $requestId): void
    {
        DB::transaction(function () use ($user, $noticeId, $requestId) {
            $notice = self::own($user, $noticeId);
            $request = LeaveRequest::where('id', $requestId)->where('employee_id', (string) $user->employee_id)->first();
            abort_unless($request, 404);
            abort_unless($request->isPending() || $request->status === 'approved', 409);
            self::insertLink($notice, $request, $user);
            self::resolve($notice, $user, 'linked');
        });
    }

    /** The officer's own answer: not leave or duty (with a reason), or undo it. */
    public static function classify(User $user, int $noticeId, ?string $note): void
    {
        DB::transaction(function () use ($user, $noticeId, $note) {
            $notice = self::own($user, $noticeId);
            abort_if(($note === null) === ($notice->classification === null), 409);
            DB::table('outlook_notices')->where('id', $notice->id)->update([
                'classification' => $note === null ? null : 'neither', 'officer_note' => $note,
                'classified_by' => $user->id, 'classified_at' => now('UTC')->toDateTimeString(),
            ]);
            Audit::record(Audit::actorFor($user), $note === null ? 'outlook.classification_cleared' : 'outlook.classified',
                'employee:'.$notice->employee_id, ['notice' => $notice->id, 'classification' => $note === null ? null : 'neither']);
            if ($note !== null) {
                self::resolve($notice, $user, 'explained');
            }
        });
    }

    /** Hides the notice from the officer's own list only. Reports still show its status. */
    public static function dismiss(User $user, int $noticeId): void
    {
        DB::transaction(function () use ($user, $noticeId) {
            $notice = self::own($user, $noticeId);
            abort_if($notice->dismissed_at !== null || self::clarificationOpen($notice), 409);
            DB::table('outlook_notices')->where('id', $notice->id)->update(['dismissed_at' => now('UTC')->toDateTimeString()]);
            Audit::record(Audit::actorFor($user), 'outlook.dismissed', 'employee:'.$notice->employee_id, ['notice' => $notice->id]);
        });
    }

    private static function forReviewer(User $user, string $employeeId, int $noticeId): object
    {
        abort_unless(self::reviewer($user, $employeeId), 403);
        $notice = DB::table('outlook_notices')->where('id', $noticeId)->where('employee_id', $employeeId)->lockForUpdate()->first();
        abort_unless($notice && $notice->mailbox_key === (app(CalendarPilot::class)
            ->reportSource((string) $notice->employee_id, now(config('attendance.timezone')))['identity'] ?? null), 404);

        return $notice;
    }

    public static function requestClarification(User $user, string $employeeId, int $noticeId, string $note): void
    {
        $notice = DB::transaction(function () use ($user, $employeeId, $noticeId, $note) {
            $notice = self::forReviewer($user, $employeeId, $noticeId);
            abort_if(self::clarificationOpen($notice), 409);
            DB::table('outlook_notices')->where('id', $notice->id)->update([
                'clarification_by' => $user->id, 'clarification_at' => now('UTC')->toDateTimeString(), 'clarification_note' => $note,
                'clarification_resolved_at' => null, 'clarification_outcome' => null, 'dismissed_at' => null,
            ]);
            Audit::record(Audit::actorFor($user), 'outlook.clarification_requested', 'employee:'.$employeeId, ['notice' => $notice->id]);

            return $notice;
        });
        app(Notifier::class)->safely(fn (Notifier $n) => $n->send($n->accountsOf($employeeId, [$user->id]),
            'outlook.clarification', 'Please explain an Outlook absence',
            (CalendarHistory::LABELS[$notice->kind] ?? 'Outlook notice').' · '.self::display($notice).' · Open My leave to apply, link a request or explain.',
            '/my-leave'));
    }

    public static function acknowledgeChange(User $user, string $employeeId, int $noticeId): void
    {
        DB::transaction(function () use ($user, $employeeId, $noticeId) {
            $notice = self::forReviewer($user, $employeeId, $noticeId);
            abort_unless(array_intersect(self::flags($notice), ['changed', 'removed']), 409);
            DB::table('outlook_notices')->where('id', $notice->id)->update([
                'change_reviewed_by' => $user->id, 'change_reviewed_at' => now('UTC')->toDateTimeString(), 'changed_at' => null,
            ]);
            Audit::record(Audit::actorFor($user), 'outlook.change_reviewed', 'employee:'.$employeeId, ['notice' => $notice->id]);
        });
    }
}
