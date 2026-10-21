<?php

namespace App\Traits;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores base64 data-URI uploads to private S3 (Cloudflare WAF blocks
 * multipart/form-data). Returns the S3 key; serve via the /media proxy.
 */
trait HandlesLabUploads
{
    /**
     * @param  string|null  $dataUri  data:<mime>;base64,<payload>
     * @return string|null  S3 key, or null if no upload provided
     */
    protected function storeLabUpload(?string $dataUri, string $folder): ?string
    {
        if (! $dataUri || ! Str::startsWith($dataUri, 'data:')) {
            return null;
        }

        [$meta, $payload] = explode(',', $dataUri, 2);
        $binary = base64_decode($payload, true);
        if ($binary === false) {
            return null;
        }

        // ext from mime
        $mime = Str::between($meta, 'data:', ';');
        $ext = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            default           => 'bin',
        };

        $key = trim($folder, '/') . '/' . Str::uuid() . '.' . $ext;
        Storage::disk('s3')->put($key, $binary);

        return $key;
    }

    /**
     * Strict single-PDF upload (e.g. a laboratory's Safety Documents). Unlike storeLabUpload(), the
     * payload must be an application/pdf data URI whose decoded bytes really are a PDF and fit the cap;
     * anything else is rejected on $field instead of being stored.
     *
     * @return string|null  S3 key, or null when no upload was provided
     *
     * @throws ValidationException
     */
    protected function storeLabPdf(?string $dataUri, string $folder, string $field, int $maxBytes = 10 * 1024 * 1024): ?string
    {
        if ($dataUri === null || $dataUri === '') {
            return null;
        }

        if (! preg_match('#^data:application/pdf(?:;[a-z0-9=._-]+)*;base64,#i', $dataUri, $m)) {
            throw ValidationException::withMessages([$field => 'Upload a single PDF file.']);
        }

        $binary = base64_decode(substr($dataUri, strlen($m[0])), true);
        if ($binary === false || ! str_starts_with($binary, '%PDF-')) {
            throw ValidationException::withMessages([$field => 'That file is not a valid PDF.']);
        }
        if (strlen($binary) > $maxBytes) {
            throw ValidationException::withMessages([$field => 'The PDF must be '.round($maxBytes / 1048576).' MB or smaller.']);
        }

        $key = trim($folder, '/').'/'.Str::uuid().'.pdf';
        Storage::disk('s3')->put($key, $binary);

        return $key;
    }

    /** Removes a previously stored lab upload (no-op for an empty key). */
    protected function deleteLabUpload(?string $key): void
    {
        if ($key) {
            Storage::disk('s3')->delete($key);
        }
    }
}
