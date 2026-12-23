<?php

namespace App\Services\Credentials;

use App\Models\Employee;
use Illuminate\Support\Facades\Http;

/**
 * Creates single-use SIG Employee Credential offers in Inji Certify (pre-authorized
 * code flow) for employees from any source: registry, Entra ID or self-registration.
 * Only the approved minimal claims are sent, plus the officer's confirmed photo cropped to
 * the face (CredentialPhoto); the transaction code is returned to the
 * caller for display and is never stored or logged.
 */
class CredentialOfferService
{
    public function __construct(private CredentialPhoto $photo) {}

    /** @return array{employee_id: string, full_name: string, organisation: string, division: string, department: string} */
    public function claimsFor(Employee $employee): array
    {
        if (! $employee->isActive()) {
            throw new OfferRefused('EMPLOYEE_INACTIVE');
        }
        $department = $employee->department?->name;
        if (! filled($department)) {
            throw new OfferRefused('CLAIMS_INCOMPLETE');
        }

        return [
            'employee_id' => $employee->employee_id,
            'full_name' => $employee->display_name,
            'organisation' => $employee->organisation ?: config('attendance.credential.default_organisation'),
            'division' => $employee->division ?: $department,
            'department' => $department,
        ];
    }

    /** @return array{offer_uri: string, tx_code: string, expires_in: int} */
    public function create(Employee $employee): array
    {
        $claims = $this->claimsFor($employee);
        // The officer's confirmed photo, cropped to the face, for the card in SIG Identity.
        // Selectively disclosed: kiosks never ask for it (KioskShareFields).
        $face = $this->photo->for($employee);
        if ($face !== null) {
            $claims['face'] = $face;
        }
        $expiresIn = max(60, min(900, config('attendance.credential.offer_ttl')));
        $txCode = sprintf('%06d', random_int(0, 999999));
        try {
            $response = Http::timeout(20)->acceptJson()
                ->post(config('attendance.credential.certify_internal_url').'/pre-authorized-data', [
                    'credential_configuration_id' => config('attendance.credential.config_id'),
                    'claims' => $claims,
                    'expires_in' => $expiresIn,
                    'tx_code' => $txCode,
                ]);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new OfferRefused('ISSUER_UNAVAILABLE');
        }
        $uri = $response->json('credential_offer_uri');
        if (! $response->successful() || $response->json('errors') || ! is_string($uri)) {
            report(new \RuntimeException('Certify offer failed: HTTP '.$response->status().' '.json_encode($response->json('errors'))));
            throw new OfferRefused('ISSUER_UNAVAILABLE');
        }

        return ['offer_uri' => $uri, 'tx_code' => $txCode, 'expires_in' => $expiresIn];
    }
}
