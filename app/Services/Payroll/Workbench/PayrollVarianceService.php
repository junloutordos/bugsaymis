<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollVarianceRun;
use App\Services\Payroll\PayrollMatchService;

/**
 * Compares a parsed accountant sheet with a MIS payroll period, employee by employee and component by
 * component. |difference| ≤ ₱0.05 is rounding; larger is real; employees on one side only are listed.
 */
class PayrollVarianceService
{
    public const ROUNDING_CENTS = 5;

    /** @return array{summary: array, details: array<int,array>} */
    public function compare(PayrollPeriod $p, array $parsed): array
    {
        $labels = PayrollComponent::pluck('label', 'code')->all() + ['GROSS' => 'Gross Amount Earned', 'TOTAL_DEDUCTIONS' => 'Total Deductions', 'NET' => 'Net Amount Due'];
        $ids = PayrollComponent::pluck('code', 'id')->all();

        $rows = $parsed['rows'];
        $items = app(PayrollMatchService::class)->matchItems(array_map(fn ($r) => ['employee_name_raw' => $r['name'], 'employee_no' => '', 'position' => (string) $r['position']], $rows));
        $lines = $p->lines()->with('amounts')->get()->keyBy('user_id');

        $details = [];
        $matched = 0;
        $seen = [];
        foreach ($rows as $i => $row) {
            $uid = $items[$i]['matched_user_id'] ?? null;
            $line = $uid ? $lines->get($uid) : null;
            if (! $line) {
                $details[] = $this->detail($row['name'], 'missing_in_mis', null, null, null, null, $labels);

                continue;
            }
            if (isset($seen[$uid])) {
                $dup = $this->detail($row['name'], 'missing_in_mis', null, null, null, null, $labels);
                $dup['label'] = 'Duplicate row in the Excel';
                $details[] = $dup;

                continue;
            }
            $matched++;
            $seen[$uid] = true;

            $mis = [];
            foreach ($line->amounts as $a) {
                if (isset($ids[$a->component_id])) {
                    $mis[$ids[$a->component_id]] = (float) $a->amount;
                }
            }
            $pairs = [];
            foreach (array_unique(array_merge(array_keys($row['amounts']), array_keys($mis))) as $code) {
                if (! isset($row['amounts'][$code]) && ! isset($labels[$code])) {
                    continue;
                }
                $pairs[$code] = [$row['amounts'][$code] ?? 0.0, $mis[$code] ?? 0.0];
            }
            $pairs['GROSS'] = [$row['gross'], (float) $line->gross];
            $pairs['TOTAL_DEDUCTIONS'] = [$row['total_deductions'], (float) $line->total_deductions];
            $pairs['NET'] = [$row['net'], (float) $line->net];

            foreach ($pairs as $code => [$excel, $misVal]) {
                $diff = (int) round($misVal * 100) - (int) round($excel * 100);
                if ($diff === 0) {
                    continue;
                }
                $kind = abs($diff) <= self::ROUNDING_CENTS ? 'rounding' : 'real';
                $details[] = $this->detail($row['name'], $kind, $code, round($excel, 2), round($misVal, 2), $diff / 100, $labels);
            }
        }
        foreach ($lines as $uid => $line) {
            if (! isset($seen[$uid])) {
                $details[] = $this->detail($line->name, 'missing_in_excel', null, null, null, null, $labels);
            }
        }

        $order = ['real' => 0, 'missing_in_mis' => 1, 'missing_in_excel' => 2, 'rounding' => 3];
        usort($details, fn ($a, $b) => [$order[$a['kind']], -abs((float) $a['diff'])] <=> [$order[$b['kind']], -abs((float) $b['diff'])]);

        $mis = ['gross' => round((float) $lines->sum('gross'), 2), 'total_deductions' => round((float) $lines->sum('total_deductions'), 2), 'net' => round((float) $lines->sum('net'), 2)];
        $excel = array_map(fn ($v) => round($v, 2), $parsed['totals']);
        $count = fn ($k) => count(array_filter($details, fn ($d) => $d['kind'] === $k));

        return [
            'summary' => [
                'employees_excel' => count($rows), 'employees_mis' => $lines->count(), 'matched' => $matched,
                'missing_in_mis' => $count('missing_in_mis'), 'missing_in_excel' => $count('missing_in_excel'),
                'rounding' => $count('rounding'), 'real' => $count('real'),
                'totals' => ['excel' => $excel, 'mis' => $mis, 'diff' => [
                    'gross' => round($mis['gross'] - $excel['gross'], 2), 'total_deductions' => round($mis['total_deductions'] - $excel['total_deductions'], 2), 'net' => round($mis['net'] - $excel['net'], 2),
                ]],
            ],
            'details' => $details,
        ];
    }

    public function record(PayrollPeriod $p, array $result, string $filename, string $sheet, ?string $s3Key, ?int $by): PayrollVarianceRun
    {
        return PayrollVarianceRun::create([
            'period_id' => $p->id, 'filename' => $filename, 'sheet_name' => $sheet, 's3_key' => $s3Key,
            'summary' => $result['summary'], 'details' => $result['details'], 'created_by' => $by,
        ]);
    }

    private function detail(string $name, string $kind, ?string $code, ?float $excel, ?float $mis, ?float $diff, array $labels): array
    {
        return ['name' => $name, 'kind' => $kind, 'component' => $code, 'label' => $code ? ($labels[$code] ?? $code) : null, 'excel' => $excel, 'mis' => $mis, 'diff' => $diff];
    }
}
