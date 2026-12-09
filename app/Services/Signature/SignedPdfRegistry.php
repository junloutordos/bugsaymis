<?php

namespace App\Services\Signature;

use App\Models\DigitalSignature;
use App\Models\IssuedPdf;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Facades\Log;

/**
 * Remembers the SHA-256 of every signed PDF the system hands out, sealed with the signing key, so that a PDF
 * someone holds can later be checked byte for byte. Only hashes are stored, never the files.
 *
 * Registering must never break a download: a failure is logged and swallowed.
 */
class SignedPdfRegistry
{
    public function __construct(private DigitalSignatureService $svc) {}

    /**
     * Called by whatever builds a signature QR / verification footer: "the PDF being produced in this request is
     * about this signed document". The CaptureSignedPdfs middleware then fingerprints the PDF it sends back.
     */
    public static function tag(string $signableType, int $signableId): void
    {
        $tags = request()->attributes->get('signed_pdf.tags', []);
        $tags[$signableType.'#'.$signableId] = [$signableType, $signableId];
        request()->attributes->set('signed_pdf.tags', $tags);
    }

    /** Same, for generators that print a /verify/doc/{type}/{id} QR: resolves the type to the signed model. */
    public static function tagDocument(string $docType, int $id): void
    {
        if ($docType === 'alp-class-list') {
            self::tag('alp-class-list', $id); // one class list per cycle; its signatures are the members'

            return;
        }
        $type = \App\Http\Controllers\DocumentVerificationController::DOC_CONFIGS[$docType]['signable_type'] ?? null;
        if ($type) {
            self::tag($type, $id);
        }
    }

    /** Same, for generators that only hold a signature's verification token. */
    public static function tagToken(string $verificationToken): void
    {
        $sig = DigitalSignature::where('verification_token', $verificationToken)->first(['signable_type', 'signable_id']);
        if ($sig && $sig->signable_id) {
            self::tag($sig->signable_type, (int) $sig->signable_id);
        }
    }

    /**
     * For PDFs built outside an HTTP response (queued jobs that email or store them): runs the builder, then
     * fingerprints the file for every signed document the builder tagged. Tags are cleared first so one job's
     * documents never leak into the next file built by the same worker.
     */
    public static function capture(callable $build): string
    {
        request()->attributes->set('signed_pdf.tags', []);
        $bytes = $build();
        $registry = app(self::class);
        foreach (self::tags() as [$type, $id]) {
            $registry->issued($bytes, $type, $id);
        }
        request()->attributes->set('signed_pdf.tags', []);

        return $bytes;
    }

    /** @return array<int, array{0: string, 1: int}> */
    public static function tags(): array
    {
        return array_values(request()->attributes->get('signed_pdf.tags', []));
    }

    /**
     * The one-line hook for PDF generators: registers the finished file when its document carries a digital
     * signature, and hands the bytes straight back so it can wrap the return value.
     */
    public function issued(string $bytes, string $signableType, int $signableId): string
    {
        if ($this->hasSignatures($signableType, $signableId)) {
            $this->register($bytes, $signableType, $signableId);
        }

        return $bytes;
    }

    public function hasSignatures(string $signableType, int $signableId): bool
    {
        if ($signableType === 'alp-class-list') {
            $members = \App\Models\ALP\AlpMembership::where('alp_program_cycle_id', $signableId)->pluck('id');

            return $members->isNotEmpty() && DigitalSignature::signedByStudents()
                ->where('signable_type', \App\Models\ALP\AlpMembership::class)->whereIn('signable_id', $members)->exists();
        }

        return DigitalSignature::where('signable_type', $signableType)->where('signable_id', $signableId)->exists();
    }

    public function register(string $bytes, string $signableType, int $signableId, ?int $issuedBy = null, ?\Illuminate\Support\Carbon $issuedAt = null): ?IssuedPdf
    {
        try {
            $sha = hash('sha256', $bytes);
            $existing = IssuedPdf::where(['sha256' => $sha, 'signable_type' => $signableType, 'signable_id' => $signableId])->first();
            if ($existing) {
                return $existing;
            }

            $issuedAt ??= now();
            [$seal, $sealType] = $this->svc->seal($this->message($sha, $signableType, $signableId, $issuedAt->format('Y-m-d H:i:s')));

            return IssuedPdf::create([
                'sha256' => $sha, 'signable_type' => $signableType, 'signable_id' => $signableId,
                'signature_count' => DigitalSignature::where('signable_type', $signableType)->where('signable_id', $signableId)->count(),
                'size_bytes' => strlen($bytes), 'issued_by' => $issuedBy ?? auth()->id(),
                'issued_at' => $issuedAt, 'seal_type' => $sealType, 'seal' => $seal,
            ]);
        } catch (\Throwable $e) {
            Log::error('Signed PDF could not be registered', ['type' => $signableType, 'id' => $signableId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @return array{state: string, issued_at: ?\Illuminate\Support\Carbon, older_than_latest_signature: bool, document_has_records?: bool}
     *   state: official | official_other_document | not_official | unreadable
     */
    public function check(string $bytes, string $signableType, int $signableId): array
    {
        if (! str_starts_with($bytes, '%PDF')) {
            return ['state' => 'unreadable', 'issued_at' => null, 'older_than_latest_signature' => false];
        }

        $sha = hash('sha256', $bytes);
        $rows = IssuedPdf::where('sha256', $sha)->get();
        $row = $rows->first(fn (IssuedPdf $r) => $r->signable_type === $signableType && (int) $r->signable_id === $signableId);
        $other = $row ?: $rows->first();

        // A row only counts when its seal is intact: a hash inserted by hand into the table is not an official copy.
        $genuine = fn (?IssuedPdf $r) => $r && $this->svc->sealIsValid(
            $this->message($r->sha256, $r->signable_type, (int) $r->signable_id, $r->issued_at->format('Y-m-d H:i:s')), $r->seal, $r->seal_type,
        );

        if ($genuine($row)) {
            $now = DigitalSignature::where('signable_type', $signableType)->where('signable_id', $signableId)->count();

            return ['state' => 'official', 'issued_at' => $row->issued_at, 'older_than_latest_signature' => $row->signature_count < $now];
        }
        if ($row === null && $genuine($other)) {
            return ['state' => 'official_other_document', 'issued_at' => $other->issued_at, 'older_than_latest_signature' => false];
        }

        return [
            'state' => 'not_official', 'issued_at' => null, 'older_than_latest_signature' => false,
            // false = Atlas has never recorded a copy of this document, so the file may simply predate the registry.
            'document_has_records' => IssuedPdf::where('signable_type', $signableType)->where('signable_id', $signableId)->exists(),
        ];
    }

    private function message(string $sha, string $type, int $id, string $issuedAt): string
    {
        return "issued-pdf|{$sha}|{$type}|{$id}|{$issuedAt}";
    }
}
