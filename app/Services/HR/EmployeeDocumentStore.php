<?php

namespace App\Services\HR;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Validated storage for 201-file documents.
 *
 * Files arrive as a base64 data URI inside the JSON body (nginx and the Cloudflare WAF both refuse multipart
 * uploads) and are kept on the private S3 bucket. The app server's local disk is not used: it is wiped on
 * every deploy and is not shared between ECS tasks.
 */
class EmployeeDocumentStore
{
    /** Extension → Content-Type allowlist. No SVG or HTML, ever. */
    public const TYPES = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'png'  => 'image/png',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    public const MAX_BYTES = 10 * 1024 * 1024;

    public const FIELD = 'file';

    /**
     * @return array{path: string, mime: string, size: int, filename: string}
     */
    public function store(string $dataUri, int $employeeId, ?string $clientFilename = null): array
    {
        [, $base64] = str_contains($dataUri, ',') ? explode(',', $dataUri, 2) : [null, $dataUri];
        $data = base64_decode($base64, true);

        if ($data === false || $data === '') {
            $this->fail('The attached file could not be read. Please choose it again.');
        }
        if (strlen($data) > self::MAX_BYTES) {
            $this->fail('The attached file is too large (max 10 MB).');
        }

        $extension = $this->detectExtension($data, $clientFilename);
        if (! $extension) {
            $this->fail('Unsupported file type. Only PDF, JPG, PNG, DOC and DOCX are allowed.');
        }

        $path = 'hr/201/'.$employeeId.'/'.uniqid('doc_', true).'.'.$extension;
        Storage::disk('s3')->put($path, $data);

        return [
            'path'     => $path,
            'mime'     => self::TYPES[$extension],
            'size'     => strlen($data),
            // Only the name is taken from the client, with path separators and null bytes stripped.
            'filename' => $this->cleanFilename($clientFilename, $extension),
        ];
    }

    /** Judge by the bytes, not by the name or the browser's claim. The name only breaks a tie for Office files. */
    private function detectExtension(string $data, ?string $clientFilename): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
        $extension = array_search($mime, self::TYPES, true);
        if ($extension) {
            return $extension;
        }

        $declared = strtolower(pathinfo((string) $clientFilename, PATHINFO_EXTENSION));

        // libmagic reports a .docx as a plain zip and a .doc as an OLE container on some builds.
        if ($declared === 'docx' && in_array($mime, ['application/zip', 'application/octet-stream'], true) && $this->zipHasEntry($data, 'word/document.xml')) {
            return 'docx';
        }
        if ($declared === 'doc' && in_array($mime, ['application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office', 'application/octet-stream'], true) && str_starts_with($data, "\xD0\xCF\x11\xE0")) {
            return 'doc';
        }

        return null;
    }

    private function zipHasEntry(string $data, string $entry): bool
    {
        $tmp = tempnam(sys_get_temp_dir(), 'doc');
        try {
            file_put_contents($tmp, $data);
            $zip = new \ZipArchive();
            if ($zip->open($tmp) !== true) {
                return false;
            }
            $found = $zip->locateName($entry) !== false;
            $zip->close();

            return $found;
        } finally {
            @unlink($tmp);
        }
    }

    private function cleanFilename(?string $name, string $extension): string
    {
        $base = basename(str_replace(["\0", '..', '\\'], '', (string) $name));
        $base = trim($base) !== '' ? $base : 'document.'.$extension;

        return mb_substr($base, 0, 200);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages([self::FIELD => $message]);
    }
}
