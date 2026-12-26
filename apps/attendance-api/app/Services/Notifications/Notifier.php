<?php

namespace App\Services\Notifications;

use App\Models\ActingSupervisor;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use function Illuminate\Support\defer;

/**
 * Bell notifications for approvals and submissions. Approvers are found the same way the
 * workflows decide who may act: the permission (module and action) plus the person being in
 * the approver's scope, stand-ins included. Never the person who acted, never the person the
 * item is about. Notifying never breaks the action itself: errors are logged and skipped.
 * Each new notification is also emailed when email is on (GraphMailer), after the response
 * has been sent; repeats folded into an unread one (count + 1) are not emailed again.
 */
class Notifier
{
    /** Keep notifications this many days. */
    public const KEEP_DAYS = 90;

    /**
     * Users who may act on items about $employeeId: active, holding $module/$action (directly
     * or as a stand-in), with the employee in scope, and passing $extra if given.
     *
     * @return Collection<int, User>
     */
    public function approvers(string $module, string $action, string $employeeId, array $exclude = [], ?callable $extra = null): Collection
    {
        $roles = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->whereNull('roles.deleted_at')->where('role_permissions.module', $module)->where('role_permissions.can_'.$action, true)
            ->pluck('roles.code')->all();
        $today = Carbon::now(config('attendance.timezone'))->toDateString();
        $standIns = in_array($module, ActingSupervisor::MODULES, true)
            ? ActingSupervisor::whereNull('cancelled_at')->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)->pluck('acting_user_id')->all()
            : [];
        if (! $roles && ! $standIns) {
            return collect();
        }

        return User::where('active', true)
            ->where(fn ($q) => $q->whereIn('role', $roles ?: [''])->orWhereIn('id', $standIns ?: [0]))
            ->get()
            ->filter(function (User $u) use ($module, $action, $employeeId, $exclude, $extra) {
                if (in_array((int) $u->id, array_map('intval', $exclude), true) || (string) $u->employee_id === $employeeId) {
                    return false;
                }
                if (! $u->may($module, $action)) {
                    return false;
                }
                $scope = $u->visibleEmployeeIds();
                if ($scope !== null && ! in_array($employeeId, array_map('strval', $scope), true)) {
                    return false;
                }

                return $extra === null || $extra($u);
            })
            ->values();
    }

    /** Active accounts linked to the employee record (the person the item is about). */
    public function accountsOf(string $employeeId, array $exclude = []): Collection
    {
        return User::where('active', true)->where('employee_id', $employeeId)
            ->whereNotIn('id', array_map('intval', $exclude) ?: [0])->get();
    }

    /**
     * Sends one notification to each user. With $group, an unread notification of the same
     * group is updated (count + 1, newest text) instead of adding another.
     *
     * @param  iterable<User|int>  $users
     */
    public function send(iterable $users, string $kind, string $title, ?string $body = null, ?string $link = null, ?string $group = null): int
    {
        $sent = 0;
        $new = [];
        try {
            foreach (collect($users)->map(fn ($u) => (int) ($u instanceof User ? $u->id : $u))->unique() as $userId) {
                $existing = $group ? Notification::where('user_id', $userId)->where('group_key', $group)->whereNull('read_at')->first() : null;
                if ($existing) {
                    $existing->count++;
                    $existing->fill(['title' => mb_substr($title, 0, 200), 'body' => $body ? mb_substr($body, 0, 500) : null, 'link' => $link])->save();
                    // Newest first in the list.
                    Notification::whereKey($existing->id)->update(['created_at' => now('UTC')->format('Y-m-d H:i:s.v')]);
                } else {
                    $new[] = Notification::create(['user_id' => $userId, 'kind' => $kind, 'title' => mb_substr($title, 0, 200),
                        'body' => $body ? mb_substr($body, 0, 500) : null, 'link' => $link, 'group_key' => $group])->id;
                }
                $sent++;
            }
        } catch (\Throwable $e) {
            Log::warning('notification failed', ['kind' => $kind, 'error' => $e->getMessage()]);
        }
        if ($new && config('attendance.mail.driver') !== 'off') {
            $this->safely(function () use ($new) {
                Notification::whereIn('id', $new)->update(['mail_status' => 'pending', 'mail_at' => now('UTC')->format('Y-m-d H:i:s.v')]);
                DB::afterCommit(function () use ($new) {
                    $deliver = fn () => $this->safely(fn () => $this->email($new));
                    app()->runningInConsole() ? $deliver() : defer($deliver)->always();
                });
            });
        }

        return $sent;
    }

    public function email(array $ids): int
    {
        $done = 0;
        foreach (Notification::whereIn('id', $ids)->where('mail_status', 'pending')->get() as $n) {
            $result = ['mail_status' => 'failed', 'mail_error' => 'Could not prepare email'];
            try {
                $driver = config('attendance.mail.driver');
                $user = User::with('employee')->find($n->user_id);
                $to = GraphMailer::destination(self::addressOf($user));
                $html = NotificationEmail::render($n);
                if (! $user?->active) {
                    $result['mail_error'] = 'Inactive account';
                } elseif ($driver === 'preview' && app()->environment('local', 'testing')) {
                    $result = ['mail_status' => 'preview', 'mail_preview' => encrypt($html)];
                } elseif ($driver === 'log') {
                    Log::info('Email simulation', ['notification' => $n->id]);
                    $result = ['mail_status' => 'logged'];
                } elseif (! $to) {
                    $result['mail_error'] = 'Missing or invalid recipient or test mailbox';
                } elseif (! GraphMailer::enabled()) {
                    $result['mail_error'] = 'Check Graph configuration';
                } else {
                    $result['mail_to'] = $to;
                    $result['mail_error'] = 'Graph did not accept this message';
                    if (app(GraphMailer::class)->send($to, $n->title, $n->title, $html)) {
                        $result = ['mail_status' => 'sent', 'mail_to' => $to, 'emailed_at' => now('UTC')->format('Y-m-d H:i:s.v')];
                        $done++;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Notification email failed', ['notification' => $n->id, 'exception' => $e::class]);
            }
            $n->forceFill($result + ['mail_at' => now('UTC')->format('Y-m-d H:i:s.v')])->save();
        }

        return $done;
    }

    public static function addressOf(?User $user): ?string
    {
        foreach ([$user?->email, $user?->employee?->email, $user?->username] as $candidate) {
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Same, but never throws (for use after a workflow's own change has been saved). */
    public function safely(callable $fn): void
    {
        try {
            $fn($this);
        } catch (\Throwable $e) {
            Log::warning('notification failed', ['error' => $e->getMessage()]);
        }
    }

    public static function dates(string $from, string $to): string
    {
        $f = Carbon::parse($from);
        $t = Carbon::parse($to);

        return $from === $to ? $f->format('D j M') : $f->format('j M').' to '.$t->format('j M');
    }
}
