<?php

namespace App\Services\Delegation;

use App\Models\DelegationRequest;
use App\Models\Issuance;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The Special Order behind a delegation: a released Issuance tagged from Official Issuances,
 * or a scan uploaded as a base64 data URI (Cloudflare blocks multipart) and kept on private S3.
 */
class SpecialOrderEvidence
{
    private const MIME_EXT = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /**
     * @param  array<string,mixed>  $so  ['source'=>'issuance','issuance_id'] | ['source'=>'upload','number','date','file','filename']
     *
     * @throws ValidationException
     */
    public function attach(DelegationRequest $r, array $so): void
    {
        ($so['source'] ?? null) === DelegationRequest::SO_ISSUANCE
            ? $this->attachIssuance($r, (int) ($so['issuance_id'] ?? 0))
            : $this->attachUpload($r, $so);
    }

    /** @return array<int,array{id:int,number:string,title:string,date:?string}> */
    public function issuanceChoices(string $q): array
    {
        return $this->soIssuances()
            ->when(trim($q) !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('reference_number', 'like', "%{$q}%")->orWhere('control_number', 'like', "%{$q}%")->orWhere('title', 'like', "%{$q}%")))
            ->orderByDesc('released_at')->limit(15)->get()
            ->map(fn (Issuance $i) => [
                'id' => $i->id, 'number' => $this->numberOf($i), 'title' => $i->title, 'date' => $i->released_at?->toDateString(),
            ])->all();
    }

    public function canView(User $u, DelegationRequest $r): bool
    {
        return in_array($u->id, [$r->delegator_id, $r->delegate_id, $r->filed_by], true)
            || $u->isSuperAdmin()
            || $u->hasPermission('roles.assign'); // audit viewers (reports.audit_logs)
    }

    private function attachIssuance(DelegationRequest $r, int $issuanceId): void
    {
        $issuance = $this->soIssuances()->find($issuanceId);
        if (! $issuance) {
            throw ValidationException::withMessages(['so_issuance_id' => 'Choose a released Special Order from Official Issuances.']);
        }

        $r->forceFill([
            'so_source' => DelegationRequest::SO_ISSUANCE, 'so_issuance_id' => $issuance->id,
            'so_number' => $this->numberOf($issuance), 'so_title' => $issuance->title, 'so_date' => $issuance->released_at?->toDateString(),
        ])->save();
    }

    private function attachUpload(DelegationRequest $r, array $so): void
    {
        $errors = [];
        $number = trim((string) ($so['number'] ?? ''));
        $date = trim((string) ($so['date'] ?? ''));
        if ($number === '') {
            $errors['so_number'][] = 'Enter the Special Order number.';
        }
        if ($date === '' || strtotime($date) === false) {
            $errors['so_date'][] = 'Enter the Special Order date.';
        }

        [$bytes, $mime, $error] = $this->decode((string) ($so['file'] ?? ''));
        if ($error) {
            $errors['so_file'][] = $error;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $path = sprintf('delegation-so/%d/%s-%s.%s', now()->year, $r->request_no, substr(sha1($bytes), 0, 12), self::MIME_EXT[$mime]);
        Storage::disk('s3')->put($path, $bytes);

        $r->forceFill([
            'so_source' => DelegationRequest::SO_UPLOAD, 'so_number' => $number, 'so_date' => date('Y-m-d', strtotime($date)),
            'so_file_path' => $path, 'so_file_name' => Str::limit(basename((string) ($so['filename'] ?? 'special-order.'.self::MIME_EXT[$mime])), 200, ''),
            'so_file_mime' => $mime, 'so_file_size' => strlen($bytes),
        ])->save();
    }

    /** @return array{0:string,1:string,2:?string} bytes, mime, error */
    private function decode(string $dataUri): array
    {
        $b64 = str_contains($dataUri, ',') ? explode(',', $dataUri, 2)[1] : $dataUri;
        $bytes = $b64 === '' ? false : base64_decode($b64, true);
        if ($bytes === false || $bytes === '') {
            return ['', '', 'Attach the scanned Special Order (PDF, JPG or PNG).'];
        }
        if (strlen($bytes) > (int) config('delegation.max_scan_mb', 10) * 1024 * 1024) {
            return ['', '', 'The scan is larger than '.config('delegation.max_scan_mb', 10).' MB.'];
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset(self::MIME_EXT[$mime])) {
            return ['', '', 'The scan must be a PDF, JPG or PNG file.'];
        }

        return [$bytes, $mime, null];
    }

    private function soIssuances()
    {
        return Issuance::where('status', 'released')->where('type', config('delegation.so_issuance_type', 'SO'));
    }

    private function numberOf(Issuance $i): string
    {
        return (string) ($i->reference_number ?: $i->control_number);
    }
}
