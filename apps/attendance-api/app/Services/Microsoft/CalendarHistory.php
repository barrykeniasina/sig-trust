<?php

namespace App\Services\Microsoft;

use App\Models\LeaveRecord;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Local calendar days alongside attendance. Never store Outlook subjects, notes or raw event IDs. */
final class CalendarHistory
{
    private const REVIEWABLE = ['holiday', 'leave', 'automatic_reply'];

    public const LABELS = [
        'automatic_reply' => 'Out of office · Outlook automatic replies',
        'holiday' => 'Holiday reported', 'leave' => 'Leave reported', 'away' => 'Out of office',
        'busy' => 'Busy', 'duty' => 'Official duty reported', 'training' => 'Training',
        'travel' => 'Travel', 'remote' => 'Remote work', 'elsewhere' => 'Working elsewhere',
    ];

    public const FILTERS = ['any', 'reported', 'pending', 'confirmed', 'none', 'unavailable'];

    private static function days(array $events, Carbon $from, Carbon $to): array
    {
        $days = [];
        for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
            $days[$d->toDateString()] = [];
        }
        foreach ($events as $event) {
            $start = Carbon::createFromTimestamp($event['start'], $from->timezone);
            // Graph's end is exclusive. Midnight must not create an extra day.
            $last = Carbon::createFromTimestamp($event['end'] - 1, $from->timezone);
            $end = $event['all_day'] ? $last->toDateString() : $last->copy()->addSecond()->format('Y-m-d H:i');
            $key = hash('sha256', implode('|', [$event['id'], $event['kind'], $event['start'], $event['end']]));
            $item = ['key' => $key, 'kind' => $event['kind'],
                'start' => $event['all_day'] ? $start->toDateString() : $start->format('Y-m-d H:i'),
                'end' => $end];
            if (isset($event['expected_return'])) {
                $item['expected_return'] = $event['expected_return'];
            }
            $first = $start->gt($from) ? $start : $from;
            for ($d = $first->copy()->startOfDay(); $d->lte($last) && $d->lte($to); $d->addDay()) {
                $days[$d->toDateString()][$key] = $item;
            }
        }

