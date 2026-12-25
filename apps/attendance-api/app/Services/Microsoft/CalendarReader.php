<?php

namespace App\Services\Microsoft;

use Illuminate\Support\Carbon;
use RuntimeException;

/** Read only. Never request the body, location or attendees. */
final class CalendarReader
{
    public const LOOKBACK = 7;
    public const AHEAD = 90;

    private const FIELDS = 'id,start,end,isAllDay,isCancelled,isOrganizer,responseStatus,showAs,sensitivity,categories';

    private const CATEGORIES = [
        'sig holiday' => 'holiday', 'sig leave' => 'leave', 'sig official duty' => 'duty',
        'sig training' => 'training', 'sig travel' => 'travel', 'sig remote work' => 'remote',
    ];

    private function get(string $path, array $query = []): array
    {
        $client = GraphApp::client()->withoutRedirecting()->timeout(10)
            ->withHeaders(['Prefer' => 'outlook.timezone="'.config('attendance.calendar.time_zone').'"']);
        $response = $query ? $client->get($path, $query) : $client->get($path);
        if ($response->status() === 401) {
            GraphApp::forgetToken();
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Calendar unavailable', $response->status());
        }

        return $response->json();
    }

    /** Complete snapshot only. Never expose a partial page as a cancellation. */
    public function read(string $mailbox, Carbon $now, array $outboundIds): array
    {
        $path = '/users/'.rawurlencode($mailbox).'/calendarView';
        $query = [
            'startDateTime' => $now->copy()->startOfDay()->subDays(self::LOOKBACK)->toIso8601String(),
            'endDateTime' => $now->copy()->startOfDay()->addDays(self::AHEAD + 1)->toIso8601String(),
            '$select' => self::FIELDS, '$top' => 250,
        ];
        $events = [];
        $seen = [];
        do {
            $page = $this->get($path, $query);
            if (! is_array($page['value'] ?? null) || ! array_is_list($page['value'])) {
                throw new RuntimeException('Incomplete calendar');
            }
            foreach ($page['value'] as $event) {
                if (in_array($event['id'] ?? null, $outboundIds, true)) {
                    continue;
                }
                $item = $this->classify($event);
                if ($item) {
                    $events[$item['id']] = $item;
                }
            }
            $path = $page['@odata.nextLink'] ?? null;
            $query = [];
            if ($path !== null) {
                // Only follow Graph pagination under our configured API base.
                if (! str_starts_with($path, config('attendance.mail.graph_url').'/') || isset($seen[$path]) || count($seen) >= 20) {
                    throw new RuntimeException('Invalid calendar page');
                }
                $seen[$path] = true;
            }
        } while ($path !== null);

        return array_values($events);
    }

    /** Read only a finite automatic reply schedule. Never pass reply text to cache or history. */
    public function automaticReply(string $mailbox, Carbon $now): ?array
    {
        $settings = $this->get('/users/'.rawurlencode($mailbox).'/mailboxSettings/automaticRepliesSetting',
            ['$select' => 'status,scheduledStartDateTime,scheduledEndDateTime']);
        if (in_array($settings['status'] ?? null, ['disabled', 'alwaysEnabled'], true)) {
            return null;
        }
        if (($settings['status'] ?? null) !== 'scheduled') {
            throw new RuntimeException('Automatic reply schedule unavailable');
        }
        $start = $this->local($settings['scheduledStartDateTime'] ?? []);
        $end = $this->local($settings['scheduledEndDateTime'] ?? []);
        if ($end->lte($start)) {
            throw new RuntimeException('Invalid automatic reply dates');
        }
        if ($end->lte($now->copy()->startOfDay()->subDays(self::LOOKBACK))
            || $start->gte($now->copy()->startOfDay()->addDays(self::AHEAD + 1))) {
            return null;
        }

        return ['id' => 'automatic-replies', 'kind' => 'automatic_reply', 'all_day' => false,
            'start' => $start->timestamp, 'end' => $end->timestamp, 'share' => false];
    }

    private function local(array $field): Carbon
    {
        $tz = config('attendance.timezone');
        if (empty($field['dateTime']) || empty($field['timeZone'])) {
            throw new RuntimeException('Missing event time');
        }

        $zone = $field['timeZone'] === config('attendance.calendar.time_zone') ? $tz : $field['timeZone'];

        return Carbon::parse($field['dateTime'], $zone)->setTimezone($tz);
    }

    public function classify(array $event): ?array
    {
        $categories = array_map('strtolower', $event['categories'] ?? []);
        $availability = $event['showAs'] ?? '';
        if (($event['isCancelled'] ?? true) || ($event['responseStatus']['response'] ?? '') === 'declined'
            || array_intersect(['sig time', 'sig tams', 'sig workforce'], $categories) || ! in_array($availability, ['busy', 'oof', 'workingElsewhere'], true)) {
            return null;
        }
        $kind = match ($availability) {
            'oof' => 'away', 'workingElsewhere' => 'elsewhere', default => 'busy',
        };
        $normal = ($event['sensitivity'] ?? '') === 'normal';
        $allDay = (bool) $event['isAllDay'];
        if (! $normal) {
            $kind = 'busy';
        } elseif ($event['isOrganizer'] ?? false) {
            foreach (self::CATEGORIES as $tag => $value) {
                if (in_array($tag, $categories, true) && ($allDay || ! in_array($value, ['holiday', 'leave'], true))) {
                    $kind = $value;
                    break;
                }
            }
        }
        $start = $this->local($event['start']);
        $end = $this->local($event['end']);
        if ($end->lte($start) || empty($event['id'])) {
            return null;
        }

        return [
            'id' => $event['id'], 'kind' => $kind, 'all_day' => $allDay,
            'start' => $start->timestamp, 'end' => $end->timestamp,
            'share' => $normal && in_array('sig share activity', $categories, true),
        ];
    }

    /** Only on explicit request. Recheck sharing, sensitivity, time and identity before displaying. */
    public function title(string $mailbox, array $item): ?string
    {
        if (! $item['share']) {
            return null;
        }
        $event = $this->get('/users/'.rawurlencode($mailbox).'/events/'.rawurlencode($item['id']),
            ['$select' => self::FIELDS.',subject']);
        if ($this->classify($event) !== $item || $item['end'] <= now()->timestamp) {
            return null;
        }

        return mb_substr((string) ($event['subject'] ?? ''), 0, 150);
    }
}
