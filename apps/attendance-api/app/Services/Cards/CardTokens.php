<?php

namespace App\Services\Cards;

use App\Models\Employee;
use App\Models\EmployeeCard;
use App\Support\Jose;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Printed QR cards: signing and checking the token in the QR.
 *
 * The token is a compact JWS signed with Ed25519 (alg EdDSA, typ "sigcard"):
 *   {"v":1,"cid":"<card number>","sub":"<employee number>","iat":<issued>,"exp":<expires>}
 * No name or photo: the QR stays small enough to print, and a lost card reveals little.
 * Kiosks check it offline with the public keys from trustList(); the cancelled-card list
 * covers cards that were replaced, cancelled, or belong to employees who are no longer active.
 * Ed25519 signatures are deterministic, so reprinting a card produces the same QR.
 */
final class CardTokens
{
    public const TYP = 'sigcard';

    /** Card numbers: no 0, 1, I or O, which are easily confused when read aloud or typed. */
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** Allowed difference between this server's clock and the token's issue time. */
    private const CLOCK_SKEW = 300;

    /** Create a card for an employee, replacing their current one. Returns [card, token]. */
    public function issue(Employee $employee, string $actor): array
    {
        return DB::transaction(function () use ($employee, $actor) {
            $key = $this->activeKey();
            $replaced = EmployeeCard::lockForUpdate()->where('employee_id', $employee->employee_id)
                ->where('status', 'active')->get();
            foreach ($replaced as $old) {
                $old->fill(['status' => 'replaced', 'ended_at' => now(), 'ended_by' => $actor,
                    'end_reason' => 'New card printed'])->save();
            }
            // Milliseconds stay in the database (ordering); the token uses whole seconds.
            $issued = Carbon::now('UTC');
            $card = EmployeeCard::create([
                'card_id' => self::newCardId(),
                'employee_id' => $employee->employee_id,
                'kid' => $key->kid,
                'status' => 'active',
                'issued_at' => $issued,
                'expires_at' => $issued->copy()->addDays((int) config('attendance.card.validity_days')),
                'issued_by' => $actor,
            ]);

            return [$card, $this->token($card), $replaced->pluck('card_id')->all()];
        });
    }

    /** The QR content for a card (the same every time). */
    public function token(EmployeeCard $card): string
    {
        $key = DB::table('card_signing_keys')->where('kid', $card->kid)->first();
        if (! $key || $key->secret_key === null) {
            throw new CardRejected('CARD_KEY_RETIRED');
        }
        $header = Jose::b64url(json_encode(['alg' => 'EdDSA', 'typ' => self::TYP, 'kid' => $card->kid]));
        $payload = Jose::b64url(json_encode([
            'v' => 1,
            'cid' => $card->card_id,
            'sub' => $card->employee_id,
            'iat' => $card->issued_at->getTimestamp(),
            'exp' => $card->expires_at->getTimestamp(),
        ], JSON_UNESCAPED_SLASHES));
        $secret = Crypt::decryptString($key->secret_key);
        $signature = sodium_crypto_sign_detached("$header.$payload", $secret);
        sodium_memzero($secret);

        return "$header.$payload.".Jose::b64url($signature);
    }

    /**
     * Check a scanned token against the database (online check).
     *
     * @return array{card: EmployeeCard, employee: Employee}
     *
     * @throws CardRejected
     */
    public function verify(string $token): array
    {
        $claims = $this->verifySignature($token);
        $card = EmployeeCard::with('employee')->find($claims['cid']);
        if (! $card || $card->employee_id !== $claims['sub']) {
            throw new CardRejected('CARD_UNKNOWN');
        }
        if ($card->status !== 'active') {
            throw new CardRejected($card->status === 'replaced' ? 'CARD_REPLACED' : 'CARD_CANCELLED', $card);
        }
        if (! $card->employee?->isActive()) {
            throw new CardRejected('EMPLOYEE_INACTIVE', $card);
        }

        return ['card' => $card, 'employee' => $card->employee];
    }

