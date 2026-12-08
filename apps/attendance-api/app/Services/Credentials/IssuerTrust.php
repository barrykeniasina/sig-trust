<?php

namespace App\Services\Credentials;

use App\Support\Jose;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Trust anchor for SIG employee credentials: the P-256 keys published in the
 * configured issuer's DID document. Inji Verify accepts any certificate embedded in
 * an SD-JWT (x5c), so the attendance service pins the signing key itself.
 */
class IssuerTrust
{
    /** @return list<string> compressed P-256 keys (binary) */
    public function trustedKeys(): array
    {
        return Cache::remember('sig:issuer-trusted-keys', 600, function () {
            $did = config('attendance.issuer.did');
            $response = Http::timeout(5)->acceptJson()->get(config('attendance.issuer.did_document_url'));
            if (! $response->ok() || $response->json('id') !== $did) {
                throw new VerificationFailure('ISSUER_TRUST_UNAVAILABLE', 'Issuer DID document could not be loaded or does not match the configured DID.');
            }
            $assertion = (array) $response->json('assertionMethod', []);
            $keys = [];
            foreach ((array) $response->json('verificationMethod', []) as $method) {
                $id = $method['id'] ?? '';
                // Only keys the DID authorises for assertions (credential signing).
                if (! in_array($id, $assertion, true) && ! in_array(explode('#', $id)[0], $assertion, true)) {
                    continue;
                }
                $key = null;
                if (isset($method['publicKeyMultibase'])) {
                    $key = Jose::compressedP256FromMultibase($method['publicKeyMultibase']);
                } elseif (isset($method['publicKeyJwk'])) {
                    try {
                        $key = Jose::compressedP256(Jose::keyFromJwk($method['publicKeyJwk']));
                    } catch (\InvalidArgumentException) {
                        $key = null;
                    }
                }
                if ($key !== null) {
                    $keys[] = $key;
                }
            }
            if ($keys === []) {
                throw new VerificationFailure('ISSUER_TRUST_UNAVAILABLE', 'Issuer DID document has no P-256 assertion key.');
            }

            return $keys;
        });
    }

    public function isTrusted(\OpenSSLAsymmetricKey $key): bool
    {
        $compressed = Jose::compressedP256($key);
        foreach ($this->trustedKeys() as $trusted) {
            if (hash_equals($trusted, $compressed)) {
                return true;
            }
        }

        return false;
    }
}
