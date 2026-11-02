<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollItem;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodEvent;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Release a paid payroll: post the loan ledger (Phase 2A), then bridge the period to a
 * PayrollBatch + payroll_items so the existing payslip e-mail flow and My Payslips keep working.
 */
class PayrollReleaseService
{
    public function __construct(private PayrollLoanService $loans)
    {
    }

    /** @return array{loans: array{posted:int,skipped:array}, batch_id:int, items:int} */
    public function release(PayrollPeriod $p, ?int $by): array
    {
        $p->refresh();
        if ($p->status !== 'paid') {
            throw new PayrollCertificationException($p->status === 'closed'
                ? 'This payroll has already been released.'
                : 'A payroll can be released only after the Cashier has signed (status: paid).');
        }

        $this->assertNoForeignPayslips($p);

        return DB::transaction(function () use ($p, $by) {
            $loans = $this->loans->postPeriod($p, $by);
            [$batch, $count, $overwrote] = $this->bridge($p, $by);

            $p->update(['status' => 'closed', 'closed_at' => now(), 'totals_json' => array_merge($p->totals_json ?? [], ['batch_id' => $batch->id])]);
            PayrollPeriodEvent::create(['period_id' => $p->id, 'event' => 'released', 'by_user_id' => $by, 'meta' => ['batch_id' => $batch->id, 'items' => $count]]);
            AuditLogger::log([
                'action' => 'payroll_released', 'auditable_type' => PayrollPeriod::class, 'auditable_id' => $p->id,
                'new_values' => ['batch_id' => $batch->id, 'items' => $count, 'loans_posted' => $loans['posted'], 'loans_skipped' => count($loans['skipped']), 'overwrote_existing_items' => $overwrote],
            ]);

            return ['loans' => $loans, 'batch_id' => $batch->id, 'items' => $count];
        });
    }

    /** Never overwrite payslips that already exist from another batch (e.g. the cashier's CSV upload). */
    private function assertNoForeignPayslips(PayrollPeriod $p): void
    {
        $ownBatch = PayrollBatch::where('payroll_no', $p->payroll_no)->value('id');
        $clash = PayrollItem::where('month', $p->month)->where('year', $p->year)
            ->whereIn('matched_user_id', $p->lines()->pluck('user_id'))
            ->when($ownBatch, fn ($q) => $q->where('batch_id', '<>', $ownBatch))
            ->with('employee:id,name')->get();

        if ($clash->isNotEmpty()) {
            throw new PayrollCertificationException('Payslips for '.$clash->count().' employee(s) already exist for this month from another upload ('
                .$clash->take(3)->map(fn ($i) => $i->employee?->name ?? $i->employee_name_raw)->implode('; ').'). Resolve that upload first so employees do not get two different payslips.');
        }
    }

    /** @return array{0: PayrollBatch, 1: int, 2: array<int,int>} */
    private function bridge(PayrollPeriod $p, ?int $by): array
    {
        $lines = $p->lines()->with(['amounts', 'user:id,employee_no'])->orderBy('serial')->get();
        $start = sprintf('%04d-%02d-01', $p->year, $p->month);
        $end = date('Y-m-d', mktime(0, 0, 0, $p->month + 1, 0, $p->year));

        $batch = PayrollBatch::updateOrCreate(['payroll_no' => $p->payroll_no], [
            'batch_type' => 'main', 'disbursement_type' => ['monthly_salary'], 'label' => 'Monthly Salary',
            'period_start' => $start, 'period_end' => $end, 'month' => $p->month, 'year' => $p->year,
            'fund_cluster' => $p->fund_cluster, 'entity_name' => 'PHILIPPINE SCIENCE HIGH SCHOOL CARAGA REGION CAMPUS',
            'uploaded_by' => $by ?? $p->created_by ?? $lines->first()?->user_id, 'status' => 'previewed', 'is_primary' => true, 'release_id' => null,
            'totals_gross' => round((float) $lines->sum('gross'), 2), 'totals_deductions' => round((float) $lines->sum('total_deductions'), 2), 'totals_net' => round((float) $lines->sum('net'), 2),
            'notes' => 'Released from the Payroll Workbench',
        ]);

        $columns = PayrollComponent::whereNotNull('maps_to_item_column')->pluck('maps_to_item_column', 'id');
        $overwrote = [];
        foreach ($lines as $line) {
            $data = [
                'excel_row_number' => $line->serial, 'employee_name_raw' => $line->name, 'matched_user_id' => $line->user_id, 'match_status' => 'matched',
                'employee_no' => $line->user?->employee_no, 'position' => $line->position,
                'gross_earnings' => $line->gross, 'total_deductions' => $line->total_deductions, 'net_pay' => $line->net,
                'first_half_amount' => $line->first_half, 'second_half_amount' => $line->second_half,
            ];
            foreach ($line->amounts as $a) {
                if (isset($columns[$a->component_id])) {
                    $data[$columns[$a->component_id]] = $a->amount;
                }
            }

            $item = PayrollItem::where('matched_user_id', $line->user_id)->where('month', $p->month)->where('year', $p->year)->first();
            if ($item) {
                $overwrote[] = $item->id;
                $item->update($data + ['batch_id' => $batch->id]);
            } else {
                $item = PayrollItem::create($data + ['batch_id' => $batch->id, 'month' => $p->month, 'year' => $p->year]);
            }
            DB::table('payroll_batch_items')->insertOrIgnore(['batch_id' => $batch->id, 'item_id' => $item->id]);
        }

        return [$batch, $lines->count(), $overwrote];
    }
}
