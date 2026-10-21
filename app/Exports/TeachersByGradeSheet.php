<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

/** One grade-level sheet: header image, title, table, footer image. */
class TeachersByGradeSheet extends DefaultValueBinder implements FromArray, WithCustomValueBinder, WithEvents, WithTitle
{
    private const COL_WIDTHS = ['A' => 6, 'B' => 36, 'C' => 44, 'D' => 40];
    private const BANNER_ROWS = 7;   // ~140px: header image scaled to the table width

    private int $rowCount = 0;

    public function __construct(private ?array $group, private string $termLabel) {}

    /** Names are admin-entered text: store every string as text so a leading "=" can never become a formula. */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function title(): string
    {
        return $this->group ? 'Grade '.$this->group['grade'] : 'No data';
    }

    public function array(): array
    {
        $rows = array_fill(0, self::BANNER_ROWS, ['']);
        $rows[] = ['LIST OF TEACHERS AND SUBJECTS HANDLED'];
        $rows[] = [$this->group ? 'Grade '.$this->group['grade'].' · '.$this->termLabel : $this->termLabel];
        $rows[] = [''];
        $rows[] = ['#', 'Teacher', 'Subject', 'Section(s)'];

        $n = 0;
        foreach ($this->group['teachers'] ?? [] as $t) {
            $n++;
            foreach ($t['subjects'] as $i => $s) {
                $rows[] = [$i === 0 ? $n : '', $i === 0 ? $t['name'] : '', $s['name'], implode(', ', $s['sections'])];
            }
        }
        $this->rowCount = count($rows);

        $rows[] = [''];
        $rows[] = ['Generated '.now()->format('F j, Y g:i A')];

        return $rows;
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $ws = $event->sheet->getDelegate();
            $titleRow = self::BANNER_ROWS + 1;
            $headRow = self::BANNER_ROWS + 4;

            foreach (self::COL_WIDTHS as $col => $w) {
                $ws->getColumnDimension($col)->setWidth($w);
            }

            $ws->mergeCells("A{$titleRow}:D{$titleRow}");
            $ws->mergeCells('A'.($titleRow + 1).':D'.($titleRow + 1));
            $ws->getStyle("A{$titleRow}:D".($titleRow + 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $ws->getStyle("A{$titleRow}")->getFont()->setBold(true)->setSize(13);

            $ws->getStyle("A{$headRow}:D{$headRow}")->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
            ]);
            $last = max($headRow, $this->rowCount);
            $ws->getStyle("A{$headRow}:D{$last}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']]],
                'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
            ]);
            $ws->getStyle("A{$headRow}:A{$last}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            // Letterhead: header image above the title, footer image below the table.
            $this->placeImage($ws, public_path('images/report_header.jpeg'), 'A1', 'Header');
            $footerRow = $this->rowCount + 3;
            $this->placeImage($ws, public_path('images/report_footer.jpeg'), "A{$footerRow}", 'Footer');

            $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setPaperSize(PageSetup::PAPERSIZE_A4)
                ->setFitToWidth(1)->setFitToHeight(0);
            $ws->getSheetView()->setZoomScale(100);
            $ws->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($headRow, $headRow);
            $ws->getHeaderFooter()->setOddFooter('&CPage &P of &N');
        }];
    }

    private function placeImage($ws, string $path, string $cell, string $name): void
    {
        if (! is_file($path)) {
            return;
        }
        $totalWidthPx = (int) round(array_sum(array_map(fn ($w) => $w * 7 + 5, self::COL_WIDTHS)));
        $d = new Drawing();
        $d->setName($name)->setPath($path)->setCoordinates($cell)->setWidth($totalWidthPx);
        $d->setWorksheet($ws);
    }
}
