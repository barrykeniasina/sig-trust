<?php

namespace App\Support;

/**
 * Minimal ES256 / P-256 helpers for SD-JWT verification. Only what the attendance
 * policy needs: no algorithm negotiation (ES256 is pinned by the caller).
 */
final class Jose
{
    // DER SubjectPublicKeyInfo prefix for an uncompressed P-256 public key.
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function b64urlDecode(string $value): string
    {
        if (! preg_match('/^[A-Za-z0-9_-]*$/', $value)) {
            throw new \InvalidArgumentException('invalid base64url');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('invalid base64url');
        }

        return $decoded;
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return array{0: array, 1: array, 2: string, 3: string} header, payload, signing input, raw signature */
    public static function parse(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('malformed JWT');
        }
        $header = json_decode(self::b64urlDecode($parts[0]), true, 32, JSON_THROW_ON_ERROR);
        $payload = json_decode(self::b64urlDecode($parts[1]), true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($header) || ! is_array($payload)) {
            throw new \InvalidArgumentException('malformed JWT');
        }

        return [$header, $payload, $parts[0].'.'.$parts[1], self::b64urlDecode($parts[2])];
    }

    /** Verify a raw (r||s) ES256 signature with an OpenSSL public key. */
    public static function verifyEs256(string $signingInput, string $rawSignature, \OpenSSLAsymmetricKey $key): bool
    {
        if (strlen($rawSignature) !== 64) {
            return false;
        }
        $der = self::derSignature(substr($rawSignature, 0, 32), substr($rawSignature, 32));

        return openssl_verify($signingInput, $der, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** P-256 public key from a JWK (kty EC, crv P-256). */
    public static function keyFromJwk(array $jwk): \OpenSSLAsymmetricKey
    {
        if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-256' || isset($jwk['d'])) {
            throw new \InvalidArgumentException('holder key must be a public P-256 JWK');
        }
        $x = self::b64urlDecode((string) ($jwk['x'] ?? ''));
        $y = self::b64urlDecode((string) ($jwk['y'] ?? ''));
        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new \InvalidArgumentException('invalid P-256 coordinates');
        }
        $der = hex2bin(self::P256_SPKI_PREFIX)."\x04".$x.$y;
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \InvalidArgumentException('point is not on the P-256 curve');
        }

        return $key;
    }

    /**
     * Verify a holder signature with a public JWK. Supported pairs: ES256 with an EC P-256
     * key, EdDSA with an OKP Ed25519 key (Inji Wallet's default holder key). The algorithm
     * must match the key type; anything else is refused.
     */
    public static function verifyWithJwk(string $alg, string $signingInput, string $signature, array $jwk): bool
    {
        if (isset($jwk['d'])) {
            throw new \InvalidArgumentException('holder key must be public');
        }
        if ($alg === 'ES256') {
            return self::verifyEs256($signingInput, $signature, self::keyFromJwk($jwk));
        }
        if ($alg === 'EdDSA') {
            if (($jwk['kty'] ?? null) !== 'OKP' || ($jwk['crv'] ?? null) !== 'Ed25519') {
                throw new \InvalidArgumentException('EdDSA needs an OKP Ed25519 key');
            }
            $x = self::b64urlDecode((string) ($jwk['x'] ?? ''));
            if (strlen($x) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
                return false;
            }

            return sodium_crypto_sign_verify_detached($signature, $signingInput, $x);
        }
        throw new \InvalidArgumentException('unsupported holder signature algorithm');
    }

    /** Holder JWK from a did:jwk identifier. */
    public static function jwkFromDidJwk(string $did): array
    {
        $did = explode('#', $did, 2)[0];
        if (! str_starts_with($did, 'did:jwk:')) {
            throw new \InvalidArgumentException('unsupported holder DID method');
        }
        // Inji Certify writes did:jwk with base64 padding ("=="); did:jwk itself is unpadded.
        $jwk = json_decode(self::b64urlDecode(rtrim(substr($did, 8), '=')), true, 8, JSON_THROW_ON_ERROR);

        return is_array($jwk) ? $jwk : throw new \InvalidArgumentException('invalid did:jwk');
    }

    /** Compressed SEC1 encoding (33 bytes) of a P-256 OpenSSL public key. */
    public static function compressedP256(\OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? null) !== 'prime256v1') {
            throw new \InvalidArgumentException('not a P-256 key');
        }
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        return (ord($y[31]) & 1 ? "\x03" : "\x02").$x;
    }

    /**
     * Compressed P-256 key from a multibase (base58btc, "z") multikey with the
     * p256-pub multicodec prefix 0x1200 (varint 0x80 0x24).
     */
    public static function compressedP256FromMultibase(string $multibase): ?string
    {
        if (! str_starts_with($multibase, 'z')) {
            return null;
        }
        $bytes = self::base58Decode(substr($multibase, 1));
        if ($bytes === null || strlen($bytes) !== 35 || substr($bytes, 0, 2) !== "\x80\x24") {
            return null;
        }

        return substr($bytes, 2);
    }

    private static function base58Decode(string $input): ?string
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $bytes = [0];
        foreach (str_split($input) as $char) {
            $carry = strpos($alphabet, $char);
            if ($carry === false) {
                return null;
            }
            for ($i = 0; $i < count($bytes); $i++) {
                $carry += $bytes[$i] * 58;
                $bytes[$i] = $carry & 0xFF;
                $carry >>= 8;
            }
            while ($carry > 0) {
                $bytes[] = $carry & 0xFF;
                $carry >>= 8;
            }
        }
        $leading = strspn($input, '1');
        $result = str_repeat("\0", $leading);
        $body = array_reverse($bytes);
        // Drop the zero produced by the initial accumulator when the input is non-empty.
        while (count($body) > 1 && $body[0] === 0) {
            array_shift($body);
        }

        return $result.($input === str_repeat('1', $leading) ? '' : implode('', array_map('chr', $body)));
    }

    private static function derSignature(string $r, string $s): string
    {
        $encode = function (string $int): string {
            $int = ltrim($int, "\0");
            if ($int === '' || ord($int[0]) & 0x80) {
                $int = "\0".$int;
            }

            return "\x02".chr(strlen($int)).$int;
        };
        $sequence = $encode($r).$encode($s);

        return "\x30".chr(strlen($sequence)).$sequence;
    }
}
