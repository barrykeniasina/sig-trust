<?php

namespace App\Services\Faces;

use App\Models\EmployeePhoto;
use App\Services\Photos\PhotoStore;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Face templates from the internal face service (apps/face-service), and the face check of
 * a kiosk photo against the employee's approved photo.
 *
 * A template is 128 numbers describing a face (base64 of float32, unit length); two photos
 * of the same person give templates whose dot product is at least MATCH_THRESHOLD. The
 * kiosk tablet app computes the same template with the same code and models, so its check
 * and the server's agree. Templates are encrypted at rest like the photos.
 */
final class FaceService
{
    /** SFace's same-person threshold (cosine), as in apps/kiosk-app/src/face-core.ts. */
    public const MATCH_THRESHOLD = 0.363;

    public function __construct(private PhotoStore $photos) {}

    /**
     * The face template of a JPEG: ['face' => true, 'template' => b64, 'model' => ...],
     * ['face' => false, ...] when there is no usable face, or null if the service cannot
     * be reached (the caller carries on without a face check).
     */
    public function template(string $jpeg): ?array
    {
        $url = config('attendance.face.url');
        if (! $url) {
            return null;
        }
        try {
            $response = Http::timeout(15)->withBody($jpeg, 'image/jpeg')->post(rtrim($url, '/').'/template');
            if ($response->status() === 422) {
                return ['face' => false, 'model' => null];
            }
            if (! $response->ok() || ! is_bool($response->json('face'))) {
                Log::warning('face service answered '.$response->status());

                return null;
            }

            return $response->json();
        } catch (Throwable $e) {
            Log::warning('face service unavailable: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Compute and store the template of an approved photo. Returns 'found', 'not_found'
     * (no usable face: the kiosk cannot check this person) or 'unavailable' (retried by
     * sig:face-templates).
     */
    public function refresh(EmployeePhoto $photo): string
    {
        $jpeg = $this->photos->read($photo);
        $t = $jpeg === null ? null : $this->template($jpeg);
        if ($t === null) {
            return 'unavailable';
        }
        $photo->forceFill([
            'face_template' => $t['face'] ? PhotoStore::encrypt(base64_decode($t['template'], true)) : null,
            'face_model' => $t['face'] ? $t['model'] : 'none',
        ])->saveQuietly();

        return $t['face'] ? 'found' : 'not_found';
    }

    /** The stored template as base64, or null. */
    public function storedTemplate(EmployeePhoto $photo): ?string
    {
        if (! $photo->face_template) {
            return null;
        }
        $raw = PhotoStore::decryptValue($photo->face_template);

        return $raw === null ? null : base64_encode($raw);
    }

    /**
     * The server's face check of a kiosk photo: ['result' => match|no_match|no_face|not_checked,
     * 'score' => float|null], or null when the face service cannot be reached.
     */
    public function check(string $jpeg, string $employeeId): ?array
    {
        $photo = EmployeePhoto::where('employee_id', $employeeId)->where('status', 'approved')->first();
        $reference = $photo ? $this->storedTemplate($photo) : null;
        if ($reference === null) {
            return ['result' => 'not_checked', 'score' => null];
        }
        $probe = $this->template($jpeg);
        if ($probe === null) {
            return null;
        }
        if (! $probe['face']) {
            return ['result' => 'no_face', 'score' => null];
        }
        $score = self::similarity($reference, $probe['template']);

        return ['result' => $score >= self::MATCH_THRESHOLD ? 'match' : 'no_match', 'score' => round($score, 4)];
    }

    public static function similarity(string $a64, string $b64): float
    {
        $a = unpack('g*', base64_decode($a64, true) ?: '');
        $b = unpack('g*', base64_decode($b64, true) ?: '');
        if (! $a || count($a) !== count($b)) {
            return 0.0;
        }
        $s = 0.0;
        foreach ($a as $i => $v) {
            $s += $v * $b[$i];
        }

        return $s;
    }
}
