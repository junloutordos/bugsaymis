<?php

namespace App\Services\SCM;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ScmExcelService
{
    private const FORMATS = ['g2' => '0.00', 'pts' => '0.00', 'pct' => '0.0%', 'int' => '0'];

    /** @return string path of a temporary .xlsx (caller deletes it) */
    public function build(array $vm): string
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);

        foreach (ScmDocumentTables::forViewModel($vm, true) as $key => $tables) {
            $sheet = $book->createSheet();
            $sheet->setTitle(ScmDocuments::SHEET_NAMES[$key]);
            $this->fill($sheet, $key, $tables, $vm['meta']);
        }
        $adj = $vm['adjustments'] ?? [];
        if (array_filter($adj) !== []) {
            $this->adjustmentsSheet($book->createSheet(), $vm['meta'], $adj);
        }

        $book->setActiveSheetIndex(0);

        $path = sys_get_temp_dir().'/scm-'.bin2hex(random_bytes(6)).'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    private function fill(Worksheet $sheet, string $key, array $tables, array $meta): void
    {
        $row = 1;
        $this->text($sheet, [1, $row++], 'PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM — CARAGA REGION CAMPUS, BUTUAN CITY');
        $this->text($sheet, [1, $row++], mb_strtoupper(ScmDocuments::TITLES[$key]));
        $this->text($sheet, [1, $row++], mb_strtoupper($meta['quarter_label']).' · S.Y. '.$meta['school_year']);
        $this->text($sheet, [1, $row], 'GRADE '.$meta['level'].' – '.mb_strtoupper($meta['section']));
        $sheet->getStyle('A1:A4')->getFont()->setBold(true);
        $row += 2;

        $widest = 1;
        foreach ($tables as $t) {
            $cols = $t['columns'];
            $widest = max($widest, count($cols));

            if (! empty($t['title'])) {
                $this->text($sheet, [1, $row], $t['title']);
                $sheet->getStyle([1, $row])->getFont()->setBold(true);
                $row++;
            }

            foreach ($cols as $i => $c) {
                $this->text($sheet, [$i + 1, $row], $c['label']);
            }
            $header = Coordinate::stringFromColumnIndex(1).$row.':'.Coordinate::stringFromColumnIndex(count($cols)).$row;
            $sheet->getStyle($header)->getFont()->setBold(true);
            $sheet->getStyle($header)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5E7EB');
            $sheet->getStyle($header)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);
            $first = $row;
            $row++;

            if (! empty($t['subheader'])) {
                foreach ($cols as $i => $c) {
                    $this->text($sheet, [$i + 1, $row], $t['subheader'][$c['key']] ?? '');
                }
                $sub = Coordinate::stringFromColumnIndex(1).$row.':'.Coordinate::stringFromColumnIndex(count($cols)).$row;
                $sheet->getStyle($sub)->getFont()->setItalic(true);
                $sheet->getStyle($sub)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $row++;
            }

            foreach ($t['rows'] as $r) {
                if (isset($r['_heading'])) {
                    $this->text($sheet, [1, $row], $r['_heading']);
                    $span = Coordinate::stringFromColumnIndex(1).$row.':'.Coordinate::stringFromColumnIndex(count($cols)).$row;
                    $sheet->mergeCells($span);
                    $sheet->getStyle($span)->getFont()->setBold(true);
                    $sheet->getStyle($span)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F3F4F6');
                    $row++;

                    continue;
                }
                foreach ($cols as $i => $c) {
                    $value = $r[$c['key']] ?? null;
                    $cell = $sheet->getCell([$i + 1, $row]);
                    if (is_bool($value)) {
                        $cell->setValueExplicit($value ? '✓' : '', DataType::TYPE_STRING);
                    } elseif (is_string($value)) {
                        $cell->setValueExplicit($value, DataType::TYPE_STRING);   // never let user text become a formula
                    } elseif ($value !== null) {
                        $cell->setValue($value);
                    }
                    if (is_int($value) || is_float($value)) {
                        $sheet->getStyle([$i + 1, $row])->getNumberFormat()->setFormatCode(self::FORMATS[$c['type']] ?? 'General');
                    }
                    $sheet->getStyle([$i + 1, $row])->getAlignment()->setHorizontal(match ($c['align']) {
                        'right' => Alignment::HORIZONTAL_RIGHT, 'center' => Alignment::HORIZONTAL_CENTER, default => Alignment::HORIZONTAL_LEFT,
                    })->setWrapText($c['type'] === 'text');
                }
                $row++;
            }

            $block = Coordinate::stringFromColumnIndex(1).$first.':'.Coordinate::stringFromColumnIndex(count($cols)).($row - 1);
            $sheet->getStyle($block)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

            $notes = $t['notes'] ?? [];
            foreach ($t['legend'] ?? [] as $g) {
                $notes[] = $g['group'].': '.implode('; ', array_map(fn ($i) => "{$i['code']} = {$i['name']}", $g['items']));
            }
            foreach ($notes as $note) {
                $this->text($sheet, [1, $row], $note);
                $sheet->getStyle([1, $row])->getFont()->setItalic(true)->setSize(9);
                $row++;
            }
            $row++;
        }

        for ($i = 1; $i <= $widest; $i++) {
            $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        }
        $sheet->getPageSetup()
            ->setOrientation(in_array($key, ScmDocuments::LANDSCAPE, true) ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
    }

    private function adjustmentsSheet(Worksheet $sheet, array $meta, array $adj): void
    {
        $sheet->setTitle('Adjustments');
        $this->text($sheet, [1, 1], 'ADJUSTMENTS TO SYSTEM DATA');
        $this->text($sheet, [1, 2], mb_strtoupper($meta['quarter_label']).' · S.Y. '.$meta['school_year']);
        $this->text($sheet, [1, 3], 'GRADE '.$meta['level'].' – '.mb_strtoupper($meta['section']));
        $sheet->getStyle('A1:A3')->getFont()->setBold(true);

        $row = 5;
        $row = $this->adjustmentBlock($sheet, $row, 'Attendance counts', ['Student', 'Month', 'Item', 'System', 'Adjusted', 'Reason'],
            array_map(fn ($a) => [
                $a['name'], ScmOverrideService::monthLabel($a['month']), ScmOverrideService::CATEGORY_LABELS[$a['category']] ?? $a['category'],
                $a['system'], $a['value'], $a['reason'],
            ], $adj['attendance'] ?? []));
        $row = $this->adjustmentBlock($sheet, $row, 'Manually recorded discipline cases', ['Student', 'Date', 'Offense', 'Status', 'Action taken', 'Reason'],
            array_map(fn ($c) => [
                $c['name'], $c['date'], $c['offense'], ucfirst(str_replace('_', ' ', $c['status'])), (string) $c['sanction'], $c['reason'],
            ], $adj['cases'] ?? []));

        $row = $this->adjustmentBlock($sheet, $row, 'Scholar category', ['Student', 'System', 'Adjusted', 'Reason'],
            array_map(fn ($p) => [$p['name'], $p['system'], $p['value'], $p['reason']], $adj['profile'] ?? []));

        $this->adjustmentBlock($sheet, $row, 'Underlying reasons (manual lists replace the system list)', ['Table', 'System responses', 'Manual list', 'Reason for manual list'],
            array_map(fn ($r) => [
                ScmOverrideService::REASON_LABELS[$r['kind']] ?? $r['kind'], $r['system_total'],
                implode('; ', array_map(fn ($x) => $x['reason'].' ('.$x['count'].')', $r['rows'])), $r['reason'],
            ], $adj['reasons'] ?? []));

        for ($i = 1; $i <= 6; $i++) {
            $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        }
    }

    /** @param list<list<string|int>> $rows */
    private function adjustmentBlock(Worksheet $sheet, int $row, string $title, array $head, array $rows): int
    {
        if ($rows === []) {
            return $row;
        }
        $this->text($sheet, [1, $row], $title);
        $sheet->getStyle([1, $row])->getFont()->setBold(true);
        $row++;
        foreach ($head as $i => $h) {
            $this->text($sheet, [$i + 1, $row], $h);
        }
        $sheet->getStyle([1, $row, count($head), $row])->getFont()->setBold(true);
        $row++;
        foreach ($rows as $r) {
            foreach ($r as $i => $v) {
                is_int($v) ? $sheet->getCell([$i + 1, $row])->setValue($v) : $this->text($sheet, [$i + 1, $row], (string) $v);
            }
            $row++;
        }

        return $row + 1;
    }

    /** Writes user/document text as a literal string: PhpSpreadsheet would otherwise treat a leading "=" as a formula. */
    private function text(Worksheet $sheet, array $coordinate, string $value): void
    {
        $sheet->getCell($coordinate)->setValueExplicit($value, DataType::TYPE_STRING);
    }
}
