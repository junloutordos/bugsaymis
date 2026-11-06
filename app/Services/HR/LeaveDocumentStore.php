<?php

namespace App\Services\HR;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Validated storage for the supporting document on a leave application (medical certificate, etc.).
 *
 * The browser sends the file as a base64 data URI inside the JSON body, never as multipart: nginx and the
 * Cloudflare WAF both refuse multipart/form-data. The file lands on the private S3 bucket and is only ever
 * served back through LeaveApplicationController::document().
 */
class LeaveDocumentStore
{
    /** Extension → Content-Type allowlist. No SVG or HTML, ever. */
    public const TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
    ];

    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Field name used in validation errors, so the form shows the message under the file input. */
    public const FIELD = 'supporting_document';

    /** @return string the private S3 key */
    public function store(string $dataUri, int $userId): string
    {
        [, $base64] = str_contains($dataUri, ',') ? explode(',', $dataUri, 2) : [null, $dataUri];
        $data = base64_decode($base64, true);

        if ($data === false || $data === '') {
            $this->fail('The attached file could not be read. Please choose it again.');
        }
        if (strlen($data) > self::MAX_BYTES) {
            $this->fail('The attached file is too large (max 5 MB).');
        }

        // Judge by the bytes, not by the name or the browser's claim.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
        $extension = array_search($mime, self::TYPES, true);
        if (! $extension) {
            $this->fail('Unsupported file type. Only PDF, JPG and PNG are allowed.');
        }

        $key = 'hr/leave_documents/'.$userId.'/'.uniqid('doc_', true).'.'.$extension;
        Storage::disk('s3')->put($key, $data);

        return $key;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages([self::FIELD => $message]);
    }
}
