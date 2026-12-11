<?php

namespace App\Services\Photos;

use App\Models\EmployeePhoto;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/**
 * Checks, normalises and stores employee photos.
 *
 * The browser sends a JPEG or PNG as a data URL. It is decoded and re-encoded here, which
 * proves it is an image and drops all metadata (a phone photo can carry its GPS position).
 * The stored JPEG is at most MAX_SIDE pixels on its longer side.
 *
 * Encryption: AES-256-GCM with a key derived from the application key (APP_KEY), stored as
 * "p1:" + base64(nonce | tag | ciphertext) in a varchar column: about 1.33 x the JPEG size.
 * (Laravel's Crypt format, used before, is base64 inside JSON inside base64 and took about
 * 3.6 x in the old nvarchar columns; such values are still readable.) Rotating APP_KEY makes
 * stored photos unreadable.
 */
final class PhotoStore
{
    private const MAX_UPLOAD_BYTES = 400 * 1024;

    private const MIN_SIDE = 240;

    private const MAX_SIDE = 480;

    private const QUALITY = 80;

    private const PREFIX = 'p1:';

    /** @return string JPEG bytes, normalised */
    public function normalise(mixed $dataUrl, string $field = 'photo'): string
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([$field => $message]);
        if (! is_string($dataUrl) || ! preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
            $fail('Take a photo (JPEG or PNG).');
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '') {
            $fail('The photo could not be read. Take it again.');
        }
        if (strlen($bytes) > self::MAX_UPLOAD_BYTES) {
            $fail('The photo is too large. Take it again.');
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            $fail('The photo could not be read. Take it again.');
        }
        [$width, $height] = $info;
        if (min($width, $height) < self::MIN_SIDE) {
            $fail('The photo is too small. Move closer to the camera and take it again.');
        }
        if ($width * $height > 4096 * 4096) {
            $fail('The photo is too large. Take it again.');
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            $fail('The photo could not be read. Take it again.');
        }
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($w, $h);
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255)); // PNG transparency -> white
        imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        ob_start();
        imagejpeg($target, null, self::QUALITY);
        $jpeg = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);

        return $jpeg;
    }

    /** Attributes for a new EmployeePhoto row holding this JPEG. */
    public function attributes(string $jpeg): array
    {
        return ['image' => self::encrypt($jpeg), 'sha256' => hash('sha256', $jpeg)];
    }

    /** Same, for a model whose encrypted image column has another name. */
    public function attributesFor(string $column, string $jpeg): array
    {
        return [$column => self::encrypt($jpeg)];
    }

    /** Decrypt an encrypted image column value. */
    public function decrypt(?string $value): ?string
    {
        return self::decryptValue($value);
    }

    public static function encrypt(string $jpeg): string
    {
        $nonce = random_bytes(12);
        $cipher = openssl_encrypt($jpeg, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new \RuntimeException('photo encryption failed');
        }

        return self::PREFIX.base64_encode($nonce.$tag.$cipher);
    }

    public static function decryptValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! str_starts_with($value, self::PREFIX)) {
            return Crypt::decryptString($value); // stored before the compact format
        }
        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        $plain = $raw === false || strlen($raw) < 28 ? false
            : openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            throw new \RuntimeException('photo could not be decrypted (APP_KEY changed?)');
        }

        return $plain;
    }

    /** Photo key: derived from APP_KEY, separate from the key Laravel uses for cookies. */
    private static function key(): string
    {
        $appKey = (string) config('app.key');
        $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7)) : $appKey;

        return hash_hkdf('sha256', $raw, 32, 'sig-attendance-photos-v1');
    }

    /** JPEG response headers shared by every photo endpoint. */
    public static function jpegResponse(?string $jpeg)
    {
        if ($jpeg === null) {
            return response()->json(['error' => 'NO_PHOTO'], 404);
        }

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    public function read(EmployeePhoto $photo): ?string
    {
        return self::decryptValue($photo->image);
    }

    /** Response for an image: never cached, never sniffed as anything else. */
    public function response(EmployeePhoto $photo)
    {
        return self::jpegResponse($this->read($photo));
    }

    /** Remove the image from a row being rejected or replaced; the row stays for the record. */
    public static function discard(EmployeePhoto $photo, string $status, string $actor, ?string $note = null): void
    {
        $photo->fill([
            'status' => $status,
            'image' => null,
            'face_template' => null,
            'reviewed_by' => $photo->reviewed_by ?? $actor,
            'reviewed_at' => $photo->reviewed_at ?? now(),
            'review_note' => $note ?? $photo->review_note,
        ])->save();
    }
}
