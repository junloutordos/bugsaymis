<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Services\AuditLogger;
use App\Services\Payroll\PayrollMatchService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Brings Accounting's monthly Excel payroll sheets into the MIS as read-only periods
 * (status closed, source import). Dry-run by default; with $apply the source workbook is first copied
 * to S3 and verified, then each month is written in its own transaction. Never attaches a row to a
 * guessed employee: unmatched names are reported and skipped; re-running tops up an imported month.
 */
class PayrollHistoryImporter
{
    public function __construct(private PayrollSheetParser $parser)
    {
    }

    /**
     * @param array<int,string> $sheetByMonth explicit month => sheet choice (default: the LAST sheet of a month)
     * @return array{months: array<int,array>, backup: ?string}
     */
    public function run(string $path, array $sheetByMonth, bool $apply, ?int $by, ?string $originalName = null, int $defaultYear = 2026, array $onlyMonths = []): array
    {
        $chosen = [];
        $report = [];
        $byMonth = [];
        foreach ($this->parser->sheetNames($path) as $name) {
            if ($m = $this->parser->monthOf($name)) {
                $byMonth[$m][] = $name;
            }
        }
        ksort($byMonth);
        if ($onlyMonths) {
            $byMonth = array_intersect_key($byMonth, array_flip($onlyMonths));
        }
        foreach ($byMonth as $m => $names) {
            $pick = $sheetByMonth[$m] ?? end($names);
            $chosen[$m] = $pick;
            foreach ($names as $other) {
                if ($other !== $pick) {
                    $report[] = $this->blank($m, $other, "duplicate sheet — '{$pick}' is used for this month");
                }
            }
        }

        $backup = null;
        if ($apply) {
            $backup = $this->backup($path, $originalName ?? basename($path));
        }

        $matcher = app(PayrollMatchService::class);
        foreach ($chosen as $month => $sheet) {
            $report[] = $this->month($path, $month, $sheet, $matcher, $apply, $by, $defaultYear);
        }
        usort($report, fn ($a, $b) => [$a['month'], $a['skipped_reason'] === null ? 1 : 0] <=> [$b['month'], $b['skipped_reason'] === null ? 1 : 0]);

        return ['months' => $report, 'backup' => $backup];
    }

