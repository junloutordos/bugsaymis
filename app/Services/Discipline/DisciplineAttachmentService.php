<?php

namespace App\Services\Discipline;

use App\Models\Discipline\DisciplineCase;
use App\Models\Discipline\DisciplineCaseAttachment;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DisciplineAttachmentService
{
    public const MAX_BYTES = 5 * 1024 * 1024;       // per file
    public const MAX_FILES_PER_REQUEST = 5;
    public const MAX_TOTAL_BYTES = 14 * 1024 * 1024; // keeps base64 JSON under nginx's 20M body limit

    /** extension => server-chosen content type */
    public const ALLOWED = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'pdf'  => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /**
     * Decode + validate a data-URI payload. Returns [binary, extension, contentType].
     *
     * @throws ValidationException
     */
    public function decode(string $dataUri, string $fileName, string $field = 'file_base64'): array
    {
        if (! preg_match('/^data:[^;,]*(?:;[^;,]*)*;base64,(.*)$/s', $dataUri, $m)) {
            throw ValidationException::withMessages([$field => 'Invalid file payload.']);
        }

        $data = base64_decode($m[1], true);
        if ($data === false || $data === '') {
            throw ValidationException::withMessages([$field => 'Could not decode file.']);
        }

        if (strlen($data) > self::MAX_BYTES) {
            throw ValidationException::withMessages([$field => "\"{$fileName}\" is larger than 5 MB."]);
        }

        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (! isset(self::ALLOWED[$ext])) {
            throw ValidationException::withMessages([$field => "\"{$fileName}\": allowed types are JPG, PNG, PDF, DOCX, XLSX (HEIC/WEBP photos are converted to JPG in the browser)."]);
        }

        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data) ?: '';
        $contentType = self::ALLOWED[$ext];
        $ok = match (true) {
            str_starts_with($contentType, 'image/') => str_starts_with($detected, 'image/'),
            $ext === 'pdf'                          => $detected === 'application/pdf',
            default                                 => in_array($detected, [
                'application/zip', 'application/octet-stream', $contentType,
            ], true),
        };
        if (! $ok) {
            throw ValidationException::withMessages([$field => "\"{$fileName}\" does not look like a valid {$ext} file."]);
        }

        return [$data, $ext, $contentType];
    }

    public function store(DisciplineCase $case, User $user, string $dataUri, string $fileName, string $caption, string $field = 'file_base64'): DisciplineCaseAttachment
    {
        [$data, $ext, $contentType] = $this->decode($dataUri, $fileName, $field);
        $label = $this->nextLabel($case);

        $key = "discipline/{$case->id}/" . uniqid('att_') . '.' . $ext;
        Storage::disk('s3')->put($key, $data);

        return DisciplineCaseAttachment::create([
            'discipline_case_id' => $case->id,
            'annex_label'        => $label,
            'caption'            => mb_substr(trim($caption), 0, 255),
            'file_name'          => mb_substr(basename(str_replace('\\', '/', $fileName)), 0, 255),
            'file_path'          => $key,
            'mime_type'          => $contentType,
            'file_size'          => strlen($data),
            'uploaded_by'        => $user->id,
        ]);
    }

    /** A, B, … Z, AA, AB … */
    public static function labelFor(int $n): string
    {
        $out = '';
        for (; $n > 0; $n = intdiv($n - 1, 26)) {
            $out = chr(65 + ($n - 1) % 26) . $out;
        }
        return $out;
    }

    /** Give legacy (pre-annex) attachments a letter, in upload order. Labels are never reassigned once set. */
    public function ensureLabels(DisciplineCase $case): void
    {
        $rows = DisciplineCaseAttachment::where('discipline_case_id', $case->id)->orderBy('id')->get();
        if ($rows->whereNull('annex_label')->isEmpty()) {
            return;
        }
        $used = $rows->pluck('annex_label')->filter()->all();
        $n = 0;
        foreach ($rows->whereNull('annex_label') as $row) {
            do { $label = self::labelFor(++$n); } while (in_array($label, $used, true));
            $row->update(['annex_label' => $label]);
            $used[] = $label;
        }
    }

    public function nextLabel(DisciplineCase $case): string
    {
        $this->ensureLabels($case);
        $used = DisciplineCaseAttachment::where('discipline_case_id', $case->id)->pluck('annex_label')->all();
        $n = 0;
        do { $label = self::labelFor(++$n); } while (in_array($label, $used, true));
        return $label;
    }

    /** Pre-validate every file of a batch before anything is written. */
    public function validateBatch(array $files): void
    {
        $total = 0;
        foreach ($files as $i => $f) {
            [$data] = $this->decode($f['data'], $f['name'], "files.{$i}.data");
            $total += strlen($data);
        }
        if ($total > self::MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages(['files' => 'Total attachment size must not exceed 14 MB.']);
        }
    }
}

