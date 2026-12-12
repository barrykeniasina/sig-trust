<?php

namespace App\Services\Photos;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Photos and scans of documents (doctor's reports). Only PNG and JPEG are accepted, checked
 * from the file's content, not its name. Every image is shrunk to at most MAX_SIDE pixels on
 * its longer side and saved again as JPEG: this also drops camera metadata (location, device).
 * The browser shrinks images before upload too, so slow connections send less.
 */
final class DocumentImage
{
    /** Large enough to read a typed or handwritten A4 page. */
    public const MAX_SIDE = 1600;

    private const QUALITY = 75;

    /** Refuse images that would take too much memory to open (40 megapixels). */
    private const MAX_PIXELS = 40_000_000;

    /** @return array{jpeg: string, width: int, height: int} */
    public static function shrink(UploadedFile $file, string $field): array
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw ValidationException::withMessages([$field => 'Only PNG and JPG images are allowed.']);
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            throw ValidationException::withMessages([$field => 'The image is too large to open. Take the photo again at a lower resolution.']);
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            throw ValidationException::withMessages([$field => 'The image could not be read.']);
        }
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($w, $h);
        // Transparent PNG areas become white, not black.
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        ob_start();
        imagejpeg($target, null, self::QUALITY);
        $jpeg = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);

        return ['jpeg' => $jpeg, 'width' => $w, 'height' => $h];
    }
}