        return $days;
    }

    /** Replace only the complete Graph lookback. Retain older days and unchanged confirmations. */
    public static function capture(string $id, string $mailbox, Carbon $now, array $events, bool $replyError = false): void
    {
        $days = self::days($events, $now->copy()->subDays(CalendarReader::LOOKBACK), $now);
        $identity = hash('sha256', $mailbox);
        DB::transaction(function () use ($id, $identity, $now, $days, $replyError) {
            $old = DB::table('outlook_report_days')->where('employee_id', $id)
                ->whereBetween('activity_date', [array_key_first($days), array_key_last($days)])
                ->lockForUpdate()->get()->keyBy('activity_date');
            $batch = [];
            foreach ($days as $date => $items) {
                $previous = $old->get($date);
                if ($previous && $previous->mailbox_key === $identity) {
                    $hasReply = in_array('automatic_reply', array_column($items, 'kind'), true);
                    foreach (json_decode($previous->activities, true, flags: JSON_THROW_ON_ERROR) as $entry) {
                        if (isset($items[$entry['key']])) {
                            // Recompute the return estimate when a work schedule changes.
                            $items[$entry['key']] += array_intersect_key($entry, array_flip(['confirmed_at', 'confirmed_by']));
                        } elseif ($entry['kind'] === 'automatic_reply' && ! $hasReply) {
                            // Graph only exposes the current setting. Preserve completed days and
                            // finished schedules when the mailbox owner switches off replies.
                            if ($replyError || $date < $now->toDateString() || $entry['end'] <= $now->format('Y-m-d H:i')) {
                                $items[$entry['key']] = $entry;
                            }
                        }
                    }
                }
                $batch[] = ['employee_id' => $id, 'activity_date' => $date, 'mailbox_key' => $identity,
                    'activities' => json_encode(array_values($items), JSON_THROW_ON_ERROR),
                    'synced_at' => $now->copy()->utc()->toDateTimeString()];
            }
            DB::table('outlook_report_days')->upsert($batch, ['employee_id', 'activity_date'], ['mailbox_key', 'activities', 'synced_at']);
        }, 3);
    }

    /** The report controller has already applied supervisor, unit, site and employee filters. */
    public static function attach(array $rows, CalendarPilot $pilot, User $user, Carbon $from, Carbon $to, ?string $filter): array
    {
        $ids = array_values(array_intersect($pilot->ids(), array_unique(array_column($rows, 'employee_id'))));
        $now = now(config('attendance.timezone'));
        $today = $now->toDateString();
        $history = [];
        $available = [];
        foreach ($ids as $id) {
            $source = $pilot->reportSource($id, $now);
            if (! $source) {
                continue;
            }
            $available[$id] = $source;
            if ($source['fresh'] && $to->toDateString() > $today) {
                $last = $now->copy()->addDays(CalendarReader::AHEAD);
                $future = self::days($source['events'], $now->copy()->addDay(), $last->lt($to) ? $last : $to);
                foreach ($future as $date => $items) {
                    $history[$id][$date] = array_values($items);
                }
            }
        }
        if ($available) {
            $stored = DB::table('outlook_report_days')->whereInList('employee_id', array_keys($available))
                ->whereBetween('activity_date', [$from->toDateString(), $to->toDateString()])->get();
            foreach ($stored as $day) {
                $source = $available[$day->employee_id] ?? null;
                if (! $source || $source['identity'] !== $day->mailbox_key || ($day->activity_date === $today && ! $source['fresh'])) {
                    continue;
                }
                $history[$day->employee_id][$day->activity_date] = json_decode($day->activities, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $id = (string) $row['employee_id'];
            $date = $row['date'];
            $items = $history[$id][$date] ?? null;
            $partial = $date >= $today && ($available[$id]['reply_error'] ?? false);
            if ($partial && $items) {
                $items = array_values(array_filter($items, fn ($item) => $item['kind'] !== 'automatic_reply'));
            }
            $matches = [$items === null ? 'unavailable' : ($items ? 'any' : ($partial ? 'unavailable' : 'none'))];
            $activities = [];
            foreach ($items ?? [] as $item) {
                $kind = $item['kind'];
                $matches[] = $kind;
                $label = self::LABELS[$kind];
                $review = null;
                if ($kind === 'automatic_reply') {
                    $matches[] = 'away';
                } elseif (in_array($kind, ['holiday', 'leave'], true)) {
                    $matches[] = 'reported';
                }
                if (in_array($kind, self::REVIEWABLE, true)) {
                    if ($row['leave'] === null) {
                        $review = isset($item['confirmed_at']) ? 'confirmed' : 'pending';
                        $matches[] = $review;
                        $label .= $review === 'confirmed' ? ' · confirmed' : ' · awaiting confirmation';
                    } else {
                        $label .= ' · approved leave/duty on file';
                    }
                }
                $activities[] = [
                    'key' => $item['key'], 'kind' => $kind, 'label' => $label, 'review' => $review,
                    'dates' => $item['start'].($item['end'] === $item['start'] ? '' : ' – '.$item['end']),
                    'expected_return' => $item['expected_return'] ?? null,
                    'can_review' => $review !== null && $date <= $today && $id !== (string) $user->employee_id,
                ];
            }
            if (! $filter || in_array($filter, $matches, true)) {
                $row['reply_unavailable'] = $partial;
                $row['outlook'] = $items === null ? null : $activities;
                $result[] = $row;
            }
        }

        return $result;
    }

    public static function review(User $user, CalendarPilot $pilot, string $id, string $date, string $key, bool $confirm): void
    {
        abort_unless($user->may('reports', 'read') && $user->may('leave_approval', 'update')
            && $user->coversEmployee($id) && (string) $user->employee_id !== $id, 403);
        $now = now(config('attendance.timezone'));
        $source = $pilot->reportSource($id, $now);
        abort_unless($source && $date <= $now->toDateString() && ($date < $now->toDateString() || $source['fresh']), 409);
        DB::transaction(function () use ($user, $source, $id, $date, $key, $confirm) {
            $query = DB::table('outlook_report_days')->where('employee_id', $id)->where('activity_date', $date)
                ->where('mailbox_key', $source['identity']);
            $day = (clone $query)->lockForUpdate()->first();
            abort_unless($day, 409);
            abort_if(LeaveRecord::current()->where('employee_id', $id)
                ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists(), 409);
            $items = json_decode($day->activities, true, flags: JSON_THROW_ON_ERROR);
            foreach ($items as $i => $item) {
                if ($item['key'] !== $key || ! in_array($item['kind'], self::REVIEWABLE, true)) {
                    continue;
                }
                abort_if($item['kind'] === 'automatic_reply' && $source['reply_error'] && $date === now(config('attendance.timezone'))->toDateString(), 409);
                abort_if(isset($item['confirmed_at']) === $confirm, 409);
                if ($confirm) {
                    $items[$i]['confirmed_at'] = now('UTC')->toDateTimeString();
                    $items[$i]['confirmed_by'] = $user->id;
                } else {
                    unset($items[$i]['confirmed_at'], $items[$i]['confirmed_by']);
                }
                $query->update(['activities' => json_encode($items, JSON_THROW_ON_ERROR)]);
                Audit::record(Audit::actorFor($user), $confirm ? 'calendar.confirmed' : 'calendar.reopened',
                    'employee:'.$id, ['date' => $date, 'kind' => $item['kind'], 'key' => $key]);

                return;
            }
            abort(409);
        });
    }

    public static function text(array $row): string
    {
        if (! isset($row['outlook'])) {
            return 'No calendar history';
        }

        $lines = array_map(fn ($item) => $item['label'].' ('.$item['dates'].')'
            .(isset($item['expected_return']) ? ' · Expected return '.$item['expected_return'] : ''), $row['outlook']);
        if ($row['reply_unavailable'] ?? false) {
            $lines[] = 'Automatic replies unavailable';
        }

        return implode(' | ', $lines) ?: 'No activity';
    }
}
