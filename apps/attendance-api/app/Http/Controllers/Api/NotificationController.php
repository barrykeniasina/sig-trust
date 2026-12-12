<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Services\Notifications\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** The bell: the signed-in user's own notifications only. */
class NotificationController extends Controller
{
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
