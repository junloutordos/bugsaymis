<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\RecordRequest;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Requirement uploads arrive as base64 data URIs (Cloudflare blocks multipart). */
class AttachmentStore
{
    private const MAX_FILE = 5 * 1024 * 1024;
    private const MAX_TOTAL = 12 * 1024 * 1024;
    private const TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** Checks every file before any of them is stored. */
    public function decode(array $attachments): array
    {
        $files = [];
        $total = 0;
        foreach ($attachments as $a) {
            preg_match('/^data:([^;]+);base64,(.+)$/s', (string) ($a['data_uri'] ?? ''), $m);
            $bytes = base64_decode($m[2] ?? '', true);
            $mime = $m[1] ?? '';
            if (! $bytes || ! isset(self::TYPES[$mime]) || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) {
                $this->refuse('Attach PDF, JPG or PNG files only.');
            }
            if (strlen($bytes) > self::MAX_FILE) {
                $this->refuse('Each file must be 5 MB or smaller.');
            }
            $total += strlen($bytes);
            $name = basename(str_replace('\\', '/', preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($a['name'] ?? 'file'))));
            $files[] = ['key' => (string) ($a['key'] ?? ''), 'name' => Str::limit($name, 200, ''), 'mime' => $mime, 'bytes' => $bytes];
        }
        if ($total > self::MAX_TOTAL) {
            $this->refuse('All files together must be 12 MB or smaller.');
        }

        return $files;
    }

    /** Stores decoded files; a new file for a requirement replaces the earlier one. */
    public function store(RecordRequest $request, array $files): void
    {
        foreach ($files as $f) {
            $request->attachments()->where('requirement_key', $f['key'])->delete();
            $path = "request-center/{$request->id}/".Str::uuid().'.'.self::TYPES[$f['mime']];
            Storage::disk('s3')->put($path, $f['bytes'], ['ContentType' => $f['mime']]);
            $request->attachments()->create([
                'requirement_key' => $f['key'], 'original_filename' => $f['name'],
                'mime_type' => $f['mime'], 'file_size' => strlen($f['bytes']), 's3_path' => $path,
            ]);
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['attachments' => $message]);
    }
}
