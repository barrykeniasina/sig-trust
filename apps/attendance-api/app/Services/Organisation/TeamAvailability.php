<?php

namespace App\Services\Organisation;

use App\Models\User;
use App\Services\Microsoft\CalendarPilot;
use App\Services\Microsoft\CalendarReader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Project only the fresh, already classified calendar cache for this page of the supervisor's own team. */
final class TeamAvailability
{
    public function __construct(private readonly CalendarPilot $calendar) {}

    public function outlook(User $user, Collection $page, Carbon $month, Carbon $now): ?array
    {
        if (! in_array('update', $user->roleGrants()['leave_approval'] ?? [], true) || ! $this->calendar->enabled()) {
            return null;
        }

        $from = $month->copy()->startOfMonth()->max($now->copy()->startOfDay());
        $until = $month->copy()->startOfMonth()->addMonth()->min($now->copy()->startOfDay()->addDays(CalendarReader::AHEAD + 1));
        $result = [];
        if ($from->gte($until) || $page->isEmpty()) {
            return $result;
        }

        $eligible = array_fill_keys($this->calendar->ids(), true);
        foreach ($page as $person) {
            $id = $person['employee_id'];
            if (! isset($eligible[$id])) {
                continue;
            }
            $source = $this->calendar->reportSource($id, $now);
            if (empty($source['fresh'])) {
                continue;
            }
            $days = [];
            foreach ($source['events'] as $event) {
                if ($event['end'] <= $from->timestamp || $event['start'] >= $until->timestamp) {
                    continue;
                }
                $kind = match ($event['kind']) {
                    'training' => 'training',
                    'duty', 'travel' => 'duty',
                    'remote' => 'remote',
                    'elsewhere' => 'elsewhere',
                    'automatic_reply', 'away', 'holiday', 'leave' => 'away',
                    default => 'busy',
                };
                $start = Carbon::createFromTimestamp($event['start'], $now->timezone);
                $end = Carbon::createFromTimestamp($event['end'], $now->timezone);
                for ($date = $start->copy()->startOfDay()->max($from)->copy(); $date->lt($end) && $date->lt($until); $date->addDay()) {
                    $next = $date->copy()->addDay();
                    $days[$date->toDateString()][] = [
                        'kind' => $kind,
                        'from' => $start->gt($date) ? $start->format('H:i') : '00:00',
                        'to' => $end->lt($next) ? $end->format('H:i') : '24:00',
                        'current' => $date->isSameDay($now) && $start->lte($now) && $end->gt($now),
                        'return' => $event['kind'] === 'automatic_reply' ? ($event['expected_return'] ?? null) : null,
                    ];
                }
            }
            foreach ($days as $date => $entries) {
                $days[$date] = collect($entries)->sortBy('from')->values()->all();
            }
            $result[$id] = ['days' => (object) $days, 'partial' => $source['reply_error']];
        }

        return $result;
    }
}
