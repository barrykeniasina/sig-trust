<?php

namespace App\Services\Notifications;

use App\Models\User;
use App\Services\Attendance\SummaryPdf;
use App\Services\Organisation\OrgStructure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class NoticeMail
{
    public function __construct(private OrgStructure $org) {}

    public function unitsFor(User $user): array
    {
        $unit = $user->employee_id ? $user->employee?->department_id : $user->department_id;
        return collect($this->org->chain($unit))->where('active', true)->pluck('id')->all();
    }

    private function mode(): string
    {
        return match (config('attendance.mail.driver')) {
            'preview' => app()->environment('local', 'testing') ? 'preview' : 'off',
            'log' => 'logged',
            'graph' => ! GraphMailer::enabled() ? 'off' : (GraphMailer::testMode()
                ? (GraphMailer::destination(null) ? 'test' : 'off') : 'live'),
            default => 'off',
        };
    }

    private function key(string $mail): string
    {
        return hash_hmac('sha256', strtolower($mail), config('app.key'));
    }

    private function readers()
    {
        $roles = DB::table('roles')->join('role_permissions as p', 'roles.id', '=', 'p.role_id')
            ->whereNull('roles.deleted_at')->where('p.module', 'notice_board')->where('p.can_read', true)
            ->select('roles.code');
        return User::where('active', true)->whereIn('role', $roles);
    }

    // Store a fingerprint instead of a second copy of each email address.
    public function plan(object $notice): array
    {
        $mode = $this->mode();
        $addresses = [];
        $missing = 0;
        $accounts = $this->readers()->select(['id', 'username', 'email', 'department_id', 'employee_id'])
            ->with('employee:employee_id,email,department_id');
        foreach ($accounts->lazyById(500) as $user) {
            if ($notice->unit_id && ! in_array($notice->unit_id, $this->unitsFor($user))) {
                continue;
            }
            $address = Notifier::addressOf($user);
            if ($address) {
                $addresses[$this->key($address)] ??= $user->id;
            } else {
                $missing++;
            }
        }
        $count = count($addresses);
        if ($mode !== 'live') {
            // One copy only, even for a whole-of-government test.
            $addresses = [$this->key(GraphMailer::destination(null) ?? $mode) => null];
        }
        $token = $this->key(json_encode([$notice->id, $notice->revision, $mode, $addresses, $count, $missing]));
        return compact('mode', 'count', 'missing', 'token', 'addresses');
    }

    public function queue(object $notice, string $token, bool $pdf): void
    {
        $plan = $this->plan($notice);
        abort_unless(hash_equals($plan['token'], $token), 409);
        abort_if($plan['mode'] === 'off' || ! $plan['addresses'] || ($pdf && $notice->kind !== 'circular'), 422);
        foreach (array_chunk($plan['addresses'], 200, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $key => $id) {
                $rows[] = ['notice_id' => $notice->id, 'user_id' => $id, 'destination_key' => $key,
                    'mode' => $plan['mode'], 'attach_pdf' => $pdf, 'updated_at' => now('UTC')];
            }
            DB::table('notice_deliveries')->insert($rows);
        }
    }

    public function pdf(object $notice): string
    {
        return SummaryPdf::pdf(view('workforce-circular', ['notice' => $notice, 'logo' => SummaryPdf::logo(),
            'audience' => $notice->unit_id ? $this->org->path($notice->unit_id) : 'All SIG Workforce users'])->render());
    }

    public function html(object $notice, bool $preview = false): string
    {
        return view('notification-email', [
            'title' => $notice->title, 'body' => $notice->body,
            'details' => array_filter(['Reference' => $notice->reference, 'Effective' => $notice->starts_on]),
            'url' => config('attendance.mail.portal_url').'/announcements?notice='.$notice->id,
            'button' => $notice->kind === 'circular' ? 'Open circular' : 'Open announcement',
            'logo' => $preview ? SummaryPdf::logo() : null, 'test' => $this->mode() !== 'live',
        ])->render();
    }

    public function deliver(): void
    {
        $today = now(config('attendance.timezone'))->toDateString();
        $jobs = DB::table('notice_deliveries as d')->join('workforce_notices as n', 'd.notice_id', '=', 'n.id')
            ->where('d.status', 'pending')->where('n.starts_on', '<=', $today)
            ->orderBy('d.id')->limit(25)->get(['d.*']);
        $pdfs = [];
        foreach ($jobs as $job) {
            $row = DB::table('notice_deliveries')->where('id', $job->id);
            if (! (clone $row)->where('status', 'pending')->update(['status' => 'sending',
                'attempts' => DB::raw('attempts + 1'), 'updated_at' => now('UTC')])) {
                continue;
            }
            $status = 'failed';
            try {
                $n = DB::table('workforce_notices')->find($job->notice_id);
                if ($n->status !== 'published' || ($n->ends_on && $n->ends_on < $today)
                    || ($n->unit_id && ! $this->org->units()->get($n->unit_id)?->active)) {
                    $status = 'cancelled';
                } elseif ($job->mode === $this->mode()) {
                    $user = $job->user_id ? $this->readers()->with('employee')->find($job->user_id) : null;
                    $to = GraphMailer::destination(Notifier::addressOf($user)) ?? $job->mode;
                    if (($job->user_id && (! $user?->active || ($n->unit_id && ! in_array($n->unit_id, $this->unitsFor($user)))))
                        || $this->key($to) !== $job->destination_key) {
                        $status = 'cancelled';
                    } else {
                        $html = $this->html($n);
                        $pdf = $job->attach_pdf ? ($pdfs[$n->id] ??= $this->pdf($n)) : null;
                        if (in_array($job->mode, ['preview', 'logged'], true)) {
                            $status = $job->mode;
                        } elseif (app(GraphMailer::class)->send($to, $n->title, $n->body, $html, $pdf)) {
                            $status = 'sent';
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Notice delivery failed', ['delivery' => $job->id, 'exception' => $e::class]);
            }
            $row->update(['status' => $status, 'updated_at' => now('UTC')]);
        }
    }
}
