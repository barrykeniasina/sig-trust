<?php

namespace App\Services\Microsoft;

use App\Models\LeaveRecord;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

use function Illuminate\Support\defer;

/**
 * Approved leave in the employee's own Outlook calendar: one all-day event, shown as Out of
 * office (so Outlook and Teams show them as away), private (others see only that they are
 * away), no reminder. Cancelled leave removes the event. Never blocks the leave decision:
 * calls run after the response, failures are recorded on the leave record and retried by
 * `php artisan attendance:outlook-sync`.
 */
class OutlookCalendar
{
    public static function enabled(): bool
    {
        return config('attendance.calendar.driver') === 'graph' && GraphApp::configured();
    }

    /** Sync these leave records soon (after the response; at once on the command line). */
    public static function soon(array $recordIds): void
    {
        if (! $recordIds || ! self::enabled()) {
            return;
        }
        $run = fn () => collect($recordIds)->each(fn ($id) => app(self::class)->sync((int) $id));
        app()->runningInConsole() ? $run() : defer($run);
    }

    /**
     * The person's Microsoft 365 mailbox: their Entra ID object id, else an email address on
     * an allowed domain (account, staff record, username). Null: none known.
     */
    public static function mailboxOf(string $employeeId): ?string
    {
        $users = User::with('employee')->where('employee_id', $employeeId)->where('active', true)->get();
        foreach ($users as $u) {
            if ($u->entra_object_id) {
                return $u->entra_object_id;
            }
        }
        $domains = config('attendance.calendar.domains');
        foreach ($users as $u) {
            foreach ([$u->email, $u->employee?->email, $u->username] as $candidate) {
                if (! is_string($candidate) || ! filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $domain = strtolower(substr(strrchr($candidate, '@'), 1));
                if (! $domains || in_array($domain, $domains, true)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /** Brings Outlook in line with the record: add the event, or remove it if cancelled. */
    public function sync(int $recordId): ?string
    {
        // The deferred call after a decision and the retry command can overlap. One at a time per
        // record, reading the record again once inside, so a retry never adds a second event.
        $lock = Cache::lock('outlook-writer:'.$recordId, 120);
        if (! $lock->get()) {
            return 'locked';
        }
        try {
            return $this->syncLocked($recordId);
        } finally {
            $lock->release();
        }
    }

    private function syncLocked(int $recordId): ?string
    {
        $record = LeaveRecord::with('type')->find($recordId);
        if (! $record) {
            return null;
        }
        try {
            if ($record->cancelled_at) {
                return $this->remove($record);
            }
            if ($record->outlook_status === 'created' && $record->outlook_event_id) {
                return 'created';
            }

            return $this->create($record);
        } catch (\Throwable $e) {
            $this->mark($record, 'failed', mb_substr($e->getMessage(), 0, 300));
            Log::warning('outlook calendar sync failed', ['leave' => $record->id, 'error' => $e->getMessage()]);

            return 'failed';
        }
    }

    private function create(LeaveRecord $record): string
    {
        $mailbox = self::mailboxOf((string) $record->employee_id);
        if (! $mailbox) {
            return $this->mark($record, 'skipped', 'No Microsoft 365 mailbox known for this person.');
        }
        $tz = config('attendance.calendar.time_zone');
        $name = $record->type?->name ?? ucfirst(str_replace('_', ' ', (string) $record->category));
        $response = GraphApp::client()->post('/users/'.rawurlencode($mailbox).'/events', [
            'subject' => $name.' (SIG Workforce)',
            'body' => ['contentType' => 'text', 'content' => 'Approved leave recorded in SIG Workforce ('.($record->approval_reference ?? 'leave '.$record->id).'). '
                .'Changes are made in SIG Workforce; this event follows them.'],
            'start' => ['dateTime' => $record->start_date->toDateString().'T00:00:00', 'timeZone' => $tz],
            'end' => ['dateTime' => $record->end_date->copy()->addDay()->toDateString().'T00:00:00', 'timeZone' => $tz],
            'isAllDay' => true,
            'showAs' => 'oof',
            'sensitivity' => 'private',
            'isReminderOn' => false,
            'responseRequested' => false,
            'categories' => ['SIG Workforce'],
            // Graph ignores a second create with the same transactionId: no duplicate events.
            'transactionId' => 'sigtime-leave-'.$record->id,
        ]);
        if (! $response->successful() || ! $response->json('id')) {
            return $this->mark($record, 'failed', 'Graph HTTP '.$response->status().' '.$response->json('error.code'));
        }
        $record->forceFill(['outlook_mailbox' => $mailbox, 'outlook_event_id' => $response->json('id')]);

        return $this->mark($record, 'created', null);
    }

    /** Deletes only the event this writer created and recorded. Never an officer's own event or reply. */
    private function remove(LeaveRecord $record): string
    {
        if (! $record->outlook_event_id || ! $record->outlook_mailbox || $record->outlook_status === 'removed') {
            return $this->mark($record, $record->outlook_event_id ? 'removed' : ($record->outlook_status ?? 'skipped'), $record->outlook_error);
        }
        $response = GraphApp::client()->delete('/users/'.rawurlencode($record->outlook_mailbox).'/events/'.rawurlencode($record->outlook_event_id));
        if (! $response->successful() && $response->status() !== 404) {
            return $this->mark($record, 'failed', 'Graph HTTP '.$response->status().' '.$response->json('error.code'));
        }

        return $this->mark($record, 'removed', null);
    }

    private function mark(LeaveRecord $record, string $status, ?string $error): string
    {
        $record->forceFill(['outlook_status' => $status, 'outlook_error' => $error, 'outlook_synced_at' => now('UTC')->format('Y-m-d H:i:s.v')])
            ->saveQuietly();

        return $status;
    }
}
