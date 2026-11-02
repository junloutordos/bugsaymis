<?php

namespace App\Services\Payroll\Workbench;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Reads one month sheet of the accountant's payroll workbook into plain rows keyed by payroll
 * component code. Columns are mapped by HEADER LABEL (row 8 group → row 9 label), never by column
 * letter, because Accounting inserts columns (CONSO, E-bike, SAFE, Cooperative …) at different places
 * from month to month. Formula cells are read as calculated values; an error cell (#REF!) counts as 0.
 */
class PayrollSheetParser
{
    private const MONTHS = ['january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
        'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12];

    /** normalised "group|label" or "label" → component code, or an @-total key */
    private const MAP = [
        'salaries and wages-regular' => 'BASIC', 'pera' => 'PERA', 'gross amount earned' => '@gross', 'tardiness/lawop' => 'TARDINESS_LAWOP',
        'bir withholding tax' => 'BIR',
        'gsis|rlip ee' => 'GSIS_RLIP', 'gsis|pol. loan' => 'GSIS_POL', 'gsis|emergency/cal. loan' => 'GSIS_EMERGENCY', 'gsis|gfal' => 'GSIS_GFAL',
        'gsis|conso loan' => 'GSIS_CONSO', 'gsis|e-bike loan' => 'GSIS_EBIKE', 'gsis|mpl' => 'GSIS_MPL', 'gsis|cpl' => 'GSIS_CPL', 'gsis|multi-purpose lite' => 'GSIS_MPL_LITE',
        'pagibig|ee share' => 'PAGIBIG_EE', 'pagibig|mp2' => 'HDMF_MP2', 'pagibig|mpl' => 'HDMF_MPL', 'pagibig|calamity loan' => 'HDMF_CALAMITY',
        'pagibig|safe' => 'HDMF_SAFE', 'pagibig|hlf' => 'HDMF_HLF',
        'pisay caraga employees consumers cooperative' => 'COOP', 'cooperative' => 'COOP', 'landbank' => 'LANDBANK', 'phic ee share' => 'PHIC',
        'total deductions' => '@ded', 'net amount due' => '@net', '1-15' => '@first', '16-31' => '@second',
    ];

    private const HELPERS = ['gross/2', 'bir/2', 'gsis/2', 'hdmf/2', 'phic/2', '1st half', '2nd half'];

    /** @return array<int,string> */
    public function sheetNames(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);

        return $reader->listWorksheetNames($path);
    }

    public function monthOf(string $sheetName): ?int
    {
        $first = mb_strtolower(trim(explode(' ', trim($sheetName))[0] ?? ''));

        return self::MONTHS[$first] ?? null;
    }

    public function parse(string $path, string $sheetName): array
    {
        // Data only: styles are never read here and are most of a workbook's memory. The whole workbook is still
        // loaded because a formula may point at another sheet. It is released afterwards, otherwise every month
        // imported from one file keeps its own copy alive (3 GB for the 2026 workbook, a 512 MB limit on prod).
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        try {
            $ws = $spreadsheet->getSheetByName($sheetName);
            if (! $ws) {
                throw new \InvalidArgumentException("Sheet '{$sheetName}' was not found.");
            }

            return $this->parseSheet($ws);
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($ws, $spreadsheet, $reader);
            gc_collect_cycles();
        }
    }

    private function parseSheet(Worksheet $ws): array
    {
        $headerRow = $this->headerRow($ws);
        [$columns, $unmapped] = $this->columns($ws, $headerRow);

        $rows = [];
        $totals = ['gross' => 0.0, 'total_deductions' => 0.0, 'net' => 0.0];
        $section = 'STAFF';
        $max = $ws->getHighestRow();
        for ($r = $headerRow + 3; $r <= $max; $r++) {
            $a = $this->serial($ws, $r);
            $b = trim((string) $ws->getCell([2, $r])->getValue());

            if ($b !== '' && strtoupper($b) === 'GRAND TOTAL') {
                $err = [];
                foreach (['@gross' => 'gross', '@ded' => 'total_deductions', '@net' => 'net'] as $key => $out) {
                    $col = array_search($key, $columns, true);
                    $totals[$out] = $col ? $this->num($ws, $col, $r, $err) : 0.0;
                }
                break;
            }
            if (! is_numeric($a) || $b === '') {
                if (in_array(strtoupper($b), ['STAFF', 'FACULTY'], true)) {
                    $section = strtoupper($b);
                }
                continue;
            }

            $err = [];
            $amounts = [];
            $special = ['@gross' => 0.0, '@ded' => 0.0, '@net' => 0.0, '@first' => 0.0, '@second' => 0.0];
            foreach ($columns as $col => $code) {
                $v = $this->num($ws, $col, $r, $err);
                if (str_starts_with($code, '@')) {
                    $special[$code] = $v;
                } else {
                    $amounts[$code] = $v;
                }
            }

            $rows[] = [
                'serial' => (int) $a, 'name' => $b, 'position' => trim((string) $ws->getCell([3, $r])->getValue()) ?: null, 'section' => $section,
                'amounts' => $amounts, 'gross' => $special['@gross'], 'total_deductions' => $special['@ded'], 'net' => $special['@net'],
                'first_half' => $special['@first'], 'second_half' => $special['@second'], 'error_cells' => $err,
            ];
        }

        return ['meta' => $this->meta($ws), 'rows' => $rows, 'totals' => $totals, 'unmapped_columns' => $unmapped];
    }

    /** The Serial No. cell may itself be a formula (=A10+1), so read its calculated value. */
    private function serial(Worksheet $ws, int $row): mixed
    {
        try {
            return $ws->getCell([1, $row])->getCalculatedValue();
        } catch (\Throwable) {
            return null;
        }
    }

    private function headerRow(Worksheet $ws): int
    {
        for ($r = 1; $r <= 20; $r++) {
            if (mb_strtolower(trim((string) $ws->getCell([1, $r])->getValue())) === 'serial no.') {
                return $r;
            }
        }
        throw new \InvalidArgumentException('This sheet has no "Serial No." header row — it is not a payroll sheet.');
    }

    /** @return array{0: array<int,string>, 1: array<int,string>} column index → code, unmapped labels */
    private function columns(Worksheet $ws, int $headerRow): array
    {
        $groupRow = $headerRow + 1;
        $subRow = $headerRow + 2;
        $last = Coordinate::columnIndexFromString($ws->getHighestColumn());
        $group = '';
        $columns = [];
        $unmapped = [];

        for ($c = 4; $c <= $last; $c++) {
            $g = trim((string) $ws->getCell([$c, $groupRow])->getValue());
            $s = trim((string) $ws->getCell([$c, $subRow])->getValue());
            if ($g !== '') {
                $group = $this->norm($g);
            }
            if ($g === '' && $s === '') {
                continue;
            }

            $groupKey = str_replace(['-', ' '], '', $group);
            $label = $s !== '' ? $s : $g;
            $key = ($s !== '' && in_array($groupKey, ['gsis', 'pagibig'], true)) ? $groupKey.'|'.$this->norm($s) : $this->norm($label);

            if (isset(self::MAP[$key])) {
                $columns[$c] = self::MAP[$key];
            } elseif (preg_match('/^16-\d{2}$/', $key)) {
                $columns[$c] = '@second';                                   // second half label follows the month length: 16-28 / 16-30 / 16-31
            } elseif (in_array($key, self::HELPERS, true)) {
                continue;                                                   // Accounting's scratch columns beside the form
            } elseif (! preg_match('/^[a-z]+$/i', $label) || ! isset(self::MONTHS[$this->norm($label)])) {   // a bare month name is a title, not a column
                $unmapped[] = $label;
            }
        }

        return [$columns, array_values(array_unique($unmapped))];
    }

    private function meta(Worksheet $ws): array
    {
        $text = '';
        for ($r = 1; $r <= 6; $r++) {
            for ($c = 1; $c <= Coordinate::columnIndexFromString($ws->getHighestColumn()); $c++) {
                $v = $ws->getCell([$c, $r])->getValue();
                if (is_string($v) && $v !== '') {
                    $text .= $v."\n";
                }
            }
        }
        preg_match('/Payroll No\.\s*:\s*(\S+)/i', $text, $no);
        preg_match('/Fund Cluster\s*:\s*(\S+)/i', $text, $fc);
        preg_match('/('.implode('|', array_keys(self::MONTHS)).')\s+\d+\s*-\s*\d+\s*,\s*(\d{4})/i', $text, $per);

        return [
            'payroll_no' => $no[1] ?? null, 'fund_cluster' => $fc[1] ?? null,
            'month' => isset($per[1]) ? self::MONTHS[mb_strtolower($per[1])] : null, 'year' => isset($per[2]) ? (int) $per[2] : null,
            'period_label' => $per[0] ?? null,
        ];
    }

    private function num(Worksheet $ws, int $col, int $row, array &$errors): float
    {
        try {
            $v = $ws->getCell([$col, $row])->getCalculatedValue();
        } catch (\Throwable) {
            $errors[] = Coordinate::stringFromColumnIndex($col).$row;

            return 0.0;
        }
        if (is_string($v) && str_starts_with($v, '#')) {
            $errors[] = Coordinate::stringFromColumnIndex($col).$row;

            return 0.0;
        }

        return is_numeric($v) ? round((float) $v, 2) : 0.0;
    }

    private function norm(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $s)));
    }
}
