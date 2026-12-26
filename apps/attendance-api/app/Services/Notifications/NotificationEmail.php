<?php

namespace App\Services\Notifications;

use App\Models\LeaveRequest;
use App\Models\Notification;
use Illuminate\Support\Facades\DB;

final class NotificationEmail
{
    public static function render(Notification $notice): string
    {
        $link = $notice->link ?? '/';
        $details = [];
        if (preg_match('~^/(?:my-)?leave\?request=(\d+)$~D', $link, $match)) {
            $leave = LeaveRequest::with(['employee', 'type'])->findOrFail($match[1]);
            $route = DB::table('approval_requests')->where('request_type', 'leave')->where('subject_id', $leave->id)->first();
            $stage = match ($leave->status) {
                'pending_supervisor' => 'Supervisor review',
                'pending_hr' => 'HR review',
                default => ucfirst($leave->status),
            };
            if ($route?->status === 'returned') {
                $stage = 'Returned for changes';
            } elseif ($route?->status === 'in_progress') {
                $stage = DB::table('approval_tasks as t')->join('approval_route_steps as s', 's.id', '=', 't.step_id')
                    ->where('t.request_id', $route->id)->where('t.status', 'open')->value('s.name') ?? $stage;
            }
            $details = [
                'Request' => $leave->type->name.' #'.$leave->id,
                'Applicant' => $leave->employee?->display_name ?? $leave->employee_id,
                'Leave dates' => $leave->start_date->format('j M Y').' – '.$leave->end_date->format('j M Y'),
                'Duration' => $leave->days.' working '.($leave->days == 1 ? 'day' : 'days'),
                'Stage' => $stage,
            ];
        }

        return view('notification-email', [
            'title' => $notice->title, 'body' => $details ? null : $notice->body,
            'details' => $details, 'url' => config('attendance.mail.portal_url').$link,
            'test' => config('attendance.mail.test_to') !== '' || app()->environment('local', 'testing'),
        ])->render();
    }
}
