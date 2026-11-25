<?php

namespace App\Services\Pds;

use App\Services\Pds\PdsTemplateMap as M;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Fills templates/pds_template2026.xlsx from a PdsForm. The template's 37 form-control checkboxes are not
 * preserved by PhpSpreadsheet, so the mapper's ☑/☐ text is written into their linked cells instead.
 */
final class PdsExcelExporter
{
    /** Row height (pt) given to a signature row once it carries a signature + QR. */
    private const SIGNED_ROW_PT = 42;

    /** @return string path of a temp .xlsx (caller deletes it) */
    public function build(PdsForm $form, ?string $photoBinary = null): string
    {
        $book = IOFactory::load(base_path(M::TEMPLATE_PATH));

        $dropSel = [];
        foreach ($form->cells as $sheetName => $cells) {
            $sheet = $book->getSheetByName($sheetName);
            foreach ($cells as $cell => $value) {
                if ($sheetName === 'C1' && $cell === M::CITIZEN_COUNTRY) {
                    continue; // linked to a dropdown control — handled below
                }
                $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
            }
        }
        foreach ($form->checks as $sheetName => $cells) {
            foreach ($cells as $cell => $on) {
                $book->getSheetByName($sheetName)->setCellValueExplicit($cell, $on, DataType::TYPE_BOOL);
            }
        }
        $country = $form->cells['C1'][M::CITIZEN_COUNTRY] ?? '';
        $index = $country !== '' ? $this->countryIndex($book->getSheetByName('C1'), $country) : 0;
        if ($index) {
            $book->getSheetByName('C1')->setCellValueExplicit(M::CITIZEN_COUNTRY, $index, DataType::TYPE_NUMERIC);
        } else {
            // not a dual citizen (or a country the list doesn't have): the template's linked cell holds a sample "4", so clear it and select nothing
            $book->getSheetByName('C1')->setCellValue(M::CITIZEN_COUNTRY, null);
        }
        $dropSel['C1'] = $index;

        if ($photoBinary) {
            $this->place($book->getSheetByName('C4'), $photoBinary, M::PHOTO_CELL);
        }
        if ($form->signature) {
            $this->stampSignature($book, $form->signature, $form->usedSheets);
        }

        foreach (M::SHEETS as $name) {
            if (! in_array($name, $form->usedSheets, true) && $book->sheetNameExists($name)) {
                $book->removeSheetByIndex($book->getIndex($book->getSheetByName($name)));
            }
        }
        $book->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'pds_xlsx_').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);
        $book->disconnectWorksheets();
        PdsDrawingInjector::inject($path, $this->placements, $form->checks, $dropSel);
        $this->placements = [];

        return $path;
    }

    /** 1-based position of $country in the template's dropdown list (C1!Q11:Q217), 0 when it is not listed. */
    private function countryIndex(Worksheet $sheet, string $country): int
    {
        $want = mb_strtolower(trim($country));
        for ($row = 11; $row <= 217; $row++) {
            if (mb_strtolower(trim((string) $sheet->getCell("Q$row")->getValue())) === $want) {
                return $row - 10;
            }
        }

        return 0;
    }

    private function stampSignature(Spreadsheet $book, array $sig, array $usedSheets): void
    {
        $qr = PdsQr::png($sig['url']);
        $ink = null;
        if (! empty($sig['image_data_uri']) && preg_match('#^data:image/\w+;base64,(.+)$#', $sig['image_data_uri'], $m)) {
            $ink = base64_decode($m[1]);
        }

        foreach (M::SIGN as $sheetName => $s) {
            if (! in_array($sheetName, $usedSheets, true)) {
                continue; // an unused continuation sheet is dropped from the export
            }
            $sheet = $book->getSheetByName($sheetName);
            [$w, $h] = $this->boxPx($sheet, $s['sig']);
            if ($sheetName !== 'C4') {
                $row = (int) preg_replace('/\D/', '', $s['sig']);
                $dim = $sheet->getRowDimension($row);
                if ($dim->getRowHeight() < self::SIGNED_ROW_PT) {
                    $dim->setRowHeight(self::SIGNED_ROW_PT);
                }
                [$w, $h] = $this->boxPx($sheet, $s['sig']);
            }
            $q = (int) max(24, min($h - 6, 84));
            if ($ink) {
                $this->place($sheet, $ink, $s['sig'], max(20, $w - $q - 14), $h - 6, 4);
            }
            $this->place($sheet, $qr, $s['sig'], $q, $q, $w - $q - 4, (int) (($h - $q) / 2));
        }
    }

    /** @var list<array> pictures to inject after PhpSpreadsheet has saved (it drops them on sheets that carry template shapes) */
    private array $placements = [];

    /** Queue $binary inside the merged box at $anchor, scaled to fit (default: the whole box), centred unless offsets are given. */
    private function place(Worksheet $sheet, string $binary, string $anchor, ?int $maxW = null, ?int $maxH = null, ?int $offsetX = null, ?int $offsetY = null): void
    {
        $gd = @imagecreatefromstring($binary);
        if (! $gd) {
            return;
        }
        [$boxW, $boxH] = $this->boxPx($sheet, $anchor);
        $maxW ??= $boxW - 8;
        $maxH ??= $boxH - 8;
        $scale = min($maxW / imagesx($gd), $maxH / imagesy($gd));
        $w = max(1, (int) round(imagesx($gd) * $scale));
        $h = max(1, (int) round(imagesy($gd) * $scale));
        imagealphablending($gd, false);
        imagesavealpha($gd, true); // a transparent signature must stay transparent, not turn black
        ob_start();
        imagepng($gd);
        $png = ob_get_clean();
        imagedestroy($gd);

        $dx = $offsetX ?? (int) round(($boxW - $w) / 2);
        $dy = $offsetY ?? (int) round(($boxH - $h) / 2);
        $range = $sheet->getCell($anchor)->isInMergeRange() ? $sheet->getCell($anchor)->getMergeRange() : "$anchor:$anchor";
        [[$c1, $r1]] = Coordinate::rangeBoundaries($range);
        [$col, $colOff] = $this->walk($sheet, $c1, $dx, true);
        [$row, $rowOff] = $this->walk($sheet, $r1, $dy, false);
        $this->placements[] = ['sheet' => $sheet->getTitle(), 'col' => $col - 1, 'colOffPx' => $colOff, 'row' => $row - 1, 'rowOffPx' => $rowOff, 'w' => $w, 'h' => $h, 'png' => $png];
    }

    /** Move $px along columns (or rows) from a start index; returns [index, offset inside it] (1-based index). */
    private function walk(Worksheet $sheet, int $start, int $px, bool $cols): array
    {
        $i = $start;
        while (true) {
            $size = $cols ? $this->colPx($sheet, $i) : $this->rowPx($sheet, $i);
            if ($px < $size) {
                return [$i, max(0, $px)];
            }
            $px -= $size;
            $i++;
        }
    }

    private function colPx(Worksheet $sheet, int $c): int
    {
        $cw = $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->getWidth();

        return (int) round(($cw > 0 ? $cw : 8.43) * 7 + 5);
    }

    private function rowPx(Worksheet $sheet, int $r): int
    {
        $rh = $sheet->getRowDimension($r)->getRowHeight();

        return (int) round(($rh > 0 ? $rh : 15) * 96 / 72);
    }

    /** @return array{0:int,1:int} pixel size of the merged range that contains $cell (or the cell itself) */
    private function boxPx(Worksheet $sheet, string $cell): array
    {
        $range = $sheet->getCell($cell)->isInMergeRange() ? $sheet->getCell($cell)->getMergeRange() : "$cell:$cell";
        [[$c1, $r1], [$c2, $r2]] = Coordinate::rangeBoundaries($range);
        $w = 0;
        for ($c = $c1; $c <= $c2; $c++) {
            $w += $this->colPx($sheet, $c);
        }
        $h = 0;
        for ($r = $r1; $r <= $r2; $r++) {
            $h += $this->rowPx($sheet, $r);
        }

        return [$w, $h];
    }
}
