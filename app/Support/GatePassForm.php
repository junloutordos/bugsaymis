<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Which revision of the controlled form PSHS-00-F-HRU-16 (Assignment Slip / Employee Gate Pass)
 * a gate pass is printed on. The revision follows the gate pass date, not the day it is printed,
 * so a pass filed under Rev1 always reprints on Rev1.
 */
class GatePassForm
{
    /** First gate pass date that uses Rev2. Passes dated on or before the day before use Rev1. */
    public const REV2_EFFECTIVE = '2026-10-26';

    public const REV1_FOOTER = 'PSHS-00-F-HRU-16-Ver02-Rev1-10/18/20';
    public const REV2_FOOTER = 'PSHS-00-F-HRU-16-Ver02-Rev2-10/25/26';

    /** @return array{rev: string, footer: string, view: string} */
    public static function forDate(?string $gatepassDate): array
    {
        $date = null;
        $value = trim((string) $gatepassDate);
        if ($value !== '') {
            try {
                $date = Carbon::parse($value)->startOfDay();
            } catch (\Throwable) {
                $date = null;
            }
        }

        if ($date !== null && $date->lt(Carbon::parse(self::REV2_EFFECTIVE)->startOfDay())) {
            return ['rev' => 'rev1', 'footer' => self::REV1_FOOTER, 'view' => 'hr.gatepass_pdf_rev1'];
        }

        return ['rev' => 'rev2', 'footer' => self::REV2_FOOTER, 'view' => 'hr.gatepass_pdf_rev2'];
    }
}
