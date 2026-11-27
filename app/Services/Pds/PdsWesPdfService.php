<?php

namespace App\Services\Pds;

use App\Models\Pds;
use Carbon\Carbon;
use Mpdf\Mpdf;

/**
 * The Work Experience Sheet (attachment to CS Form No. 212) as a PDF.
 *
 * Entries are tables, so a long entry splits across pages with its header row repeated instead of being cut mid-box.
 * Long unbroken text (URLs, run-together words) gets break points so it wraps inside its cell.
 * When the PDS carries a current digital signature the signature block shows the owner's signature, a verification QR
 * and the signing date; an unsigned or edited-since-signing PDS prints a blank line for a wet-ink signature.
 */
final class PdsWesPdfService
{
    /** Longest run of non-space characters allowed before a zero-width break point is inserted. */
    private const BREAK_AFTER = 28;

    /** Entries estimated taller than this split across pages; shorter ones are kept on one page (usable page height is about 255 mm). */
    private const KEEP_TOGETHER_MM = 185;

    /**
     * @param array|null $signature payload from PdsSigningService::signaturePayload() (null = unsigned or changed)
     */
    public function html(Pds $pds, ?array $signature = null): string
    {
        $info = $pds->personalInfo;
        $entries = $pds->workExperienceSheets->values()->map(fn ($w, $i) => $this->entry($w, $i + 1))->all();

        return view('pds.wes_pdf', [
            'fullName' => $this->fullName($info?->first_name, $info?->middle_name, $info?->surname),
            'entries' => $entries,
            'sign' => $this->signBlock($signature),
            'generatedAt' => Carbon::now('Asia/Manila')->format('F j, Y · g:i A'),
        ])->render();
    }

    public function pdf(Pds $pds, ?array $signature = null): string
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'P', 'tempDir' => sys_get_temp_dir(),
            'margin_left' => 16, 'margin_right' => 16, 'margin_top' => 22, 'margin_bottom' => 20,
            'margin_header' => 8, 'margin_footer' => 8, 'default_font' => 'freesans', 'default_font_size' => 9.5,
        ]);
        $mpdf->SetTitle('Work Experience Sheet — '.trim(($pds->personalInfo?->surname ?? '').', '.($pds->personalInfo?->first_name ?? ''), ', '));
        $mpdf->SetAuthor('PSHS-CRC MIS');
        $mpdf->shrink_tables_to_fit = 0;
        $mpdf->WriteHTML($this->html($pds, $signature));

        return $mpdf->Output('', 'S');
    }

    /** @return array{no:int,duration:string,position:string,office:string,supervisor:string,agency:string,accomplishments:list<string>,duties:list<string>,keep:bool} all text values HTML-safe */
    private function entry($w, int $no): array
    {
        $from = trim((string) $w->from_date);
        $to = trim((string) $w->to_date);

        $accomplishments = $this->items($w->accomplishments);
        $duties = $this->items($w->summary_of_duties);
        $agency = $this->text($w->agency_organization_location);
        $position = $this->text($w->position);
        $office = $this->text($w->office_unit);

        return [
            'no' => $no,
            'duration' => $this->text($from !== '' && $to !== '' ? $from.' – '.$to : $from.$to),
            'position' => $position,
            'office' => $office,
            'supervisor' => $this->text($w->immediate_supervisor),
            'agency' => $agency,
            'accomplishments' => $accomplishments,
            'duties' => $duties,
            'keep' => $this->estimateMm($position, $office, $agency, $accomplishments, $duties) <= self::KEEP_TOGETHER_MM,
        ];
    }

    /**
     * Rough rendered height (mm) of an entry card. mPDF shrinks a page-break-inside:avoid table that is taller than a page
     * instead of splitting it, so only entries that comfortably fit on one page are kept together.
     */
    private function estimateMm(string $position, string $office, string $agency, array $accomplishments, array $duties): float
    {
        $lines = fn (string $html, int $perLine) => max(1, (int) ceil(mb_strlen(strip_tags(str_replace('<br>', "\n", $html))) / $perLine));
        $mm = 12 + 5 * 6.5 + 2 * 9; // header strip + the five fixed rows + two section titles
        $mm += ($lines($position, 70) + $lines($office, 70) + $lines($agency, 70) - 3) * 4.6;
        foreach ([...$accomplishments, ...$duties] as $item) {
            $mm += $lines($item, 105) * 4.6 + 1;
        }

        return $mm;
    }

    /** @return list<string> */
    private function items(mixed $list): array
    {
        $out = [];
        foreach ((array) $list as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = $this->text($item);
            }
        }

        return $out;
    }

    /**
     * Escape, add break points to very long words, keep the writer's line breaks.
     * A zero-width space (not a soft hyphen) is used: mPDF sizes a column from its longest unbreakable string and,
     * if that is wider than the page, scales the whole table (and its font) down. Soft hyphens did not prevent that.
     */
    private function text(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $value = preg_replace('/\S{'.self::BREAK_AFTER.'}(?=\S)/u', "$0\u{200B}", $value) ?? $value;

        return nl2br(e($value), false);
    }

    private function fullName(?string $first, ?string $middle, ?string $surname): string
    {
        $mi = trim((string) $middle) !== '' ? mb_strtoupper(mb_substr(trim((string) $middle), 0, 1)).'.' : '';

        return trim(mb_strtoupper(trim(implode(' ', array_filter([trim((string) $first), $mi, trim((string) $surname)])))));
    }

    /** @return array{signed:bool,ink:?string,qr:?string,date:string,stamp:?string,url:?string} */
    private function signBlock(?array $signature): array
    {
        if (! $signature) {
            return ['signed' => false, 'ink' => null, 'qr' => null, 'date' => '', 'stamp' => null, 'url' => null];
        }
        $ink = null;
        if (! empty($signature['image_data_uri']) && preg_match('#^data:image/\w+;base64,(.+)$#s', $signature['image_data_uri'], $m)) {
            $ink = $this->pngKeepingAlpha(base64_decode($m[1]));
        }
        $signedOn = Carbon::createFromFormat('d/m/Y', (string) $signature['signed_date'], 'Asia/Manila');

        return [
            'signed' => true,
            'ink' => $ink ? 'data:image/png;base64,'.base64_encode($ink) : null,
            'qr' => 'data:image/png;base64,'.base64_encode(PdsQr::png($signature['url'])),
            'date' => $signedOn ? $signedOn->format('F d, Y') : '',
            'stamp' => $signature['signed_at'] ?? null,
            'url' => $this->text((string) $signature['url']), // HTML-safe, with break points for the long token
        ];
    }

    /** Re-encode as PNG so mPDF keeps a transparent signature transparent instead of drawing a black box. */
    private function pngKeepingAlpha(string $binary): ?string
    {
        $im = @imagecreatefromstring($binary);
        if (! $im) {
            return null;
        }
        imagealphablending($im, false);
        imagesavealpha($im, true);
        ob_start();
        imagepng($im);
        $out = ob_get_clean();
        imagedestroy($im);

        return $out ?: null;
    }
}
