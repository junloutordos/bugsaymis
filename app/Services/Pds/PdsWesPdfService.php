<?php

namespace App\Services\Pds;

use App\Models\Pds;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Mpdf\Mpdf;

/**
 * The Work Experience Sheet (attachment to CS Form No. 212) as a PDF, laid out like the CSC form: one bordered box with a
 * grey title bar and the instructions band, plain bullet entries separated by rules, and the signature over printed name
 * outside the box. Entries are listed most recent first (a current "Present" job on top), as the CSC instructions require.
 *
 * Long entries split between bullets (one table row per bullet) rather than being scaled down, and long unbroken text gets
 * break points so it wraps. A current digital signature is placed on the signature line with its signing date and a small
 * verification QR; an unsigned or edited-since-signing PDS prints a blank line and date for a wet-ink signature.
 */
final class PdsWesPdfService
{
    /** Longest run of non-space characters allowed before a zero-width break point is inserted. */
    private const BREAK_AFTER = 28;

    /** Entries estimated taller than this split across pages; shorter ones are kept on one page (usable page height is about 265 mm). */
    private const KEEP_TOGETHER_MM = 190;

    /** Sort key of an end date that means "still in this job". */
    private const PRESENT = 99999999;

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /**
     * @param array|null $signature payload from PdsSigningService::signaturePayload() (null = unsigned or changed)
     */
    public function html(Pds $pds, ?array $signature = null, bool $pageNumbers = false): string
    {
        $info = $pds->personalInfo;

        return view('pds.wes_pdf', [
            'fullName' => $this->fullName($info?->first_name, $info?->middle_name, $info?->surname),
            'entries' => $this->mostRecentFirst($pds->workExperienceSheets)->map(fn ($w) => $this->entry($w))->values()->all(),
            'sign' => $this->signBlock($signature),
            'pageNumbers' => $pageNumbers,
        ])->render();
    }

    public function pdf(Pds $pds, ?array $signature = null): string
    {
        $mpdf = $this->render($pds, $signature, false);
        if ($mpdf->page > 1) {
            // Page numbers are not part of the CSC form; they are added only when the sheet runs onto more than one page.
            $mpdf = $this->render($pds, $signature, true);
        }

        return $mpdf->Output('', 'S');
    }

    private function render(Pds $pds, ?array $signature, bool $pageNumbers): Mpdf
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'P', 'tempDir' => sys_get_temp_dir(),
            'margin_left' => 16, 'margin_right' => 16, 'margin_top' => 14, 'margin_bottom' => 16,
            'margin_header' => 6, 'margin_footer' => 7, 'default_font' => 'freesans', 'default_font_size' => 10,
        ]);
        $mpdf->SetTitle('Work Experience Sheet — '.trim(($pds->personalInfo?->surname ?? '').', '.($pds->personalInfo?->first_name ?? ''), ', '));
        $mpdf->SetAuthor('PSHS-CRC MIS');
        $mpdf->shrink_tables_to_fit = 0;
        $mpdf->WriteHTML($this->html($pds, $signature, $pageNumbers));

        return $mpdf;
    }

    /**
     * Most recent first: a current job ("Present") on top, then by end date, then start date. When a date cannot be read,
     * the entry keeps the order it was saved in (newest saved first) and goes after the dated ones.
     */
    private function mostRecentFirst(Collection $sheets): Collection
    {
        $keyed = $sheets->map(function ($w) {
            $start = $this->dateKey((string) $w->from_date);
            $end = $this->dateKey((string) $w->to_date) ?? $start;

            return ['w' => $w, 'end' => $end, 'start' => $start ?? 0, 'id' => (int) $w->id];
        });

        return $keyed->sort(function ($a, $b) {
            if (($a['end'] === null) !== ($b['end'] === null)) {
                return $a['end'] === null ? 1 : -1;
            }

            return [$b['end'], $b['start'], $b['id']] <=> [$a['end'], $a['start'], $a['id']];
        })->pluck('w')->values();
    }

    /** Sortable yyyymmdd for the free-text dates people type ("Present", "2019", "June 2019", "11 February 2011", "02/11/2011"); null when unreadable. */
    private function dateKey(string $text): ?int
    {
        $s = strtolower(trim($text));
        if ($s === '') {
            return null;
        }
        if (preg_match('/\b(present|current|currently|to date|todate|up to date|ongoing|now)\b/', $s)) {
            return self::PRESENT;
        }
        if (preg_match('/\b((?:19|20)\d{2})-(\d{1,2})-(\d{1,2})\b/', $s, $m)) {
            return (int) $m[1] * 10000 + (int) $m[2] * 100 + (int) $m[3];
        }
        if (preg_match('/\b(\d{1,2})[\/.-](\d{1,2})[\/.-]((?:19|20)\d{2})\b/', $s, $m)) {
            [$mo, $d] = (int) $m[1] > 12 ? [(int) $m[2], (int) $m[1]] : [(int) $m[1], (int) $m[2]]; // mm/dd/yyyy as on the PDS
            return (int) $m[3] * 10000 + $mo * 100 + $d;
        }
        if (! preg_match('/\b((?:19|20)\d{2})\b/', $s, $y)) {
            return null;
        }
        $rest = str_replace($y[1], ' ', $s);
        $month = 0;
        if (preg_match('/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\b/', $rest, $mm)) {
            $month = self::MONTHS[$mm[1]];
        }
        $day = preg_match('/\b(\d{1,2})\b/', $rest, $dd) && (int) $dd[1] >= 1 && (int) $dd[1] <= 31 ? (int) $dd[1] : 0;

        return (int) $y[1] * 10000 + $month * 100 + $day;
    }

    /** @return array{duration:string,position:string,office:string,supervisor:string,agency:string,accomplishments:list<string>,duties:list<string>,keep:bool} all text values HTML-safe */
    private function entry($w): array
    {
        $from = trim((string) $w->from_date);
        $to = trim((string) $w->to_date);

        $accomplishments = $this->items($w->accomplishments);
        $duties = $this->items($w->summary_of_duties);
        $agency = $this->text($w->agency_organization_location);
        $position = $this->text($w->position);
        $office = $this->text($w->office_unit);

        return [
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
     * Rough rendered height (mm) of an entry. mPDF shrinks a page-break-inside:avoid table that is taller than a page
     * instead of splitting it, so only entries that comfortably fit on one page are kept together.
     */
    private function estimateMm(string $position, string $office, string $agency, array $accomplishments, array $duties): float
    {
        $lines = fn (string $html, int $perLine) => max(1, (int) ceil(mb_strlen(strip_tags(str_replace('<br>', "\n", $html))) / $perLine));
        $mm = 8 + 5 * 5.5 + 2 * 8; // padding + the five fixed lines + the two section lines
        $mm += ($lines($position, 95) + $lines($office, 85) + $lines($agency, 60) - 3) * 4.6;
        foreach ([...$accomplishments, ...$duties] as $item) {
            $mm += $lines($item, 100) * 4.6 + 1.5;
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
