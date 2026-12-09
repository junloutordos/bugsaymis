<?php

namespace App\Services\HR;

use App\Models\DigitalSignature;
use App\Models\GatePass;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Support\GatePassForm;
use App\Support\OnePageFitter;
use Illuminate\Support\Facades\DB;
use Mpdf\Mpdf;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Renders the Assignment Slip / Employee Gate Pass (PSHS-00-F-HRU-16) as a one-page PDF on the form
 * revision in force on the pass date (see GatePassForm): the slip on the upper half, the Certificate of
 * Appearance on the lower half.
 */
class GatePassPdfService
{
    /**
     * Everything a template needs. Returns null-safe blocks:
     *   unit_head / approver / requester => ['name', 'position', 'uri', 'signed_at'] (uri/signed_at null when unsigned)
     */
    public static function viewData(int $id): array
    {
        $row = GatePass::query()
            ->leftJoin('users', DB::raw('CAST(users.badge_id AS CHAR)'), '=', DB::raw('CAST(gatepass.badgeNumber AS CHAR)'))
            ->select('gatepass.*', 'users.id as requester_id', 'users.name as name', 'users.position as position', 'users.division_id as requester_division_id')
            ->where('gatepass.id', $id)
            ->first();
        abort_if(! $row, 404);

        $sigService = app(DigitalSignatureService::class);
        $sigs = DigitalSignature::with('signer')
            ->where('signable_type', GatePass::class)
            ->where('signable_id', $id)
            ->orderBy('signed_at')
            ->get()
            ->keyBy(fn ($s) => $s->metadata['stage'] ?? '');

        $block = function (?string $stage, ?User $fallback = null) use ($sigs, $sigService): array {
            $sig = $stage ? $sigs->get($stage) : null;
            $who = $sig?->signer ?? $fallback;

            return [
                'name'      => $who?->name,
                'position'  => $who?->position,
                'uri'       => $sig?->signer ? $sigService->getSignatureDataUri($sig->signer) : null,
                'signed'    => $sig !== null,
                'signed_at' => $sig?->signed_at?->toIso8601String(),
            ];
        };

        // The slip's printed authorities (shown under the signature line even before they sign).
        $divisionChief = null;
        if ($row->requester_division_id) {
            $chiefId = DB::table('divisions')->where('id', $row->requester_division_id)->value('division_chief_id');
            $divisionChief = $chiefId ? User::find($chiefId) : null;
        }
        $directorId = DB::table('divisions')->where('division_name', 'Office of the Campus Director')->value('division_chief_id');
        $director = $directorId ? User::find($directorId) : null;
        $unitHead = ! empty($row->unit_head_id ?? null) ? User::find($row->unit_head_id) : null;

        // "Approved" is signed by the Campus Director (a Division Chief's own request, or the legacy flow) or,
        // for everyone else, the Division Chief. Whoever actually signed wins; otherwise the expected authority.
        $approverStage = $sigs->has('ocd_approval') ? 'ocd_approval' : 'dc_approval';
        $requesterIsChief = $divisionChief && (int) $divisionChief->id === (int) ($row->requester_id ?? 0);
        $approverFallback = ($divisionChief && ! $requesterIsChief) ? $divisionChief : $director;

        $type = trim((string) $row->gatepass_type);
        $verifyUrl = route('document.verify.doc', ['type' => 'gatepass', 'id' => $id]);
        \App\Services\Signature\SignedPdfRegistry::tagDocument('gatepass', (int) $id);

        return [
            'row'       => $row,
            'form'      => GatePassForm::forRevision($row->form_rev ?? null),
            'type'      => $type === 'Office Time' ? 'Official Time' : $type,
            'requester' => $block('submission', null) + ['label_name' => $row->name],
            'unit_head' => $block('uh_approval', $unitHead),
            'approver'  => $block($approverStage, $approverFallback),
            // Rev1 prints these two blocks under their own labels.
            'dc'        => $block('dc_approval', $divisionChief),
            'ocd'       => $block('ocd_approval', $director),
            'sig_count' => $sigs->filter(fn ($s, $k) => $k !== '')->count(),
            'qrSvg'     => base64_encode(QrCode::format('svg')->size(120)->margin(1)->generate($verifyUrl)),
            'verifyUrl' => $verifyUrl,
        ];
    }

    /** PDF bytes for the gate pass. */
    public static function render(int $id): string
    {
        $data = self::viewData($id);
        $html = view($data['form']['view'], $data)->render();

        $makeMpdf = function (): Mpdf {
            $mpdf = new Mpdf([
                'mode'              => 'utf-8',
                'format'            => 'A4',
                'orientation'       => 'P',
                'margin_left'       => 8,
                'margin_right'      => 8,
                'margin_top'        => 8,
                'margin_bottom'     => 8,
                'default_font'      => 'Arial',
                'default_font_size' => 9,
                'tempDir'           => sys_get_temp_dir(),
            ]);
            $mpdf->SetTitle('Gate Pass');
            $mpdf->SetCreator(config('app.name'));

            return $mpdf;
        };

        return OnePageFitter::render($makeMpdf, $html, null, 'gatepass');
    }
}
