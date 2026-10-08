<?php

namespace App\Services\HomeroomAttendance;

use Illuminate\Support\Facades\Storage;

/** Validated storage for Class Admission Slip supporting documents (web Registrar upload + AtlasGo student upload). */
class AdmissionSlipDocumentStore
{
    /** Extension → Content-Type allowlist — no SVG/HTML, ever. */
    public const TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
    ];

    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @return string the private S3 key */
    public function store(string $dataUri, int $studentId): string
    {
        [, $base64] = str_contains($dataUri, ',') ? explode(',', $dataUri, 2) : [null, $dataUri];
        $data = base64_decode($base64, true);

        abort_if($data === false || $data === '', 422, 'The attached file could not be read.');
        abort_if(strlen($data) > self::MAX_BYTES, 422, 'The attached file is too large (max 8 MB).');

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
        $extension = array_search($mime, self::TYPES, true);
        abort_unless($extension, 422, 'Unsupported file type. Only PDF, PNG, and JPEG are allowed.');

        $s3Key = 'homeroom-attendance/admission-slips/'.$studentId.'/'.uniqid('doc_', true).'.'.$extension;
        Storage::disk('s3')->put($s3Key, $data);

        return $s3Key;
    }
}