    private function month(string $path, int $month, string $sheet, PayrollMatchService $matcher, bool $apply, ?int $by, int $defaultYear): array
    {
        $parsed = $this->parser->parse($path, $sheet);
        $meta = $parsed['meta'];
        $year = $meta['year'] ?? $defaultYear;
        $rows = $parsed['rows'];

        $items = $matcher->matchItems(array_map(fn ($r) => ['employee_name_raw' => $r['name'], 'employee_no' => '', 'position' => (string) $r['position']], $rows));
        $unmatched = [];
        $probable = [];
        $matched = [];
        foreach ($items as $i => $item) {
            if (($item['matched_user_id'] ?? null) === null) {
                $unmatched[] = $rows[$i]['name'];
            } elseif ($item['match_status'] === 'probable') {
                $probable[] = $rows[$i]['name'];            // a guess (last name + first initial): held back, never written; add an alias to accept it
            } else {
                $matched[$i] = (int) $item['matched_user_id'];
            }
        }

        $entry = $this->blank($month, $sheet, null) + [];
        $entry = array_merge($entry, [
            'payroll_no' => $meta['payroll_no'], 'rows' => count($rows), 'matched' => count($matched), 'unmatched' => $unmatched, 'probable' => $probable,
            'error_cells' => array_sum(array_map(fn ($r) => count($r['error_cells']), $rows)), 'unmapped_columns' => $parsed['unmapped_columns'],
            'unknown_components' => $this->unknownComponents($rows),
        ]);

        $existing = PayrollPeriod::where('year', $year)->where('month', $month)->first();
        if ($existing && ! $existing->isImported()) {
            $entry['skipped_reason'] = 'a payroll period for this month already exists in the MIS';

            return $entry;
        }
        if (! $apply) {
            $entry['period_id'] = $existing?->id;

            return $entry;
        }

        $entry['period_id'] = DB::transaction(function () use ($existing, $year, $month, $meta, $rows, $matched, $by, $parsed) {
            $period = $existing ?? PayrollPeriod::create([
                'year' => $year, 'month' => $month, 'payroll_no' => $this->uniqueNo($meta['payroll_no'] ?: sprintf('HIST-%04d-%02d', $year, $month)),
                'fund_cluster' => $meta['fund_cluster'] ?: config('payroll.fund_cluster'), 'status' => 'closed', 'source' => 'import',
                'attendance_year' => Carbon::create($year, $month, 1)->subMonth()->year, 'attendance_month' => Carbon::create($year, $month, 1)->subMonth()->month,
                'computed_at' => now(), 'closed_at' => now(), 'created_by' => $by,
            ]);

            $components = PayrollComponent::pluck('id', 'code');
            $have = $period->lines()->pluck('user_id')->flip();
            $serialBase = (int) $period->lines()->max('serial');
            $added = 0;
            foreach ($rows as $i => $r) {
                $uid = $matched[$i] ?? null;
                if (! $uid || $have->has($uid)) {
                    continue;
                }
                $have[$uid] = true;
                $line = $period->lines()->create([
                    'user_id' => $uid, 'serial' => ++$serialBase, 'section' => $r['section'], 'name' => $r['name'], 'position' => $r['position'],
                    'basic' => $r['amounts']['BASIC'] ?? 0, 'pera' => $r['amounts']['PERA'] ?? 0, 'gross' => $r['gross'], 'total_deductions' => $r['total_deductions'],
                    'net' => $r['net'], 'first_half' => $r['first_half'], 'second_half' => $r['second_half'], 'salary_source' => 'import',
                ]);
                foreach ($r['amounts'] as $code => $amount) {
                    if (isset($components[$code]) && ($amount != 0.0 || in_array($code, ['BASIC', 'PERA'], true))) {
                        $line->amounts()->create(['component_id' => $components[$code], 'amount' => $amount, 'origin' => 'manual', 'note' => 'Imported from Accounting\'s Excel']);
                    }
                }
                $added++;
            }

            $lines = $period->lines()->get();
            $by2 = fn ($c) => ['headcount' => $c->count(), 'gross' => round((float) $c->sum('gross'), 2), 'deductions' => round((float) $c->sum('total_deductions'), 2), 'net' => round((float) $c->sum('net'), 2)];
            $period->update(['totals_json' => $by2($lines) + ['sections' => ['STAFF' => $by2($lines->where('section', 'STAFF')), 'FACULTY' => $by2($lines->where('section', 'FACULTY'))]]]);
            AuditLogger::log(['action' => 'payroll_history_imported', 'auditable_type' => PayrollPeriod::class, 'auditable_id' => $period->id,
                'new_values' => ['sheet_month' => $month, 'lines_added' => $added, 'unmatched' => count($rows) - count($matched)]]);

            return $period->id;
        });

        return $entry;
    }

    /** Component codes the sheet carries amounts for that are missing from payroll_components (they would be dropped silently). */
    private function unknownComponents(array $rows): array
    {
        $known = PayrollComponent::pluck('code')->flip();
        $codes = [];
        foreach ($rows as $r) {
            foreach ($r['amounts'] as $code => $amount) {
                if ($amount != 0.0 && ! $known->has($code)) {
                    $codes[$code] = true;
                }
            }
        }
        ksort($codes);

        return array_keys($codes);
    }

    private function backup(string $path, string $name): string
    {
        $key = 'backups/payroll-history/'.now()->format('Ymd-His').'/'.$name;
        Storage::disk('s3')->put($key, file_get_contents($path));
        if (! Storage::disk('s3')->exists($key)) {
            throw new RuntimeException('The S3 backup of the workbook could not be verified — nothing was imported.');
        }

        return $key;
    }

    private function uniqueNo(string $no): string
    {
        while (PayrollPeriod::where('payroll_no', $no)->exists()) {
            $no .= '-H';
        }

        return $no;
    }

    private function blank(int $month, string $sheet, ?string $reason): array
    {
        return ['month' => $month, 'sheet' => $sheet, 'payroll_no' => null, 'rows' => 0, 'matched' => 0, 'unmatched' => [], 'probable' => [],
            'error_cells' => 0, 'unmapped_columns' => [], 'unknown_components' => [], 'skipped_reason' => $reason, 'period_id' => null];
    }
}
