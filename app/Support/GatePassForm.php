<?php

namespace App\Support;

/**
 * Which revision of the controlled form PSHS-00-F-HRU-16 (Assignment Slip / Employee Gate Pass) a gate pass
 * is printed on. The revision is stamped on the pass (gatepass.form_rev) when it is filed: passes filed
 * before Rev2 went live carry 'rev1' (backfilled by migration); every pass filed afterwards is 'rev2'.
 * A pass with no stamp predates Rev2, so it reads as Rev1.
 */
class GatePassForm
{
    public const REV1 = 'rev1';
    public const REV2 = 'rev2';

    public const REV1_FOOTER = 'PSHS-00-F-HRU-16-Ver02-Rev1-10/18/20';
    public const REV2_FOOTER = 'PSHS-00-F-HRU-16-Ver02-Rev2-10/25/26';

    /** @return array{rev: string, footer: string, view: string} */
    public static function forRevision(?string $formRev): array
    {
        if ($formRev === self::REV2) {
            return ['rev' => self::REV2, 'footer' => self::REV2_FOOTER, 'view' => 'hr.gatepass_pdf_rev2'];
        }

        return ['rev' => self::REV1, 'footer' => self::REV1_FOOTER, 'view' => 'hr.gatepass_pdf_rev1'];
    }
}
