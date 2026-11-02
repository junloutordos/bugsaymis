<?php

namespace Tests\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Builds a small synthetic accountant-style payroll workbook (header rows 7-9, STAFF/FACULTY
 * sections, formulas, GRAND TOTAL) in two column layouts so column drift can be tested.
 * Never contains real data.
 *
 * Sheet spec: ['title','payroll_no','period','layout' => 'oct'|'jan','extra_header' => ?string,'rows' => [...]].
 * Row spec:   ['name','position','section' => STAFF|FACULTY,'basic','pera' => number|'=formula','lates','bir',
 *              'gsis' (RLIP, defaults to =D*0.09),'phic','pagibig_ee','coop','landbank','loans' => ['gsis:GFAL'=>…,'pagibig:MPL'=>…],
 *              'error_in' => 'BIR' (sets that cell to =#REF!), 'extra' => number (value under the extra header)].
 */
class PayrollWorkbookFactory
{
    /** layout => ordered list of [group, label, key] (key null = computed column) */
    private const LAYOUTS = [
        'oct' => [
            ['', 'Salaries and Wages-Regular', 'basic'], ['', 'PERA', 'pera'], ['', 'Gross Amount Earned', '@gross'], ['', 'Tardiness/LAWOP', 'lates'], ['', 'BIR Withholding Tax', 'bir'],
            ['GSIS', 'RLIP EE', 'gsis'], ['GSIS', 'Pol. Loan', 'gsis:Pol. Loan'], ['GSIS', 'Emergency/Cal. Loan', 'gsis:Emergency/Cal. Loan'], ['GSIS', 'GFAL', 'gsis:GFAL'],
            ['GSIS', 'CONSO LOAN', 'gsis:CONSO LOAN'], ['GSIS', 'E-bike Loan', 'gsis:E-bike Loan'], ['GSIS', 'MPL', 'gsis:MPL'], ['GSIS', 'CPL', 'gsis:CPL'], ['GSIS', 'Multi-purpose Lite', 'gsis:Multi-purpose Lite'],
            ['PAG-IBIG', 'EE Share', 'pagibig_ee'], ['PAG-IBIG', 'MP2', 'pagibig:MP2'], ['PAG-IBIG', 'MPL', 'pagibig:MPL'], ['PAG-IBIG', 'CALAMITY LOAN', 'pagibig:CALAMITY LOAN'], ['PAG-IBIG', 'SAFE', 'pagibig:SAFE'], ['PAG-IBIG', 'HLF', 'pagibig:HLF'],
            ['Pisay Caraga Employees Consumers Cooperative', '', 'coop'], ['LANDBANK', '', 'landbank'], ['PHIC EE Share', '', 'phic'],
        ],
        'jan' => [
            ['', 'Salaries and Wages-Regular', 'basic'], ['', 'PERA', 'pera'], ['', 'Gross Amount Earned', '@gross'], ['', 'Tardiness/LAWOP', 'lates'], ['', 'BIR Withholding Tax', 'bir'],
            ['GSIS', 'RLIP EE', 'gsis'], ['GSIS', 'Pol. Loan', 'gsis:Pol. Loan'], ['GSIS', 'Emergency/Cal. Loan', 'gsis:Emergency/Cal. Loan'], ['GSIS', 'GFAL', 'gsis:GFAL'],
            ['GSIS', 'MPL', 'gsis:MPL'], ['GSIS', 'CPL', 'gsis:CPL'], ['GSIS', 'Multi-purpose Lite', 'gsis:Multi-purpose Lite'],
            ['PAG-IBIG', 'EE Share', 'pagibig_ee'], ['PAG-IBIG', 'MP2', 'pagibig:MP2'], ['PAG-IBIG', 'MPL', 'pagibig:MPL'], ['PAG-IBIG', 'CALAMITY LOAN', 'pagibig:CALAMITY LOAN'], ['PAG-IBIG', 'HLF', 'pagibig:HLF'],
            ['LANDBANK', '', 'landbank'], ['PHIC EE Share', '', 'phic'],
        ],
    ];

    public static function make(string $path, array $sheets): void
    {
        $book = new Spreadsheet();

        foreach ($sheets as $i => $spec) {
            $ws = $i === 0 ? $book->getActiveSheet() : $book->createSheet();
            $ws->setTitle($spec['title']);
            $layout = self::LAYOUTS[$spec['layout'] ?? 'oct'];
            if (! empty($spec['extra_header'])) {
                array_splice($layout, count($layout) - 1, 0, [[$spec['extra_header'], '', 'extra']]);
            }

            $ws->setCellValue('A1', 'PAYROLL');
            $ws->setCellValue('A2', 'For the period '.$spec['period']);
            $ws->setCellValue('A3', 'Entity Name : PHILIPPINE SCIENCE HIGH SCHOOL CARAGA REGION CAMPUS');
            $ws->setCellValue('A4', 'Fund Cluster : 01101101');
            $ws->setCellValue('AA4', 'Payroll No. : '.$spec['payroll_no']);
            $ws->setCellValue('A7', 'Serial No.');
            $ws->setCellValue('B7', 'Name');
            $ws->setCellValue('C7', 'Position');

            $col = 4;
            $cols = [];
            foreach ($layout as [$group, $label, $key]) {
                $L = Coordinate::stringFromColumnIndex($col);
                $cols[$key] = $L;
                if ($group !== '' && ($label === '' || ! in_array($group, ['GSIS', 'PAG-IBIG'], true))) {
                    $ws->setCellValue($L.'8', $group);
                } elseif ($group === '' ) {
                    $ws->setCellValue($L.'8', $label);
                } else {
                    // group header only on the first column of the group
                    $firstOfGroup = $col === 4 || ($layout[array_search($key, array_column($layout, 2)) - 1][0] ?? null) !== $group;
                    if ($firstOfGroup) {
                        $ws->setCellValue($L.'8', $group);
                    }
                    $ws->setCellValue($L.'9', $label);
                }
                $col++;
            }
            $ded = Coordinate::stringFromColumnIndex($col);
            $net = Coordinate::stringFromColumnIndex($col + 1);
            $h1 = Coordinate::stringFromColumnIndex($col + 2);
            $h2 = Coordinate::stringFromColumnIndex($col + 3);
            $ws->setCellValue($ded.'8', 'Total Deductions');
            $ws->setCellValue($net.'8', 'Net Amount Due');
            $ws->setCellValue($h1.'8', mb_strtoupper(explode(' ', $spec['period'])[0]));
            $ws->setCellValue($h1.'9', '1-15');
            $ws->setCellValue($h2.'9', $spec['second_label'] ?? '16-31');
            if (! empty($spec['helper_columns'])) {
                $hx = Coordinate::stringFromColumnIndex($col + 5);
                $ws->setCellValue($hx.'9', 'Gross/2');
                $ws->setCellValue(Coordinate::stringFromColumnIndex($col + 6).'9', '1st half');
            }

            $r = 10;
            $serial = 0;
            $first = $cols['basic'];
            $lastDed = Coordinate::stringFromColumnIndex($col - 1);
            $dataRows = [];
            $section = null;
            foreach ($spec['rows'] as $row) {
                if ($row['section'] !== $section) {
                    $section = $row['section'];
                    $ws->setCellValue('B'.$r, $section);
                    $r++;
                }
                $serial++;
                $ws->setCellValue('A'.$r, ! empty($spec['serial_formula']) ? "=SUM(0,{$serial})" : $serial);
                $ws->setCellValue('B'.$r, $row['name']);
                $ws->setCellValue('C'.$r, $row['position'] ?? '');
                foreach ($layout as [$group, $label, $key]) {
                    $L = $cols[$key];
                    $v = match (true) {
                        $key === '@gross' => "=SUM({$cols['basic']}{$r}:{$cols['pera']}{$r})",
                        $key === 'gsis' => $row['gsis'] ?? "={$cols['basic']}{$r}*0.09",
                        $key === 'extra' => $row['extra'] ?? null,
                        str_contains($key, ':') => ($row['loans'][$key] ?? null),
                        default => $row[$key] ?? null,
                    };
                    if (($row['error_in'] ?? null) === $key) {
                        $v = '=#REF!';
                    }
                    if ($v !== null) {
                        $ws->setCellValue($L.$r, $v);
                    }
                }
                $ws->setCellValue("{$ded}{$r}", "=SUM({$cols['lates']}{$r}:{$lastDed}{$r})");
                $ws->setCellValue("{$net}{$r}", "=SUM({$cols['@gross']}{$r}-{$ded}{$r})");
                $ws->setCellValue("{$h1}{$r}", "=ROUND({$net}{$r}/2,2)");
                $ws->setCellValue("{$h2}{$r}", "=SUM({$net}{$r}-{$h1}{$r})");
                $dataRows[] = $r;
                $r++;
            }

            $ws->setCellValue('B'.$r, 'GRAND TOTAL');
            if ($dataRows) {
                $lo = min($dataRows);
                $hi = max($dataRows);
                foreach ([$cols['@gross'], $ded, $net] as $L) {
                    $ws->setCellValue("{$L}{$r}", "=SUM({$L}{$lo}:{$L}{$hi})");
                }
            }
        }

        (new Xlsx($book))->save($path);
    }
}
