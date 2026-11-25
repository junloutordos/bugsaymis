<?php

namespace App\Services\Pds;

use App\Services\Pds\PdsTemplateMap as M;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Renders the filled CS Form 212 (2026) as HTML, one A4 page per sheet, straight from the template's own geometry
 * (merged cells, column widths, row heights, fills, borders, fonts) — so the print and PDF match the official form.
 * Tables only + inline CSS: it must work in mPDF as well as in a browser.
 */
final class PdsSheetHtml
{
    /** @var array<int,true> rows that take part in a rowspan on the sheet being rendered */
    private array $spanRows = [];

    /** @var array<string,array<string,array{on:bool,label:string}>> checkbox cells of the sheet being rendered, by sheet name */
    private array $checkCells = [];

    /** PDF only: extra vertical stretch for rows that are not part of a rowspan (mPDF collapses the others), and the height those rows add up to */
    private float $stretch = 1.0;
    private float $nonSpanMm = 0.0;

    private $book = null;
    private ?\WeakReference $bookForm = null;

    private const PAGE_W_MM = 194.0;
    private const PAGE_H_MM = 279.0;
    private const PX_MM = 0.2646;
    private const PT_MM = 0.3528;

    /** @return list<array{sheet:string,html:string,nonspan_mm:float,target_mm:float}> */
    public function pages(PdsForm $form, ?string $photoBinary = null, array $stretch = []): array
    {
        // the PDF path asks for the pages several times (measure, stretch, final): load and fill the workbook once per form
        if ($this->bookForm?->get() !== $form || $this->book === null) {
            $this->book = IOFactory::load(base_path(M::TEMPLATE_PATH));
            $this->fill($this->book, $form);
            $this->bookForm = \WeakReference::create($form);
        }
        $book = $this->book;

        $pages = [];
        foreach (M::SHEETS as $name) {
            if (in_array($name, $form->usedSheets, true)) {
                $this->stretch = (float) ($stretch[$name] ?? 1.0);
                $html = $this->sheet($book->getSheetByName($name), $name, $form, $photoBinary);
                $pages[] = ['sheet' => $name, 'html' => $html, 'nonspan_mm' => $this->nonSpanMm, 'target_mm' => self::PAGE_H_MM + 1.0];
            }
        }

        return $pages;
    }

    private function fill($book, PdsForm $form): void
    {
        // the template's dropdown-linked country cell holds a sample "4": blank unless the form has a country
        $book->getSheetByName('C1')->setCellValue(M::CITIZEN_COUNTRY, null);
        foreach ($form->cells as $sheetName => $cells) {
            $sheet = $book->getSheetByName($sheetName);
            foreach ($cells as $cell => $value) {
                $sheet->setCellValueExplicit($cell, $value, 's');
            }
        }
        $labels = $this->checkLabels();
        $this->checkCells = [];
        foreach ($form->checks as $sheetName => $cells) {
            foreach ($cells as $cell => $on) {
                $sheet = $book->getSheetByName($sheetName);
                // drawn by td(): a box glyph + label, aligned the same in every checkbox cell
                $this->checkCells[$sheetName][$cell] = ['on' => (bool) $on, 'label' => $labels[$sheetName][$cell] ?? ''];
            }
        }
    }

    /** Label printed beside each native checkbox (in Excel these are separate text boxes). */
    private function checkLabels(): array
    {
        $l = ['C1' => [M::CITIZEN_FILIPINO => 'Filipino', M::CITIZEN_DUAL => 'Dual Citizenship', M::CITIZEN_BY_BIRTH => 'by birth', M::CITIZEN_BY_NATURALIZATION => 'by naturalization'], 'C4' => []];
        foreach (M::SEX as $label => $cell) {
            $l['C1'][$cell] = $label;
        }
        foreach (M::CIVIL as $label => $cell) {
            $l['C1'][$cell] = $label === 'Others' ? 'Other/s:' : $label;
        }
        foreach (M::QUESTIONS as $q) {
            $l['C4'][$q['yes']] = 'YES';
            $l['C4'][$q['no']] = 'NO';
        }

        return $l;
    }

