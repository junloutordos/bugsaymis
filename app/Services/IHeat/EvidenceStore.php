<?php

namespace App\Services\IHeat;

use DomainException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Private S3 storage for an employee's supporting file. The real type is read from the bytes, never from the upload. */
class EvidenceStore
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    /** @return string the S3 key */
    public function store(int $assessmentId, string $dataUri): string
    {
        if (! preg_match('#^data:[\w/+.-]+;base64,(.+)$#s', $dataUri, $m)) {
            throw new DomainException('The file must be a JPG, PNG, WebP or PDF.');
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || $bytes === '') {
            throw new DomainException('The file could not be read.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new DomainException('The file must be 5 MB or smaller.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset(self::TYPES[$mime])) {
            throw new DomainException('The file must be a JPG, PNG, WebP or PDF.');
        }

        $key = "iheat/{$assessmentId}/".Str::uuid().'.'.self::TYPES[$mime];
        Storage::disk('s3')->put($key, $bytes, ['ContentType' => $mime]);

        return $key;
    }

    /** Content type from our own stored extension. */
    public function mimeFor(string $key): ?string
    {
        return ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'][strtolower(pathinfo($key, PATHINFO_EXTENSION))] ?? null;
    }
}