    /**
     * Signature, format and dates only: what a kiosk can check without the database.
     * $at: the moment the card was shown (a clock-in recorded offline), default now.
     */
    public function verifySignature(string $token, ?int $at = null): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3 || strlen($token) > 1024) {
            throw new CardRejected('CARD_MALFORMED');
        }
        try {
            $header = json_decode(Jose::b64urlDecode($parts[0]), true, 4, JSON_THROW_ON_ERROR);
            $claims = json_decode(Jose::b64urlDecode($parts[1]), true, 4, JSON_THROW_ON_ERROR);
            $signature = Jose::b64urlDecode($parts[2]);
        } catch (\Throwable) {
            throw new CardRejected('CARD_MALFORMED');
        }
        if (! is_array($header) || ($header['alg'] ?? null) !== 'EdDSA' || ($header['typ'] ?? null) !== self::TYP
            || ! is_string($header['kid'] ?? null) || ! is_array($claims) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new CardRejected('CARD_MALFORMED');
        }
        $key = DB::table('card_signing_keys')->where('kid', $header['kid'])->first();
        if (! $key) {
            throw new CardRejected('CARD_UNKNOWN_KEY');
        }
        if (! sodium_crypto_sign_verify_detached($signature, "$parts[0].$parts[1]", Jose::b64urlDecode($key->public_key))) {
            throw new CardRejected('CARD_SIGNATURE_INVALID');
        }
        if (($claims['v'] ?? null) !== 1 || ! is_string($claims['cid'] ?? null) || ! is_string($claims['sub'] ?? null)
            || ! is_int($claims['iat'] ?? null) || ! is_int($claims['exp'] ?? null)) {
            throw new CardRejected('CARD_MALFORMED');
        }
        $now = $at ?? time();
        if ($claims['iat'] > $now + self::CLOCK_SKEW) {
            throw new CardRejected('CARD_NOT_YET_VALID');
        }
        if ($claims['exp'] <= $now) {
            throw new CardRejected('CARD_EXPIRED');
        }

        return $claims;
    }

    /**
     * What a kiosk needs to check cards offline: the public keys (JWK), and the cards that
     * still look valid by signature and date but must be refused.
     */
    public function trustList(): array
    {
        $keys = DB::table('card_signing_keys')->orderBy('created_at')->get()->map(fn ($k) => [
            'kty' => 'OKP', 'crv' => 'Ed25519', 'x' => $k->public_key, 'kid' => $k->kid, 'alg' => 'EdDSA', 'use' => 'sig',
        ])->values();
        $refused = DB::table('employee_cards as c')->join('employees as e', 'e.employee_id', '=', 'c.employee_id')
            ->where('c.expires_at', '>', now())
            ->where(fn ($q) => $q->where('c.status', '!=', 'active')->orWhereRaw("LOWER(e.employment_status) <> 'active'"))
            ->orderBy('c.card_id')->pluck('c.card_id');

        // Face templates of active card holders, for the face check on the tablet (offline too).
        // Only templates, never photos; sent to authenticated kiosks over TLS.
        $faces = [];
        $photos = \App\Models\EmployeePhoto::query()->where('employee_photos.status', 'approved')
            ->whereNotNull('employee_photos.face_template')
            ->join('employee_cards as c', 'c.employee_id', '=', 'employee_photos.employee_id')
            ->join('employees as e', 'e.employee_id', '=', 'employee_photos.employee_id')
            ->where('c.status', 'active')->where('c.expires_at', '>', now())
            ->whereRaw("LOWER(e.employment_status) = 'active'")
            ->get(['employee_photos.employee_id', 'employee_photos.face_template']);
        foreach ($photos as $p) {
            $raw = \App\Services\Photos\PhotoStore::decryptValue($p->face_template);
            if ($raw !== null) {
                $faces[$p->employee_id] = base64_encode($raw);
            }
        }

        return ['keys' => $keys, 'refused_cards' => $refused,
            'faces' => (object) $faces, 'face_threshold' => \App\Services\Faces\FaceService::MATCH_THRESHOLD,
            'generated_at' => now('UTC')->toIso8601ZuluString()];
    }

    /** The signing key, created on first use. */
    private function activeKey(): object
    {
        $key = DB::table('card_signing_keys')->where('status', 'active')->first();
        if ($key) {
            return $key;
        }
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $kid = Jose::b64url(substr(hash('sha256', $public, true), 0, 8));
        try {
            DB::table('card_signing_keys')->insert([
                'kid' => $kid,
                'public_key' => Jose::b64url($public),
                'secret_key' => Crypt::encryptString(sodium_crypto_sign_secretkey($pair)),
                'status' => 'active',
                'created_at' => now()->format('Y-m-d H:i:s.v'),
            ]);
        } catch (QueryException) {
            // Another request created it first.
        }
        sodium_memzero($pair);

        return DB::table('card_signing_keys')->where('status', 'active')->first();
    }

    /** Retire the active key (destroying its private half); the next card creates a new one. */
    public function rotate(): ?string
    {
        $key = DB::table('card_signing_keys')->where('status', 'active')->first();
        if (! $key) {
            return null;
        }
        DB::table('card_signing_keys')->where('kid', $key->kid)->update([
            'status' => 'retired', 'secret_key' => null, 'retired_at' => now()->format('Y-m-d H:i:s.v'),
        ]);

        return $key->kid;
    }

    public static function newCardId(): string
    {
        $id = '';
        for ($i = 0; $i < 12; $i++) {
            $id .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $id;
    }
}