    private function sheet(Worksheet $sheet, string $name, PdsForm $form, ?string $photo): string
    {
        $area = $sheet->getPageSetup()->getPrintArea() ?: $sheet->calculateWorksheetDimension();
        $area = preg_replace('/^.*!/', '', $area);
        [[$c1, $r1], [$c2, $r2]] = Coordinate::rangeBoundaries(explode(',', $area)[0]);

        // merge origin => [colspan, rowspan], clipped to the print area and to visible rows; every other covered cell is skipped
        $origin = [];
        $covered = [];
        $this->spanRows = [];
        foreach ($sheet->getMergeCells() as $range) {
            [[$a, $b], [$c, $d]] = Coordinate::rangeBoundaries($range);
            [$a, $b, $c, $d] = [max($a, $c1), max($b, $r1), min($c, $c2), min($d, $r2)];
            if ($a > $c || $b > $d) {
                continue;
            }
            $visible = array_values(array_filter(range($b, $d), fn ($y) => $sheet->getRowDimension($y)->getVisible()));
            if (! $visible) {
                continue;
            }
            $b = $visible[0];
            $origin["$a:$b"] = [$c - $a + 1, count($visible)];
            if (count($visible) > 1) {
                foreach ($visible as $y) {
                    $this->spanRows[$y] = true;
                }
            }
            foreach ($visible as $y) {
                for ($x = $a; $x <= $c; $x++) {
                    if ($x !== $a || $y !== $b) {
                        $covered["$x:$y"] = true;
                    }
                }
            }
        }

        $colMm = [];
        $wTotal = 0.0;
        for ($c = $c1; $c <= $c2; $c++) {
            $cw = $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->getWidth();
            $colMm[$c] = (($cw > 0 ? $cw : 8.43) * 7 + 5) * self::PX_MM;
            $wTotal += $colMm[$c];
        }
        $rowMm = [];
        $hTotal = 0.0;
        for ($r = $r1; $r <= $r2; $r++) {
            $rh = $sheet->getRowDimension($r)->getRowHeight();
            $rowMm[$r] = ($rh > 0 ? $rh : 15) * self::PT_MM;
            $hTotal += $rowMm[$r];
        }
        $signed = $form->signature !== null;
        $signRows = [];
        if ($signed) {
            foreach (M::SIGN as $sn => $s) {
                if ($sn === $name) {
                    $signRows[(int) preg_replace('/\D/', '', $s['sig'])] = true;
                }
            }
            foreach ($signRows as $row => $_) {
                if ($name !== 'C4' && $rowMm[$row] < 14.0) {
                    $hTotal += 14.0 - $rowMm[$row];
                    $rowMm[$row] = 14.0;
                }
            }
        }
        // Width and height scale separately so the form fills the A4 print area edge to edge (equal left/right margins);
        // fonts follow the smaller factor so text is never stretched.
        $kx = self::PAGE_W_MM / $wTotal;
        $ky = self::PAGE_H_MM / $hTotal;
        $k = [$kx, $ky, min($kx, $ky)];

        $this->nonSpanMm = 0.0;
        $html = '<table class="pds" style="width:'.round($wTotal * $kx, 2).'mm;table-layout:fixed;border-collapse:collapse;border-spacing:0;margin:0 auto" align="center">';
        foreach ($colMm as $mm) {
            $html .= '<col style="width:'.round($mm * $kx, 2).'mm">';
        }
        for ($r = $r1; $r <= $r2; $r++) {
            if (! $sheet->getRowDimension($r)->getVisible()) {
                continue;
            }
            $rowH = $rowMm[$r] * $ky * (isset($this->spanRows[$r]) ? 1.0 : $this->stretch);
            if (! isset($this->spanRows[$r])) {
                $this->nonSpanMm += $rowMm[$r] * $ky;
            }
            $html .= '<tr style="height:'.round($rowH, 2).'mm">';
            for ($c = $c1; $c <= $c2; $c++) {
                if (isset($covered["$c:$r"])) {
                    continue;
                }
                [$cs, $rs] = $origin["$c:$r"] ?? [1, 1];
                if ($cs === 1 && $rs === 1) {
                    $cs += $this->spill($sheet, $c, $r, $c2, $covered, $origin, $colMm, $k);
                    for ($x = $c + 1; $x < $c + $cs; $x++) {
                        $covered["$x:$r"] = true;
                    }
                }
                $html .= $this->td($sheet, $name, $c, $r, min($cs, $c2 - $c + 1), $rs, $k, $form, $photo, [$c1, $r1, $c2, $r2]);
            }
            $html .= '</tr>';
        }

        return $html.'</table>';
    }

