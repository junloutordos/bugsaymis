<?php

namespace App\Services;

use App\Models\Division;
use App\Models\User;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Renders the General Services QMS forms (GSM-01/02/03/09/14) to PDF with mPDF and
 * streams them inline — same approach as ITJobRequestPdfService.
 *
 * Controllers pass the per-stage DigitalSignature map they already build with
 * SignsDocuments::loadSigsForPrint(); this service turns it into uniform "signer"
 * arrays for the templates and attaches the verification footer.
 */
class GsuFormPdfService
{
    private ?User $fadChief = null;

    public function __construct(private DigitalSignatureService $sigService)
    {
    }

    // ── Rendering ────────────────────────────────────────────────────────────

    public function render(string $view, array $data, string $title, string $format = 'A4'): string
    {
        $prevMemory = ini_get('memory_limit');
        ini_set('memory_limit', '256M');

        $html = view($view, $data)->render();

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => $format,
            'margin_left'   => 12,
            'margin_right'  => 12,
            'margin_top'    => 10,
            'margin_bottom' => 8,
            'tempDir'       => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle($title);

        // Base64 signature images can exceed PHP's default pcre.backtrack_limit.
        $prevBacktrack = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) (10 * 1000 * 1000));
        $mpdf->WriteHTML($html);
        ini_set('pcre.backtrack_limit', (string) $prevBacktrack);

        $bytes = $mpdf->Output('', 'S');
        ini_set('memory_limit', $prevMemory);

        return $bytes;
    }

    public function stream(string $view, array $data, string $title, string $filename, string $format = 'A4'): StreamedResponse
    {
        $bytes = $this->render($view, $data, $title, $format);

        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Content-Length'      => strlen($bytes),
        ]);
    }

    // ── Signature helpers ────────────────────────────────────────────────────

    /**
     * Uniform "Digitally Signed Document" footer data (QR + count), or null when
     * the document carries no digital signatures yet.
     */
    public function footer(string $signableType, int $signableId, string $verifyUrl): ?array
    {
        return $this->sigService->documentFooter($signableType, $signableId, $verifyUrl);
    }

    /**
     * Build a template-ready signer for one stage.
     *
     * @param  array      $sigs          result of loadSigsForPrint()
     * @param  string     $stage         e.g. 'submission', 'dc_approval', 'fad_approval'
     * @param  User|null  $fallback      expected signer, used for name/position and — when
     *                                   $reached is true — the legacy (non-digital) signature image
     * @param  bool       $reached       the workflow has passed this stage (legacy requests approved
     *                                   before digital signatures existed still show their image)
     * @return array{uri:?string,name:string,position:string,signed_at:mixed,historical:bool}
     */
    public function signer(array $sigs, string $stage, ?User $fallback = null, bool $reached = false): array
    {
        $entry = $sigs[$stage] ?? null;

        if ($entry) {
            $signerUser = $entry['sig']->signer ?? $fallback;
            $uri = $entry['uri'] ?? null;
            if (! $uri && $signerUser) {
                $uri = $this->sigService->getSignatureDataUri($signerUser);
            }

            return [
                'uri'        => $uri,
                'name'       => (string) ($entry['name'] ?? $signerUser?->name ?? ''),
                'position'   => (string) ($signerUser?->position ?? ''),
                'signed_at'  => $entry['signed_at'] ?? null,
                'historical' => (bool) ($entry['sig']->metadata['backfilled'] ?? false),
            ];
        }

        return [
            'uri'        => ($reached && $fallback) ? $this->sigService->getSignatureDataUri($fallback) : null,
            'name'       => $reached ? (string) ($fallback?->name ?? '') : '',
            'position'   => $reached ? (string) ($fallback?->position ?? '') : '',
            'signed_at'  => null,
            'historical' => false,
        ];
    }

    /**
     * Approval ticks for the "Approved / Disapproved" blanks on the GSU forms.
     *
     * @return array{dc_approved:bool,dc_disapproved:bool,fad_approved:bool,fad_disapproved:bool}
     */
    public function approvalMarks(array $sigs, ?string $status): array
    {
        $status   = (string) $status;
        $declined = stripos($status, 'declined') !== false;

        $dcApproved = isset($sigs['dc_approval']) || in_array($status, [
            'Pending FAD Approval', 'Pending GSU Approval', 'Division Chief Approved', 'GSU Approved',
            'FAD Approved', 'Approved', 'OCD Approved', 'Completed', 'Rated',
        ], true);

        $fadApproved = isset($sigs['fad_approval']) || in_array($status, [
            'FAD Approved', 'Approved', 'OCD Approved', 'Completed', 'Rated',
        ], true);

        return [
            'dc_approved'     => $dcApproved,
            'dc_disapproved'  => $declined && ! $dcApproved,
            'fad_approved'    => $fadApproved,
            'fad_disapproved' => $declined && $dcApproved && ! $fadApproved,
        ];
    }

    /** Head of the Finance & Administrative Division (fallback signer for legacy approvals). */
    public function fadChief(): ?User
    {
        if ($this->fadChief) {
            return $this->fadChief;
        }

        try {
            $division = Division::where(function ($q) {
                $q->where('division_name', 'Finance and Administrative Division')
                  ->orWhere('division_name', 'Finance & Administrative Division')
                  ->orWhereRaw('lower(division_name) like ?', ['%finance%admin%']);
            })->first();

            return $this->fadChief = $division?->divisionchief;
        } catch (\Throwable) {
            return null;
        }
    }
}
