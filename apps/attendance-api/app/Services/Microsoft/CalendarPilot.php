<?php

namespace App\Services\Microsoft;

use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\LeaveRequest;
use App\Services\Attendance\WorkCalendar;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Read-only availability for active, uniquely linked staff. Nothing here writes attendance, leave or Outlook events. */
final class CalendarPilot
{
    private const SETTING = 'outlook.pilot';
    private array $options;

    private ?array $roster = null;

    public function __construct(private readonly CalendarReader $reader, private readonly CalendarRoster $directory)
    {
        $this->reloadSettings();
    }

    private function reloadSettings(): void
    {
        $raw = DB::table('settings')->where('key', self::SETTING)->value('value');
        $this->options = json_decode($raw ?? '{}', true) + ['enabled' => false, 'minutes' => 15, 'generation' => ''];
    }

    public function configure(bool $enabled, int $minutes, string $actor): void
    {
        abort_if($enabled && (! GraphApp::configured() || ! CalendarRoster::tenantMatches()), 422);
        $this->options = ['enabled' => $enabled, 'minutes' => $minutes,
            'generation' => $enabled === $this->options['enabled'] ? $this->options['generation'] : Str::random(20)];
        DB::table('settings')->updateOrInsert(['key' => self::SETTING], [
            'value' => json_encode($this->options), 'updated_by' => $actor, 'updated_at' => now('UTC'),
        ]);
        Audit::record($actor, 'calendar.settings', null, compact('enabled', 'minutes'));
    }

    private function roster(): array
    {
        return $this->roster ??= $this->directory->rows();
    }

    public function ids(): array
    {
        return array_column(array_filter($this->roster(), fn ($row) => $row['mailbox'] !== null), 'employee_id');
    }

    public function enabled(): bool
    {
        return $this->options['enabled'] && GraphApp::configured() && CalendarRoster::tenantMatches();
    }

    private function mailbox(string $id): ?string
    {
        if ($this->roster === null) {
            return $this->directory->mailbox($id);
        }

        return $this->roster[$id]['mailbox'] ?? null;
    }

    private function cache()
    {
        // The local scheduler and web API run in different containers.
        return Cache::store(app()->environment('local') && Cache::getDefaultDriver() === 'file' ? 'outlook' : null);
    }

    private function key(string $id): string
    {
        return 'calendar:'.hash('sha256', $this->options['generation'].'|'.$id);
    }

    /** Estimate the next scheduled shift, including weekends and applicable public holidays. */
    private function expectedReturn(string $id, array $reply): ?string
    {
        $end = Carbon::createFromTimestamp($reply['end'], config('attendance.timezone'));
        $day = $end->copy()->startOfDay();
        if ($reply['start'] >= $day->timestamp) {
            // A same-day reply gives no reliable indication of the next day back.
            return null;
        }
        $employee = Employee::findOrFail($id);
        $calendar = WorkCalendar::for([$id], $day->toDateString(), $day->copy()->addDays(30)->toDateString());
        for ($i = 0; $i <= 30; $i++, $day->addDay()) {
            $date = $day->toDateString();
            if (! $calendar->isWorkDay($employee, $date)) {
                continue;
            }
            $shift = $calendar->scheduleFor($employee, $date);
            if ($day->copy()->setTimeFromTimeString($shift?->start() ?? '00:00')->gte($end)) {
                return $date;
            }
        }

        return null;
    }