    /** Excel lets unwrapped, left-aligned text run over empty neighbouring cells; tables can't, so widen the cell instead. @return int extra columns */
    private function spill(Worksheet $sheet, int $c, int $r, int $c2, array $covered, array $origin, array $colMm, array $k): int
    {
        $st = $sheet->getStyle(Coordinate::stringFromColumnIndex($c).$r);
        $wrap = (bool) $st->getAlignment()->getWrapText();
        $h = $st->getAlignment()->getHorizontal();
        $size = (float) $st->getFont()->getSize();
        $text = $this->plain($sheet, $c, $r);
        if ($wrap || $text === '' || ! in_array($h, ['general', 'left'], true)) {
            return 0;
        }
        $need = mb_strlen($text) * $size * $k[2] * self::PT_MM * 0.5;
        $avail = $colMm[$c] * $k[0];
        $extra = 0;
        while ($avail < $need && $c + $extra + 1 <= $c2) {
            $x = $c + $extra + 1;
            if (isset($covered["$x:$r"]) || isset($origin["$x:$r"]) || $this->plain($sheet, $x, $r) !== '') {
                break;
            }
            $avail += $colMm[$x] * $k[0];
            $extra++;
        }

        return $extra;
    }

    private function plain(Worksheet $sheet, int $c, int $r): string
    {
        $v = $sheet->getCell(Coordinate::stringFromColumnIndex($c).$r)->getValue();
        $t = $v instanceof RichText ? $v->getPlainText() : (is_bool($v) ? '' : (string) ($v ?? ''));

        return trim($t);
    }

    private function td(Worksheet $sheet, string $name, int $c, int $r, int $cs, int $rs, array $k, PdsForm $form, ?string $photo, array $area): string
    {
        $coord = Coordinate::stringFromColumnIndex($c).$r;
        // Style objects are bound to the sheet's *active cell*: read every value now, before border() asks for other cells.
        $style = $sheet->getStyle($coord);
        $fillType = $style->getFill()->getFillType();
        $fillRgb = strtoupper(substr($style->getFill()->getStartColor()->getRGB(), -6));
        $fontName = $style->getFont()->getName();
        $fontSize = (float) $style->getFont()->getSize();
        $fontRgb = strtoupper(substr($style->getFont()->getColor()->getRGB(), -6));
        $bold = (bool) $style->getFont()->getBold();
        $italic = (bool) $style->getFont()->getItalic();
        $h = $style->getAlignment()->getHorizontal();
        $v = $style->getAlignment()->getVertical();
        $wrap = (bool) $style->getAlignment()->getWrapText();

        $chk = $this->checkCells[$name][$coord] ?? null;
        if ($chk) {
            [$fontRgb, $bold, $italic, $fontSize, $h, $v, $wrap] = ['000000', false, false, 8.0, 'left', 'center', false];
        }

        $css = [];
        if ($fillType === Fill::FILL_SOLID) {
            $css[] = 'background-color:#'.$fillRgb;
        }
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if ($b = $this->border($sheet, $side, $c, $r, $cs, $rs, $area)) {
                $css[] = "border-$side:$b";
            }
        }
        $solid = $fillType === Fill::FILL_SOLID && $fillRgb !== 'FFFFFF';
        $white = $fontRgb === 'FFFFFF';
        $hidden = $white && ! $solid;

        $value = $sheet->getCell($coord)->getValue();
        $text = $value instanceof RichText ? $value->getPlainText() : (string) ($value ?? '');
        if ($hidden || is_bool($value) || (in_array($value, [0, 1, '0', '1'], true) && $white)) {
            $text = '';
        }

        if ($chk) {
            $text = $chk['label'];
        }
        $wMm = $this->spanMm($sheet, $c, $cs, true) * $k[0];
        $hMm = $this->spanMm($sheet, $r, $rs, false) * $k[1];
        $size = $this->fit(trim($text), $fontSize * $k[2], $wMm - 1.4, $hMm, $wrap, $bold);
        if (trim($text) === '' && $rs === 1) {
            $size = min($size, max(1.0, $hMm / self::PT_MM / 1.2)); // an empty cell must not hold its row open: thin spacer rows would grow in the browser
        }

