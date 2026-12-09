<?php

namespace App\Services\Credentials;

use App\Support\Jose;

/**
 * Independent verification of an SD-JWT VC presentation (issuer JWT, disclosures,
 * key-binding JWT) against the attendance policy. This runs in addition to Inji
 * Verify's result because, in the pinned release, Inji Verify does not bind SD-JWT
 * presentations to the request nonce/audience and does not pin the issuer key.
 */
class SdJwtPresentationVerifier
{
    public function __construct(private readonly IssuerTrust $trust) {}

    /**
     * @return array{employee_id: string, claims: array<string, mixed>, credential_ref: string, expires_at: ?int}
     *
     * @throws VerificationFailure
     */
    public function verify(string $presentation, string $expectedNonceHash, string $expectedAudience, ?int $now = null): array
    {
        $now ??= time();
        $skew = (int) config('attendance.clock_skew');

        // <issuer-jwt>~<disclosure>~...~<kb-jwt>; with no disclosures it is <issuer-jwt>~<kb-jwt>.
        $parts = explode('~', trim($presentation));
        if (count($parts) < 2) {
            throw new VerificationFailure('PRESENTATION_MALFORMED', 'Expected issuer JWT, disclosures and key-binding JWT.');
        }
        $issuerJwt = array_shift($parts);
        $kbJwt = array_pop($parts);
        if ($kbJwt === '') {
            throw new VerificationFailure('HOLDER_BINDING_MISSING', 'Presentation has no key-binding JWT.');
        }
        $disclosures = $parts;

        // --- Issuer-signed JWT -------------------------------------------------------
        try {
            [$header, $payload, $signingInput, $signature] = Jose::parse($issuerJwt);
        } catch (\Throwable) {
            throw new VerificationFailure('PRESENTATION_MALFORMED', 'Issuer JWT cannot be parsed.');
        }
        if (($header['alg'] ?? null) !== 'ES256' || ! in_array($header['typ'] ?? null, ['vc+sd-jwt', 'dc+sd-jwt'], true)) {
            throw new VerificationFailure('CREDENTIAL_FORMAT_UNSUPPORTED', 'Issuer JWT must be ES256 vc+sd-jwt.');
        }
        $issuerKey = $this->issuerKey($header);
        if (! $this->trust->isTrusted($issuerKey)) {
            throw new VerificationFailure('ISSUER_UNTRUSTED', 'Signing key is not an assertion key of the SIG issuer DID.');
        }
        if (! Jose::verifyEs256($signingInput, $signature, $issuerKey)) {
            throw new VerificationFailure('SIGNATURE_INVALID', 'Issuer signature does not verify.');
        }
        if (($payload['iss'] ?? null) !== config('attendance.issuer.url')) {
            throw new VerificationFailure('ISSUER_UNTRUSTED', 'Unexpected iss.');
        }
        if (($payload['vct'] ?? null) !== config('attendance.issuer.vct')) {
            throw new VerificationFailure('CREDENTIAL_TYPE_UNEXPECTED', 'Unexpected vct.');
        }
        foreach (['iat', 'nbf'] as $claim) {
            if (isset($payload[$claim]) && (! is_int($payload[$claim]) || $payload[$claim] > $now + $skew)) {
                throw new VerificationFailure('CREDENTIAL_NOT_YET_VALID', "Credential $claim is in the future.");
            }
        }
        if (! isset($payload['exp']) || ! is_int($payload['exp'])) {
            throw new VerificationFailure('CREDENTIAL_EXPIRY_MISSING', 'Credential has no numeric exp.');
        }
        if ($payload['exp'] <= $now - $skew) {
            throw new VerificationFailure('CREDENTIAL_EXPIRED', 'Credential has expired.');
        }
        if (($payload['_sd_alg'] ?? 'sha-256') !== 'sha-256') {
            throw new VerificationFailure('CREDENTIAL_FORMAT_UNSUPPORTED', 'Unsupported _sd_alg.');
        }

        // --- Disclosures -------------------------------------------------------------
        $digests = array_flip(array_filter((array) ($payload['_sd'] ?? []), 'is_string'));
        $claims = [];
        $seen = [];
        foreach ($disclosures as $disclosure) {
            $digest = Jose::b64url(hash('sha256', $disclosure, true));
            if (! isset($digests[$digest]) || isset($seen[$digest])) {
                throw new VerificationFailure('DISCLOSURE_INVALID', 'Disclosure is not bound to the signed credential.');
            }
            $seen[$digest] = true;
            try {
                $decoded = json_decode(Jose::b64urlDecode($disclosure), true, 16, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                throw new VerificationFailure('DISCLOSURE_INVALID', 'Disclosure cannot be decoded.');
            }
            if (! is_array($decoded) || count($decoded) !== 3 || ! is_string($decoded[1])) {
                throw new VerificationFailure('DISCLOSURE_INVALID', 'Only object-property disclosures are expected.');
            }
            if (in_array($decoded[1], ['_sd', '...', 'iss', 'vct', 'cnf', 'exp', 'iat', 'nbf'], true) || array_key_exists($decoded[1], $claims)) {
                throw new VerificationFailure('DISCLOSURE_INVALID', 'Disclosure overrides a reserved or repeated claim.');
            }
            $claims[$decoded[1]] = $decoded[2];
        }
        $employeeId = $claims['employee_id'] ?? null;
        if (! is_string($employeeId) || $employeeId === '' || strlen($employeeId) > 50) {
            throw new VerificationFailure('EMPLOYEE_ID_NOT_DISCLOSED', 'employee_id must be disclosed.');
        }

        // --- Key binding (holder proof) ------------------------------------------------
        $holderJwk = $this->holderJwk((array) ($payload['cnf'] ?? []));
        try {
            [$kbHeader, $kbPayload, $kbSigningInput, $kbSignature] = Jose::parse($kbJwt);
        } catch (\Throwable) {
            throw new VerificationFailure('HOLDER_BINDING_INVALID', 'Key-binding JWT cannot be parsed.');
        }
        // Holder keys: P-256 (ES256) or Ed25519 (EdDSA, Inji Wallet's default).
        // "Ed25519" is the name some MOSIP components use for EdDSA with an Ed25519 key.
        $kbAlg = ($kbHeader['alg'] ?? null) === 'Ed25519' ? 'EdDSA' : ($kbHeader['alg'] ?? null);
        if (($kbHeader['typ'] ?? null) !== 'kb+jwt' || ! in_array($kbAlg, ['ES256', 'EdDSA'], true)) {
            throw new VerificationFailure('HOLDER_BINDING_INVALID', 'Key-binding JWT must be an ES256 or EdDSA kb+jwt.');
        }
        try {
            $validSignature = Jose::verifyWithJwk($kbAlg, $kbSigningInput, $kbSignature, $holderJwk);
        } catch (\InvalidArgumentException) {
            throw new VerificationFailure('HOLDER_BINDING_INVALID', 'Key-binding algorithm does not match the holder key.');
        }
        if (! $validSignature) {
            throw new VerificationFailure('HOLDER_BINDING_INVALID', 'Key-binding signature does not match the credential holder key.');
        }
        $nonce = $kbPayload['nonce'] ?? null;
        // Sessions store only the SHA-256 of their nonce.
        if (! is_string($nonce) || ! hash_equals($expectedNonceHash, hash('sha256', $nonce))) {
            throw new VerificationFailure('NONCE_MISMATCH', 'Presentation was not made for this session (possible replay).');
        }
        $aud = $kbPayload['aud'] ?? null;
        if (! (is_string($aud) && $aud === $expectedAudience) && ! (is_array($aud) && in_array($expectedAudience, $aud, true))) {
            throw new VerificationFailure('AUDIENCE_MISMATCH', 'Presentation was made for another verifier.');
        }
        $kbIat = $kbPayload['iat'] ?? null;
        if (! is_int($kbIat) || $kbIat > $now + $skew || $kbIat < $now - (int) config('attendance.kb_max_age')) {
            throw new VerificationFailure('HOLDER_BINDING_STALE', 'Key-binding JWT is too old or in the future.');
        }
        $sdHashInput = $issuerJwt.'~'.($disclosures ? implode('~', $disclosures).'~' : '');
        $expectedSdHash = Jose::b64url(hash('sha256', $sdHashInput, true));
        if (! is_string($kbPayload['sd_hash'] ?? null) || ! hash_equals($expectedSdHash, $kbPayload['sd_hash'])) {
            throw new VerificationFailure('HOLDER_BINDING_INVALID', 'sd_hash does not match the presented disclosures.');
        }

        return [
            'employee_id' => $employeeId,
            'claims' => $claims,
            // Reference to the credential (digest of the issuer-signed part), not the credential.
            'credential_ref' => hash('sha256', $issuerJwt),
            'expires_at' => $payload['exp'],
        ];
    }

    private function issuerKey(array $header): \OpenSSLAsymmetricKey
    {
        $leaf = $header['x5c'][0] ?? null;
        if (! is_string($leaf)) {
            throw new VerificationFailure('ISSUER_KEY_MISSING', 'Issuer JWT has no x5c certificate.');
        }
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($leaf, 64, "\n")."-----END CERTIFICATE-----\n";
        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new VerificationFailure('ISSUER_KEY_MISSING', 'Issuer certificate cannot be read.');
        }

        return $key;
    }

    /** The holder's public JWK from cnf (jwk, or kid as a did:jwk). Validated when used. */
    private function holderJwk(array $cnf): array
    {
        try {
            if (isset($cnf['jwk']) && is_array($cnf['jwk'])) {
                return $cnf['jwk'];
            }
            if (isset($cnf['kid']) && is_string($cnf['kid'])) {
                return Jose::jwkFromDidJwk($cnf['kid']);
            }
        } catch (\Throwable) {
            throw new VerificationFailure('HOLDER_BINDING_INVALID', 'Credential holder key cannot be read.');
        }
        throw new VerificationFailure('HOLDER_BINDING_MISSING', 'Credential is not holder-bound (no cnf).');
    }
}
