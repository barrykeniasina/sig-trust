<?php

namespace App\Services\Notifications;

use App\Services\Microsoft\GraphApp;
use Illuminate\Support\Facades\Log;

/**
 * Sends email through Microsoft Graph (POST /users/{sender}/sendMail) with the app's own
 * token (client credentials). Microsoft 365 no longer accepts SMTP with a password, so
 * Graph is the supported way. See config attendance.mail.
 */
class GraphMailer
{
    public static function enabled(): bool
    {
        $c = config('attendance.mail');

        return $c['driver'] === 'log' || ($c['driver'] === 'graph' && $c['sender'] && GraphApp::configured());
    }

    /** True when sent (or written to the log in "log" mode). Never throws. */
    public function send(string $to, string $subject, string $text, string $html): bool
    {
        $c = config('attendance.mail');
        try {
            if ($c['driver'] === 'log') {
                Log::info('email (log mode, not sent)', ['to' => $to, 'subject' => $subject, 'text' => $text]);

                return true;
            }
            $response = GraphApp::client()->post('/users/'.rawurlencode($c['sender']).'/sendMail', [
                    'message' => [
                        'subject' => $subject,
                        'body' => ['contentType' => 'HTML', 'content' => $html],
                        'toRecipients' => [['emailAddress' => ['address' => $to]]],
                    ],
                    'saveToSentItems' => false,
                ]);
            if ($response->status() === 401) {
                GraphApp::forgetToken();
            }
            if ($response->status() !== 202) {
                Log::warning('email not sent', ['status' => $response->status(), 'error' => $response->json('error.code')]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('email not sent', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