        $css[] = 'font-family:freesans,'.($fontName === 'Arial Narrow' ? "'Arial Narrow',arial" : 'arial').',sans-serif';
        $css[] = 'font-size:'.round($size, 2).'pt';
        $css[] = 'color:#'.$fontRgb;
        if ($bold || $fontName === 'Arial Black') {
            $css[] = 'font-weight:bold';
        }
        if ($fontName === 'Arial Black') {
            // no Arial Black font file in the browser or mPDF: a bold face plus a thin outline reads as extra-bold
            $css[] = '-webkit-text-stroke:0.45pt #'.$fontRgb;
            $css[] = 'text-outline:0.45pt #'.$fontRgb;
        }
        if ($italic) {
            $css[] = 'font-style:italic';
        }
        $css[] = 'text-align:'.(in_array($h, ['center', 'right', 'justify'], true) ? $h : ($h === 'centerContinuous' ? 'center' : 'left'));
        $css[] = 'vertical-align:'.($v === 'center' ? 'middle' : ($v === 'top' ? 'top' : 'bottom'));
        if ($rs === 1 && ! isset($this->spanRows[$r])) {
            $css[] = 'height:'.round($hMm * $this->stretch, 2).'mm'; // mPDF sizes rows from the cells, not from <tr>
        }
        $css[] = $chk ? 'padding:0 0.6mm 0 1.2mm;white-space:nowrap' : 'padding:0 0.6mm';
        $css[] = 'line-height:1.05';
        $css[] = $chk ? 'overflow:visible' : 'overflow:hidden';

        $inner = $this->text($text);
        if ($chk) {
            // box glyph larger than the label so it reads as a checkbox and sits on the same line in every cell
            $inner = '<span class="g" style="font-size:'.round($size * 1.5, 2).'pt;color:#000">'.($chk['on'] ? '☑' : '☐').'</span>'.($text === '' ? '' : '&nbsp;'.$inner);
        }

        // mPDF's row-height pass fails ("Undefined array key") on empty rowspan cells; a non-breaking space avoids it.
        $inner = $this->overlays($name, $coord, $inner, $form, $photo, $sheet, $c, $r, $cs, $rs, $k);

        if ($inner === '') {
            $inner = '&nbsp;';
        }