    public function sync(string $id, bool $force = false): bool
    {
        if (! $this->enabled() || ! ($mailbox = $this->mailbox($id))) {
            return false;
        }
        // A sequential run can span several minutes. Respect a disable or relink during the run.
        $this->reloadSettings();
        if (! $this->enabled() || ($this->directory->rows($id, $mailbox)[$id]['mailbox'] ?? null) !== $mailbox) {
            return false;
        }
        $key = $this->key($id);
        $lock = $this->cache()->lock($key.':lock', 300);
        if (! $lock->get()) {
            return false;
        }
        try {
            $now = now(config('attendance.timezone'));
            $previous = $this->cache()->get($key, []);
            if (($previous['mailbox'] ?? null) !== $mailbox) {
                $previous = [];
            }
            if (! $force && ($previous['attempt'] ?? 0) + $this->options['minutes'] * 60 - 30 > $now->timestamp) {
                return true;
            }
            $state = ['attempt' => $now->timestamp, 'mailbox' => $mailbox, 'error' => null];
            $own = LeaveRecord::where('employee_id', $id)->whereNotNull('outlook_event_id')->pluck('outlook_event_id')->all();
            try {
                $state['events'] = $this->reader->read($mailbox, $now, $own);
                // MailboxSettings.Read can be unavailable even when Calendars.Read works.
                try {
                    $reply = $this->reader->automaticReply($mailbox, $now);
                    if ($reply) {
                        $reply['expected_return'] = $this->expectedReturn($id, $reply);
                        $state['events'][] = $reply;
                    }
                } catch (\Throwable $e) {
                    $state['reply_error'] = $e->getCode() === 403
                        ? 'Automatic replies access denied' : 'Automatic replies unavailable';
                }
                CalendarHistory::capture($id, $mailbox, $now, $state['events'], isset($state['reply_error']));
                OutlookNotices::capture($id, hash('sha256', $mailbox), $now, $state['events'], isset($state['reply_error']));
                $state['success'] = $now->timestamp;
            } catch (\Throwable $e) {
                // Never log an event, Graph response, access token or mailbox address.
                $state['error'] = match ($e->getCode()) {
                    401, 403 => 'Calendar access denied', 404 => 'Mailbox unavailable',
                    429 => 'Graph busy, retry next run', default => 'Calendar read failed',
                };
                $state['success'] = $previous['success'] ?? null;
                if (! in_array($e->getCode(), [401, 403, 404], true)) {
                    $state['events'] = $previous['events'] ?? [];
                }
            }
            $this->cache()->put($key, $state, 86400);

            return ! $state['error'];
        } finally {
            $lock->release();
        }
    }

    /** Historical access follows current enrolment and identity, even after a cache restart. */
    public function reportSource(string $id, Carbon $now): ?array
    {
        if (! $this->enabled() || ! ($mailbox = $this->mailbox($id))) {
            return null;
        }
        $state = $this->cache()->get($this->key($id), []);
        if (($state['mailbox'] ?? null) === $mailbox && in_array($state['error'] ?? null, ['Calendar access denied', 'Mailbox unavailable'], true)) {
            return null;
        }
        $fresh = $this->fresh($state, $now) && $state['mailbox'] === $mailbox;

        return ['identity' => hash('sha256', $mailbox), 'fresh' => $fresh, 'reply_error' => isset($state['reply_error']), 'events' => $fresh ? $state['events'] : []];
    }

    private function time(?int $timestamp): ?string
    {
        return $timestamp ? Carbon::createFromTimestamp($timestamp, config('attendance.timezone'))->format('Y-m-d H:i') : null;
    }

    public function status(): array
    {
        $rows = [];
        foreach ($this->roster() as $row) {
            $mailbox = $row['mailbox'];
            unset($row['mailbox']);
            $state = $mailbox ? $this->cache()->get($this->key($row['employee_id']), []) : [];
            if (($state['mailbox'] ?? null) !== $mailbox) {
                $state = [];
            }
            $rows[] = $row + ['attempt' => $this->time($state['attempt'] ?? null),
                'success' => $this->time($state['success'] ?? null), 'error' => $state['error'] ?? null,
                'reply_error' => $state['reply_error'] ?? null];
        }
        usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return ['enabled' => $this->options['enabled'], 'minutes' => $this->options['minutes'],
            'ready' => GraphApp::configured() && CalendarRoster::tenantMatches(), 'staff' => $rows];
    }

    private function fresh(array $state, Carbon $now): bool
    {
        return ! empty($state['success']) && empty($state['error'])
            && $state['success'] + ($this->options['minutes'] + 5) * 60 > $now->timestamp;
    }

