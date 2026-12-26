<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Services\Attendance\SummaryPdf;
use App\Support\Modules;
use App\Services\Notifications\Notifier;
use App\Services\Notifications\GraphMailer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Personal notifications and administrator delivery history. */
class NotificationController extends Controller
{
    public function history(Request $request)
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
        $data = $request->validate(['status' => 'nullable|in:sent,pending,failed,preview,logged', 'page' => 'integer|min:1|max:100000']);
        $rows = Notification::join('users', 'users.id', '=', 'notifications.user_id')
            ->whereNotNull('mail_status')
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('mail_status', $status))
            ->orderByDesc('notifications.id')
            ->simplePaginate(30, ['notifications.id', 'kind', 'mail_status', 'mail_to', 'mail_error', 'mail_at', 'users.display_name']);

        return [
            'driver' => config('attendance.mail.driver'),
            'test_to' => config('attendance.mail.test_to'),
            'sender' => config('attendance.mail.sender'),
            'blocked' => config('attendance.mail.driver') === 'graph'
                && GraphMailer::testMode() && ! GraphMailer::destination(null),
            'more' => $rows->hasMorePages(),
            'messages' => $rows->getCollection()->map(fn ($n) => [
                'id' => $n->id, 'event' => $n->kind, 'recipient' => $n->display_name,
                'status' => $n->mail_status, 'destination' => $n->mail_to, 'error' => $n->mail_error,
                'time' => Carbon::parse($n->mail_at, 'UTC')->setTimezone(config('attendance.timezone'))->format('Y-m-d H:i'),
            ]),
        ];
    }

    public function preview(Request $request, int $id)
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
        if ($id === 0) {
            $html = view('notification-email', [
                'title' => 'Annual leave for Example Officer', 'test' => true, 'body' => null,
                'logo' => SummaryPdf::logo(), 'url' => config('attendance.mail.portal_url').'/leave',
                'details' => ['Request' => 'Annual leave #1234', 'Applicant' => 'Example Officer',
                    'Leave dates' => '28 Dec 2026 – 29 Dec 2026', 'Duration' => '2 working days',
                    'Stage' => 'ICTS Management Team recommendation'],
            ])->render();
        } else {
            $notice = Notification::where('mail_status', 'preview')->findOrFail($id);
            $html = str_replace('cid:sig-workforce', SummaryPdf::logo(), decrypt($notice->mail_preview));
        }

        // Only the isolated email document needs inline styles. No scripts, forms or remote resources.
        return response($html)->header('Content-Security-Policy',
            "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
    }

    /** GET /notifications: the newest 30 and the unread count. */
    public function index(Request $request)
    {
        $userId = $request->user()->id;
        $tz = config('attendance.timezone');
        // Housekeeping: drop old read notifications now and then.
        if (random_int(1, 50) === 1) {
            Notification::whereNotNull('read_at')->where('created_at', '<', now('UTC')->subDays(Notifier::KEEP_DAYS)->format('Y-m-d H:i:s.v'))->delete();
        }

        return [
            'unread' => Notification::where('user_id', $userId)->whereNull('read_at')->count(),
            'notifications' => Notification::where('user_id', $userId)->orderByDesc('created_at')->orderByDesc('id')->limit(30)->get()
                ->map(fn (Notification $n) => [
                    'id' => $n->id, 'kind' => $n->kind, 'title' => $n->title, 'body' => $n->body, 'link' => $n->link,
                    'count' => $n->count, 'read' => $n->read_at !== null,
                    'created_at' => Carbon::parse($n->created_at)->setTimezone($tz)->format('Y-m-d H:i'),
                ]),
        ];
    }

    /** POST /notifications/{id}/read */
    public function read(Request $request, int $id)
    {
        $updated = Notification::where('user_id', $request->user()->id)->whereKey($id)->whereNull('read_at')
            ->update(['read_at' => now('UTC')->format('Y-m-d H:i:s.v')]);

        return ['read' => $updated];
    }

    /** POST /notifications/read-all */
    public function readAll(Request $request)
    {
        $updated = Notification::where('user_id', $request->user()->id)->whereNull('read_at')
            ->update(['read_at' => now('UTC')->format('Y-m-d H:i:s.v')]);

        return ['read' => $updated];
    }
}
