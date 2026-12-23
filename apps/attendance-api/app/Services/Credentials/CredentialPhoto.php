<?php

namespace App\Services\Credentials;

use App\Models\Employee;
use App\Models\EmployeePhoto;
use App\Services\Faces\FaceService;
use App\Services\Photos\PhotoStore;
use Throwable;

/**
 * The photo on the officer's SIG Employee Credential (the "face" claim, shown on the card in
 * SIG Identity): the approved photo on the officer's record, cropped to the head and face
 * (3:4 portrait, as the wallet's photo box) and made small enough to travel in the
 * credential.
 *
 * Only a confirmed photo is used: one taken or approved by HR. A photo the officer took
 * of themselves goes on the credential once HR confirms it. Without one the card shows
 * the wallet's plain profile icon, as it does when no face is found in the photo or the
 * face service cannot be reached. Never throws: a credential without a photo is still
 * issued.
 */
class CredentialPhoto
{
    /** Output size: three times the wallet's 80 x 106 dp detail photo. */
    public const WIDTH = 240;

    public const HEIGHT = 320;

    public function __construct(private PhotoStore $photos, private FaceService $faces) {}

    /** "data:image/jpeg;base64,..." or null. */
    public function for(Employee $employee): ?string
    {
        try {
            $photo = EmployeePhoto::where('employee_id', $employee->employee_id)->where('status', 'approved')
                ->latest('id')->first();
            if (! $photo || ($photo->source === 'self_service' && $photo->reviewed_at === null)) {
                return null;
            }
            $jpeg = $this->photos->read($photo);
            if ($jpeg === null) {
                return null;
            }
            // No face found (or the face service is down): no photo rather than a body shot.
            $face = $this->faceBox($jpeg);
            $cropped = $face === null ? null : $this->crop($jpeg, $face);

            return $cropped === null ? null : 'data:image/jpeg;base64,'.base64_encode($cropped);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The face as [x, y, width, height] in the photo's own pixels, or null. The face service
     * finds it on a 640 x 640 canvas with the photo scaled to fit at the top left.
     */
    private function faceBox(string $jpeg): ?array
    {
        $size = @getimagesizefromstring($jpeg);
        $t = $size ? $this->faces->template($jpeg) : null;
        if (! $t || empty($t['face']) || ! is_array($t['box'] ?? null) || count($t['box']) !== 4) {
            return null;
        }
        $scale = max($size[0], $size[1]) / 640;

        return array_map(fn ($v) => (float) $v * $scale, $t['box']);
    }

    /**
     * A 3:4 crop around the face (as found by the face service, [x, y, width, height]): the
     * face takes up about half the width, with room for the hair above and the chin below,
     * and no shoulders.
     */
    public function crop(string $jpeg, array $face): ?string
    {
        $source = @imagecreatefromstring($jpeg);
        if (! $source) {
            return null;
        }
        $w = imagesx($source);
        $h = imagesy($source);
        [$fx, $fy, $fw, $fh] = $face;
        $cropW = $fw * 1.9;
        $cropH = $cropW * 4 / 3;
        // The detector's box runs from the eyebrows to the chin: centre a little higher.
        $cx = $fx + $fw / 2;
        $cy = $fy + $fh * 0.4;
        // Too large for the photo: shrink, keeping 3:4. Then move it inside the photo.
        $fit = min(1, $w / $cropW, $h / $cropH);
        $cropW *= $fit;
        $cropH *= $fit;
        $x = (int) round(min(max($cx - $cropW / 2, 0), $w - $cropW));
        $y = (int) round(min(max($cy - $cropH / 2, 0), $h - $cropH));
        $target = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagecopyresampled($target, $source, 0, 0, $x, $y, self::WIDTH, self::HEIGHT, (int) round($cropW), (int) round($cropH));
        ob_start();
        imagejpeg($target, null, 80);

        return ob_get_clean() ?: null;
    }
}
