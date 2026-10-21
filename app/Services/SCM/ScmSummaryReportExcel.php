<?php

namespace App\Services\SCM;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ScmSummaryReportExcel
{
    private const COLUMNS = [
        'students' => 'Number of Students', 'directors_list' => "Students in the Director's List", 'good_standing' => 'In Good Standing',
        'substandard_gwa' => 'Students with Substandard GWA', 'substandard_smct' => 'Students with Substandard SMCT Average Lower Than 2.25',
        'low_grade' => 'Students with Low Grade', 'best' => 'Highest GWA', 'worst' => 'Lowest GWA',
        'problems' => 'Students with Academic and Behavioral Problems and Sanctions',
    ];

    /** @return string path of a temporary .xlsx (caller deletes it) */
    public function build(array $r): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Summary');
        $last = chr(ord('A') + count(self::COLUMNS));   // A = Grade Level, B.. = metrics

        $sheet->setCellValue('A1', 'SUMMARY REPORT FOR THE '.strtoupper($r['ordinal']).' SCHOLARSHIP COMMITTEE MEETING');
        $sheet->setCellValue('A2', $r['ordinal'].' Quarter, Academic Year '.$r['school_year']['name'].($r['tentative'] ? ' — TENTATIVE' : ''));
        $sheet->mergeCells("A1:{$last}1");
        $sheet->mergeCells("A2:{$last}2");
        $sheet->getStyle("A1:{$last}2")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);

        $sheet->fromArray(array_merge(['Grade Level'], array_values(self::COLUMNS)), null, 'A4');
        $sheet->getStyle("A4:{$last}4")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DFE8F1']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(62);

        $row = 5;
        foreach ([...$r['rows'], ['level' => null] + $r['total']] as $data) {
            $sheet->setCellValue("A{$row}", $data['level'] === null ? 'TOTAL' : 'Grade '.$data['level']);
            foreach (array_keys(self::COLUMNS) as $i => $k) {
                $col = chr(ord('B') + $i);
                $sheet->setCellValue("{$col}{$row}", $data[$k]);
                if (in_array($k, ['best', 'worst'], true)) {
                    $sheet->getStyle("{$col}{$row}")->getNumberFormat()->setFormatCode('0.00');
                }
            }
            $row++;
        }
        $end = $row - 1;
        $sheet->getStyle("A{$end}:{$last}{$end}")->getFont()->setBold(true);
        $sheet->getStyle("A4:{$last}{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle("B5:{$last}{$end}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getColumnDimension('A')->setWidth(14);
        foreach (range('B', $last) as $col) {
            $sheet->getColumnDimension($col)->setWidth(17);
        }

        if ($r['tentative']) {
            $sheet->setCellValue('A'.($end + 2), "TENTATIVE: {$r['total']['sections_final']} of {$r['total']['sections']} sections final"
                .($r['total']['sections_draft'] ? ", {$r['total']['sections_draft']} counted from drafts" : '').'.');
            $sheet->getStyle('A'.($end + 2))->getFont()->setBold(true)->getColor()->setRGB('8A5A00');
        }
        $sg = $r['signatories'];
        $line = $end + 4;
        foreach ([['Prepared by', $sg['prepared']], ['Verified and checked by', $sg['verified']], ['Noted by', $sg['noted']]] as [$label, $people]) {
            $sheet->setCellValue("A{$line}", $label.': '.implode('; ', array_map(fn ($p) => $p['name'].' — '.$p['title'], $people)));
            $line++;
        }

        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4);

        $path = sys_get_temp_dir().'/scm-summary-'.bin2hex(random_bytes(6)).'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }
}
