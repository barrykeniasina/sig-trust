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

    public static function testMode(): bool
    {
        return app()->environment('local') || config('attendance.mail.test_to', '') !== '';
    }

    public static function destination(?string $address): ?string
    {
        $test = config('attendance.mail.test_to', '');
        if (self::testMode()) {
            return filter_var($test, FILTER_VALIDATE_EMAIL) ? $test : null;
        }

        return $address;
    }

    /** Graph acceptance is not a receipt from the destination mailbox. */
    public function send(string $to, string $subject, string $text, string $html, ?string $pdf = null): bool
    {
        $c = config('attendance.mail');
        $to = self::destination($to);
        if (! $to || ! self::enabled()) {
            return false;
        }
        if ($c['driver'] === 'log') {
            Log::info('Notification simulated. No email sent.');

            return true;
        }
        try {
            if (! empty($c['test_to'])) {
                $subject = '[TEST] '.$subject;
            }
            $response = GraphApp::client()->post('/users/'.rawurlencode($c['sender']).'/sendMail', [
                    'message' => [
                        'subject' => $subject,
                        'body' => ['contentType' => 'HTML', 'content' => $html],
                        'attachments' => array_merge([[
                            '@odata.type' => '#microsoft.graph.fileAttachment', 'name' => 'sig-workforce.png',
                            'contentType' => 'image/png', 'isInline' => true, 'contentId' => 'sig-workforce',
                            'contentBytes' => base64_encode(file_get_contents(resource_path('branding/sig-time-logo.png'))),
                        ]], $pdf === null ? [] : [[
                            '@odata.type' => '#microsoft.graph.fileAttachment', 'name' => 'workforce-circular.pdf',
                            'contentType' => 'application/pdf', 'contentBytes' => base64_encode($pdf),
                        ]]),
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
            Log::warning('email not sent', ['exception' => $e::class]);

            return false;
        }
    }
}