        return '<td'.($cs > 1 ? ' colspan="'.$cs.'"' : '').($rs > 1 ? ' rowspan="'.$rs.'"' : '').' style="'.implode(';', $css).'">'.$inner.'</td>';
    }

    /** Largest font size (<= $pt, >= 4.5) at which $text fits the box — Excel shrinks/wraps, mPDF would grow the row instead. */
    private function fit(string $text, float $pt, float $wMm, float $hMm, bool $wrap, bool $bold): float
    {
        $pt = max($pt, 4.5);
        if ($text === '' || $wMm <= 0) {
            return $pt;
        }
        $lines = array_map('trim', explode("\n", $text));
        for ($size = $pt; $size > 4.5; $size -= 0.25) {
            $charMm = $size * self::PT_MM * ($bold ? 0.52 : 0.47);
            $perLine = max(1, (int) floor($wMm / $charMm));
            $need = 0;
            foreach ($lines as $line) {
                $need += $wrap ? max(1, (int) ceil(mb_strlen($line) / $perLine)) : 1;
                if (! $wrap && mb_strlen($line) > $perLine) {
                    continue 2; // too wide for one line
                }
            }
            if ($need * $size * self::PT_MM * 1.1 <= $hMm + 0.4) {
                return $size;
            }
        }

        return 4.5;
    }

    private function text(string $t): string
    {
        $t = e(trim(preg_replace('/[ \t]{2,}/', ' ', str_replace("\r", '', $t))));
        $t = str_replace("\n", '<br>', $t);

        return preg_replace('/(☑|☐)/u', '<span class="g">$1</span>', $t);
    }

    /** photo, signature, QR, and the label that sits in a text box over the Excel photo cell */
    private function overlays(string $name, string $coord, string $inner, PdsForm $form, ?string $photo, Worksheet $sheet, int $c, int $r, int $cs, int $rs, array $k): string
    {
        if ($name === 'C4' && $coord === M::PHOTO_CELL) {
            $w = $this->spanMm($sheet, $c, $cs, true) * $k[0];
            $h = $this->spanMm($sheet, $r, $rs, false) * $k[1];
            if ($photo) {
                return '<img src="data:image/png;base64,'.base64_encode($this->png($photo)).'" style="height:'.round($h - 2, 1).'mm">';
            }

            return '<div style="font-size:5pt;text-align:center;color:#444">Passport-sized unfiltered digital picture taken within the last 6 months 4.5 cm. X 3.5 cm</div>';
        }
        $sig = $form->signature;
        $s = M::SIGN[$name] ?? null;
        if ($sig && $s && $coord === $s['sig']) {
            $h = $this->spanMm($sheet, $r, $rs, false) * $k[1];
            $q = round(min(max($h - 2, 9), 24), 1);
            $ink = '';
            if (! empty($sig['image_data_uri']) && preg_match('#^data:image/\w+;base64,(.+)$#', $sig['image_data_uri'], $m)) {
                $ink = '<img src="data:image/png;base64,'.base64_encode($this->png(base64_decode($m[1]))).'" style="height:'.round(max($h - 3, 6), 1).'mm">';
            }

            return '<table style="width:100%;border-collapse:collapse"><tr><td style="text-align:center;border:0">'.$ink.'</td>'
                .'<td style="width:'.($q + 1).'mm;text-align:right;border:0"><img src="data:image/png;base64,'.base64_encode(PdsQr::png($sig['url'])).'" style="width:'.$q.'mm;height:'.$q.'mm"></td></tr></table>';
        }

        return $inner;
    }

    private function png(string $binary): string
    {
        $im = @imagecreatefromstring($binary);
        if (! $im) {
            return $binary;
        }
        imagealphablending($im, false);
        imagesavealpha($im, true); // a transparent signature must stay transparent, not turn black
        ob_start();
        imagepng($im);
        $out = ob_get_clean();
        imagedestroy($im);

        return $out;
    }

    private function spanMm(Worksheet $sheet, int $start, int $n, bool $cols): float
    {
        $t = 0.0;
        for ($i = $start; $i < $start + $n; $i++) {
            if ($cols) {
                $cw = $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->getWidth();
                $t += (($cw > 0 ? $cw : 8.43) * 7 + 5) * self::PX_MM;
            } else {
                $rh = $sheet->getRowDimension($i)->getRowHeight();
                $t += ($rh > 0 ? $rh : 15) * self::PT_MM;
            }
        }

        return $t;
    }

    private function border(Worksheet $sheet, string $side, int $c, int $r, int $cs, int $rs, array $area): ?string
    {
        // Excel stores a shared edge on either neighbour, so look at the cell itself and the one across the edge.
        $cells = [];
        $range = match ($side) {
            'top' => array_map(fn ($i) => [$c + $i, $r], range(0, $cs - 1)),
            'bottom' => array_map(fn ($i) => [$c + $i, $r + $rs - 1], range(0, $cs - 1)),
            'left' => array_map(fn ($i) => [$c, $r + $i], range(0, $rs - 1)),
            'right' => array_map(fn ($i) => [$c + $cs - 1, $r + $i], range(0, $rs - 1)),
        };
        foreach ($range as [$x, $y]) {
            $cells[] = [$x, $y, $side];
            $cells[] = match ($side) {
                'top' => [$x, $y - 1, 'bottom'], 'bottom' => [$x, $y + 1, 'top'],
                'left' => [$x - 1, $y, 'right'], 'right' => [$x + 1, $y, 'left'],
            };
        }
        // one width per position along the edge (the cell's own edge or the neighbour's, whichever is drawn)
        $perPosition = [];
        foreach ($cells as $n => [$x, $y, $s]) {
            $pos = intdiv($n, 2);
            $perPosition[$pos] ??= null;
            if ($x < 1 || $y < 1) {
                continue;
            }
            $b = $sheet->getStyle(Coordinate::stringFromColumnIndex($x).$y)->getBorders();
            $edge = match ($s) {'top' => $b->getTop(), 'bottom' => $b->getBottom(), 'left' => $b->getLeft(), 'right' => $b->getRight()};
            $st = $edge->getBorderStyle();
            if ($st && $st !== Border::BORDER_NONE) {
                $w = match ($st) {
                    Border::BORDER_THICK => 1.4, Border::BORDER_MEDIUM, Border::BORDER_MEDIUMDASHED, Border::BORDER_MEDIUMDASHDOT => 0.9,
                    Border::BORDER_HAIR => 0.15, default => 0.4,
                };
                $perPosition[$pos] = max($perPosition[$pos] ?? 0, $w);
            }
        }
        // A td has one border per side. Excel draws a merged cell's edge per underlying cell, so when only a part of the span
        // has the border (the thumbmark box under the wider photo block) it must not be stretched over the whole width.
        $drawn = array_filter($perPosition, fn ($w) => $w !== null);
        if (count($drawn) * 2 <= count($perPosition)) {
            return null;
        }
        $best = max($drawn);

        return $best === null ? null : $best.'pt solid #000';
    }
}
