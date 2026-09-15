<?php

namespace App\Services\AMS;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Handles base64 → S3 upload for AMS Activity attachments (banner, special order,
 * activity report, official documentation). Mirrors WFHService's base64/S3 proxy
 * convention: the DB column stores an encoded "s3.<base64url>" file_id, distinguishing
 * new S3-backed uploads from legacy Storage::disk('public') paths already in prod.
 *
 * The "s3" disk has `throw => false` (config/filesystems.php), so Flysystem swallows
 * write failures instead of raising — every write here is verified explicitly instead
 * of trusting put()'s return value, otherwise a failed upload (e.g. missing/invalid AWS
 * credentials, wrong bucket) would silently save a file_id that points at nothing.
 */
class ActivityFileService
{
    private const MIME_EXTENSIONS = [
        'image/jpeg'      => 'jpg',
        'image/jpg'       => 'jpg',
        'image/png'       => 'png',
        'application/pdf' => 'pdf',
    ];

    /**
     * Decode a base64 data URI and upload it under AMS/{activityId}/{field}/...
     * Uses the "s3" disk when AWS_BUCKET is configured, otherwise falls back to the
     * local disk — mirroring the fallback already used for the "public" disk in
     * config/filesystems.php — so uploads are actually exercisable in dev, where no
     * AWS credentials are provisioned.
     * Returns the encoded file_id to store directly in the activity's file column.
     *
     * @throws RuntimeException if the underlying disk write fails or cannot be verified.
     */
    public function uploadBase64File(int $activityId, string $field, string $dataUri): string
    {
        if (str_contains($dataUri, ',')) {
            [$meta, $base64] = explode(',', $dataUri, 2);
        } else {
            $meta = null;
            $base64 = $dataUri;
        }

        $mime = 'application/octet-stream';
        if ($meta && preg_match('/^data:([^;]+);base64$/', $meta, $m)) {
            $mime = $m[1];
        }
        $ext = self::MIME_EXTENSIONS[$mime] ?? 'bin';

        $decoded = base64_decode($base64, true);
        if ($decoded === false) {
            throw new RuntimeException("Failed to decode uploaded {$field}: invalid base64 data.");
        }

        $s3Key = "AMS/{$activityId}/{$field}/" . uniqid('', true) . ".{$ext}";
        $disk  = $this->disk();

        $result = $disk->put($s3Key, $decoded);
        if ($result === false || ! $disk->exists($s3Key)) {
            throw new RuntimeException("Failed to upload {$field} to storage.");
        }

        return $this->encodeS3Key($s3Key);
    }

    /**
     * Delete a stored file, whether it's a new encoded S3 file_id or a legacy
     * Storage::disk('public') path.
     */
    public function delete(?string $storedValue): void
    {
        if (! $storedValue) {
            return;
        }

        if (str_starts_with($storedValue, 's3.')) {
            $s3Key = $this->decodeS3Key($storedValue);
            if ($s3Key) {
                $this->disk()->delete($s3Key);
            }
            return;
        }

        Storage::disk('public')->delete($storedValue);
    }

    /**
     * The "s3" disk when AWS_BUCKET is configured, otherwise the local disk —
     * same fallback convention as the "public" disk in config/filesystems.php.
     * Kept as a single choke point so upload/delete/read all agree on where
     * files actually live.
     */
    public function disk()
    {
        return Storage::disk(config('filesystems.disks.s3.bucket') ? 's3' : 'local');
    }

    public function encodeS3Key(string $s3Key): string
    {
        return 's3.' . rtrim(strtr(base64_encode($s3Key), '+/', '-_'), '=');
    }

    public function decodeS3Key(string $fileId): ?string
    {
        if (! str_starts_with($fileId, 's3.')) {
            return null;
        }

        $padded = strtr(substr($fileId, 3), '-_', '+/');
        $pad    = strlen($padded) % 4;
        if ($pad) {
            $padded .= str_repeat('=', 4 - $pad);
        }

        $decoded = base64_decode($padded, true);

        return $decoded !== false ? $decoded : null;
    }
}
