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
 * The stored JPEG is at most MAX_SIDE pixels on its longer side and is encrypted with the
 * application key: rotating APP_KEY makes stored photos unreadable.
 */
final class PhotoStore
{
    private const MAX_UPLOAD_BYTES = 400 * 1024;

    private const MIN_SIDE = 240;

    private const MAX_SIDE = 640;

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
        imagejpeg($target, null, 85);
        $jpeg = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);

        return $jpeg;
    }

    /** Attributes for a new EmployeePhoto row holding this JPEG. */
    public function attributes(string $jpeg): array
    {
        return ['image' => Crypt::encryptString($jpeg), 'sha256' => hash('sha256', $jpeg)];
    }

    /** Same, for a model whose encrypted image column has another name. */
    public function attributesFor(string $column, string $jpeg): array
    {
        return [$column => Crypt::encryptString($jpeg)];
    }

    /** Decrypt an encrypted image column value. */
    public function decrypt(?string $value): ?string
    {
        return $value === null ? null : Crypt::decryptString($value);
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
        return $photo->image === null ? null : Crypt::decryptString($photo->image);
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
            'reviewed_by' => $photo->reviewed_by ?? $actor,
            'reviewed_at' => $photo->reviewed_at ?? now(),
            'review_note' => $note ?? $photo->review_note,
        ])->save();
    }
}
