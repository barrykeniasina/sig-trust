<?php

namespace App\Services\Credentials;

use App\Services\Settings\KioskShareFields;
use Illuminate\Support\Facades\Http;

/**
 * Inji Verify (v0.18.2) OpenID4VP integration over the internal Compose network.
 * Inji Verify signs the request object, receives the wallet's direct_post and runs
 * its own credential checks; this service retrieves the result by transaction ID.
 */
class InjiVerifyClient
{
    public function __construct(private readonly KioskShareFields $sharedFields) {}

    /** @return array{request_id: string, transaction_id: string, qr: string} */
    public function createRequest(string $nonce): array
    {
        $clientId = config('attendance.verifier.client_id');
        $vct = config('attendance.issuer.vct');
        $response = $this->http()->post('/vp-request', [
            'clientId' => $clientId,
            'nonce' => $nonce,
            'acceptVPWithoutHolderProof' => false,
            'responseCodeValidationRequired' => false,
            'presentationDefinition' => [
                'id' => 'sig-attendance-employee',
                'name' => 'SIG Workforce',
                'purpose' => 'Record your attendance at this kiosk.',
                'input_descriptors' => [[
                    'id' => 'sig-employee-credential',
                    'name' => 'SIG Employee Credential',
                    'purpose' => 'Employee ID for clock-in and clock-out',
                    'format' => ['vc+sd-jwt' => [
                        'sd-jwt_alg_values' => ['ES256'],
                        'kb-jwt_alg_values' => ['ES256', 'EdDSA'],
                    ]],
                    // The wallet shares exactly these fields, without asking (admin setting).
                    'constraints' => ['fields' => array_merge(
                        [['path' => ['$.vct'], 'filter' => ['type' => 'string', 'pattern' => '^'.self::regexLiteral($vct).'$']]],
                        array_map(fn (string $claim) => ['path' => ['$.'.$claim]], $this->sharedFields->get()),
                    )],
                ]],
            ],
        ]);
        if ($response->status() !== 201 || ! $response->json('requestUri')) {
            throw new \RuntimeException('Verifier request creation failed (HTTP '.$response->status().')');
        }
        $qr = 'openid4vp://authorize?'.http_build_query([
            'client_id' => $clientId,
            'request_uri' => $response->json('requestUri'),
        ], '', '&', PHP_QUERY_RFC3986);

        return [
            'request_id' => (string) $response->json('requestId'),
            'transaction_id' => (string) $response->json('transactionId'),
            'qr' => $qr,
        ];
    }

    /**
     * @return array{state: 'pending'}|array{state: 'wallet_error', code: string}|array{state: 'submitted', status: string, credentials: list<array{vc: string, status: string}>}
     */
    public function result(string $transactionId): array
    {
        $response = $this->http()->get('/vp-result/'.rawurlencode($transactionId));
        if ($response->status() === 404) {
            $code = (string) $response->json('errorCode', '');

            return in_array($code, ['NO_VP_SUBMISSION', 'no_vp_submission'], true)
                ? ['state' => 'pending']
                : ['state' => 'wallet_error', 'code' => $code ?: 'UNKNOWN'];
        }
        if ($response->serverError()) {
            // Verifier trouble is not the officer's fault: keep the session pending.
            throw new \RuntimeException('Verifier error HTTP '.$response->status());
        }
        if (! $response->ok()) {
            // Includes invalid tokens and presentations without holder proof.
            return ['state' => 'wallet_error', 'code' => (string) $response->json('errorCode', 'HTTP_'.$response->status())];
        }
        $credentials = [];
        foreach ((array) $response->json('vcResults', []) as $result) {
            $credentials[] = ['vc' => (string) ($result['vc'] ?? ''), 'status' => (string) ($result['verificationStatus'] ?? '')];
        }

        return ['state' => 'submitted', 'status' => (string) $response->json('vpResultStatus', ''), 'credentials' => $credentials];
    }

    /**
     * Escape only regex metacharacters. Wallets evaluate this pattern with their own
     * engine (often JavaScript with the u flag), where escapes such as \: are errors.
     */
    private static function regexLiteral(string $value): string
    {
        return addcslashes($value, '.*+?^${}()|[]\\/');
    }

    private function http()
    {
        return Http::baseUrl(config('attendance.verifier.internal_url'))
            ->timeout((int) config('attendance.verifier.timeout'))
            ->acceptJson()
            ->asJson();
    }
}
