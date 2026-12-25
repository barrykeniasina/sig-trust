<?php

namespace App\Services\Microsoft;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Microsoft Graph as the SIG Workforce app itself (client credentials), for email and Outlook
 * calendars. Uses the attendance.mail app settings (which default to the Entra ID app).
 */
class GraphApp
{
    public const TOKEN_CACHE = 'graph:app-token';

    public static function configured(): bool
    {
        $c = config('attendance.mail');

        return (bool) ($c['tenant_id'] && $c['client_id'] && $c['client_secret']);
    }

    public static function client(): PendingRequest
    {
        return Http::withToken(self::token())->acceptJson()->timeout(20)->baseUrl(config('attendance.mail.graph_url'));
    }

    public static function forgetToken(): void
    {
        Cache::forget(self::TOKEN_CACHE);
    }

    private static function token(): string
    {
        return Cache::remember(self::TOKEN_CACHE, 3000, function () {
            $c = config('attendance.mail');
            $response = Http::asForm()->timeout(15)->post($c['authority'].'/'.rawurlencode($c['tenant_id']).'/oauth2/v2.0/token', [
                'client_id' => $c['client_id'],
                'client_secret' => $c['client_secret'],
                'grant_type' => 'client_credentials',
                'scope' => 'https://graph.microsoft.com/.default',
            ]);
            if (! $response->ok() || ! is_string($response->json('access_token'))) {
                throw new \RuntimeException('Graph token HTTP '.$response->status().' '.$response->json('error'));
            }

            return $response->json('access_token');
        });
    }
}