    private function token(array $event): string
    {
        return hash('sha256', $event['id'].'|'.$event['start'].'|'.$event['end']);
    }

    /** Only suggest dates that can still be requested. The form validates overlaps again on submit. */
    public function suggestions(string $id, Carbon $now): ?array
    {
        $view = $this->view($id, $now, true);
        if (empty($view['events'])) {
            return $view;
        }
        $ranges = LeaveRecord::current()->where('employee_id', $id)
            ->select('start_date', 'end_date')->where('end_date', '>=', $now->toDateString())
            ->unionAll(LeaveRequest::where('employee_id', $id)->whereIn('status', LeaveRequest::PENDING)
                ->select('start_date', 'end_date')->where('end_date', '>=', $now->toDateString()))
            ->get();
        $view['events'] = array_values(array_filter($view['events'], fn ($event) => ! $ranges->contains(
            fn ($range) => $range->start_date->toDateString() <= substr($event['end'], 0, 10)
                && $range->end_date->toDateString() >= substr($event['start'], 0, 10)
        )));

        return $view;
    }

    /** Caller must first scope employees. Never return Graph identifiers. */
    public function view(string $id, Carbon $now, bool $personal = false, ?string $approved = null): ?array
    {
        if (! $this->enabled() || ! ($mailbox = $this->mailbox($id))) {
            return null;
        }
        $state = $this->cache()->get($this->key($id), []);
        if (($state['mailbox'] ?? null) !== $mailbox) {
            $state = [];
        }
        $fresh = $this->fresh($state, $now);
        $result = ['updated' => $this->time($state['success'] ?? null), 'stale' => ! $fresh, 'reply_unavailable' => $fresh && isset($state['reply_error']), 'events' => []];
        if (! $fresh) {
            return $result;
        }
        foreach ($state['events'] as $event) {
            if ($event['end'] <= $now->timestamp || (! $personal && $event['start'] > $now->timestamp)) {
                continue;
            }
            $kind = $event['kind'];
            if ($personal && (! $event['all_day'] || ! in_array($kind, ['holiday', 'leave', 'away', 'duty', 'training', 'travel', 'remote'], true))) {
                continue;
            }
            if (($approved === 'leave' && in_array($kind, ['holiday', 'leave'], true))
                || ($approved === 'duty' && in_array($kind, ['duty', 'training', 'travel', 'remote'], true))) {
                continue;
            }
            $token = $this->token($event);
            if ($personal && $this->cache()->has($this->key($id).':dismiss:'.$token)) {
                continue;
            }
            $result['events'][] = [
                'key' => $token, 'kind' => $kind, 'all_day' => $event['all_day'],
                'start' => $this->time($event['start']),
                'end' => $this->time($event['end'] - ($event['all_day'] ? 1 : 0)),
                'shared' => ! $personal && $event['share'],
                'expected_return' => $event['expected_return'] ?? null,
                'conflict' => $approved !== null && ! in_array($kind, ['away', 'automatic_reply'], true),
            ];
        }
        usort($result['events'], fn ($a, $b) => strcmp($a['start'], $b['start']));

        return $result;
    }

    public function dismiss(string $id, string $token): void
    {
        $view = $this->view($id, now(config('attendance.timezone')), true);
        abort_unless(in_array($token, array_column($view['events'] ?? [], 'key'), true), 404);
        $this->cache()->put($this->key($id).':dismiss:'.$token, true, 91 * 86400);
    }

    public function title(string $id, string $token): ?string
    {
        $now = now(config('attendance.timezone'));
        $view = $this->view($id, $now);
        $visible = collect($view['events'] ?? [])->firstWhere('key', $token);
        if (! ($visible['shared'] ?? false)) {
            return null;
        }
        $state = $this->cache()->get($this->key($id));
        foreach ($state['events'] ?? [] as $event) {
            if ($this->token($event) === $token && $this->fresh($state, $now) && $state['mailbox'] === $this->mailbox($id)) {
                try {
                    return $this->reader->title($state['mailbox'], $event);
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }
}
