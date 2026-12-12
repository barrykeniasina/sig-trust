<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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

        return $c['driver'] === 'log' || ($c['driver'] === 'graph' && $c['sender'] && $c['tenant_id'] && $c['client_id'] && $c['client_secret']);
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
            $response = Http::withToken($this->token())->acceptJson()->timeout(20)
                ->post($c['graph_url'].'/users/'.rawurlencode($c['sender']).'/sendMail', [
                    'message' => [
                        'subject' => $subject,
                        'body' => ['contentType' => 'HTML', 'content' => $html],
                        'toRecipients' => [['emailAddress' => ['address' => $to]]],
                    ],
                    'saveToSentItems' => false,
                ]);
            if ($response->status() === 401) {
                Cache::forget('mail:graph-token');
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

    private function token(): string
    {
        return Cache::remember('mail:graph-token', 3000, function () {
            $c = config('attendance.mail');
            $response = Http::asForm()->timeout(15)->post($c['authority'].'/'.rawurlencode($c['tenant_id']).'/oauth2/v2.0/token', [
                'client_id' => $c['client_id'],
                'client_secret' => $c['client_secret'],
                'grant_type' => 'client_credentials',
                'scope' => 'https://graph.microsoft.com/.default',
            ]);
            if (! $response->ok() || ! is_string($response->json('access_token'))) {
                throw new \RuntimeException('mail token HTTP '.$response->status().' '.$response->json('error'));
            }

            return $response->json('access_token');
        });
    }
}
