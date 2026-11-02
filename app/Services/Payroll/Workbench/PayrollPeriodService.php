<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Period lifecycle and every hand edit on the workbench (all audited, all blocked once closed). */
class PayrollPeriodService
{
    public function __construct(
        private PayrollComputeService $compute,
        private PayrollFlagService $flags,
        private PayrollFeedService $feed,
        private PayrollRosterService $roster,
    ) {
    }

    public function create(int $year, int $month, ?int $by): PayrollPeriod
    {
        if (Carbon::create($year, $month, 1)->lt(Carbon::parse(config('payroll.go_live').'-01'))) {
            throw new PayrollPeriodException('Payroll in the MIS starts at '.Carbon::parse(config('payroll.go_live').'-01')->format('F Y').'. Earlier months stay in Accounting\'s Excel.');
        }
        if (PayrollPeriod::where('year', $year)->where('month', $month)->exists()) {
            throw new PayrollPeriodException('A payroll period for '.Carbon::create($year, $month, 1)->format('F Y').' already exists.');
        }

        [$ay, $am] = $this->feed->attendanceMonth($year, $month);
        $seq = PayrollPeriod::where('year', $year)->count() + 1;
        do {
            $no = sprintf('%04d-%02d-%03d', $year, $month, $seq++);
        } while (PayrollPeriod::where('payroll_no', $no)->exists());

        try {
            $period = PayrollPeriod::create([
                'year' => $year, 'month' => $month, 'payroll_no' => $no, 'fund_cluster' => config('payroll.fund_cluster'),
                'status' => 'draft', 'attendance_year' => $ay, 'attendance_month' => $am, 'created_by' => $by,
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw new PayrollPeriodException('Another user just started that payroll period. Reload the page.');
        }
        $this->audit('payroll_period_created', $period, ['payroll_no' => $no]);

        return $period;
    }

    /** @param array{payroll_no?: string, fund_cluster?: string, ors_burs_no?: ?string, jev_no?: ?string} $data */
    public function updateMeta(PayrollPeriod $period, array $data, ?int $by): PayrollPeriod
    {
        $this->assertEditable($period);
        $data = array_intersect_key($data, array_flip(['payroll_no', 'fund_cluster', 'ors_burs_no', 'ors_date', 'jev_no', 'jev_date']));
        if (isset($data['payroll_no']) && PayrollPeriod::where('payroll_no', $data['payroll_no'])->where('id', '<>', $period->id)->exists()) {
            throw new PayrollPeriodException('That Payroll No. is already used by another period.');
        }
        $old = $period->only(array_keys($data));
        $period->update($data);
        $this->audit('payroll_period_updated', $period, ['from' => $old, 'to' => $data]);

        return $period->fresh();
    }

    public function setAmount(PayrollPeriodLine $line, PayrollComponent $component, float $amount, string $note, ?int $by): PayrollLineAmount
    {
        $period = $line->period;
        $this->assertEditable($period);
        $note = trim($note);

        $row = PayrollLineAmount::firstOrNew(['line_id' => $line->id, 'component_id' => $component->id]);
        $old = $row->exists ? (float) $row->amount : 0.0;
        $handEntry = in_array($component->calc, ['manual', 'loan'], true);

        if ($handEntry || in_array($row->origin, ['manual', 'override'], true)) {
            $origin = $row->exists && $row->origin === 'override' ? 'override' : ($handEntry ? 'manual' : 'override');
            if ($origin === 'override' && $row->origin !== 'override' && $note === '') {
                throw new PayrollPeriodException('A note is required to override a computed amount.');
            }
        } else {
            if ($note === '') {
                throw new PayrollPeriodException('A note is required to override a computed amount.');
            }
            $origin = 'override';
        }

        $row->fill([
            'amount' => round($amount, 2), 'origin' => $origin, 'note' => $note !== '' ? $note : $row->note, 'updated_by' => $by,
            'auto_value' => $origin === 'override' ? ($row->auto_value ?? ($row->exists ? $old : null)) : null,
        ])->save();

        $this->afterEdit($line);
        $this->audit('payroll_amount_set', $line, ['employee' => $line->name, 'component' => $component->code, 'from' => $old, 'to' => round($amount, 2), 'note' => $note]);

        return $row->fresh();
    }

    public function clearOverride(PayrollLineAmount $amount, ?int $by): PayrollLineAmount
    {
        $line = $amount->line;
        $this->assertEditable($line->period);
        if ($amount->origin !== 'override') {
            throw new PayrollPeriodException('Only an overridden amount can be restored.');
        }

        $component = $amount->component;
        $from = (float) $amount->amount;
        $amount->update([
            'origin' => $component->calc === 'lates_feed' ? 'feed' : 'auto',
            'auto_value' => null, 'note' => null, 'updated_by' => $by,
        ]);
        $this->compute->refreshLine($line->period, $line->fresh(), $by);   // puts the current rule value back
        $amount->refresh();

        $this->afterEdit($line);
        $this->audit('payroll_override_cleared', $line, ['employee' => $line->name, 'component' => $component->code, 'from' => $from, 'to' => (float) $amount->amount]);

        return $amount->fresh();
    }

    /** A hand-typed loan cell goes back to the loans ledger value. */
    public function restoreLedger(PayrollLineAmount $amount, ?int $by): PayrollLineAmount
    {
        $line = $amount->line;
        $this->assertEditable($line->period);
        $component = $amount->component;
        if ($component->calc !== 'loan' || $amount->origin !== 'manual') {
            throw new PayrollPeriodException('Only a hand-typed loan amount can go back to the loans ledger.');
        }

        $from = (float) $amount->amount;
        $amount->update(['origin' => 'ledger', 'note' => null, 'updated_by' => $by]);
        $this->compute->refreshLine($line->period, $line->fresh(), $by);
        $amount->refresh();

        $this->afterEdit($line);
        $this->audit('payroll_override_cleared', $line, ['employee' => $line->name, 'component' => $component->code, 'from' => $from, 'to' => (float) $amount->amount]);

        return $amount;
    }

    public function setDaysEmployed(PayrollPeriodLine $line, int $days, string $note, ?int $by): PayrollPeriodLine
    {
        $period = $line->period;
        $this->assertEditable($period);
        if (trim($note) === '') {
            throw new PayrollPeriodException('A note is required to change the working days.');
        }
        if ($days < 0 || $days > (int) $line->days_in_month) {
            throw new PayrollPeriodException("Working days must be between 0 and {$line->days_in_month}.");
        }

        $from = $line->days_employed;
        $line->update(['days_override' => $days]);
        $this->compute->refreshLine($period, $line->fresh(), $by);
        $this->flags->applyToPeriod($period, $line->user_id);
        $this->audit('payroll_days_set', $line, ['employee' => $line->name, 'from' => $from, 'to' => $days, 'note' => trim($note)]);

        return $line->fresh();
    }

    public function addEmployee(PayrollPeriod $period, User $user, string $reason, ?int $by): PayrollPeriodLine
    {
        $this->assertEditable($period);
        if (trim($reason) === '') {
            throw new PayrollPeriodException('A reason is required to add an employee.');
        }
        if ($period->lines()->where('user_id', $user->id)->exists()) {
            throw new PayrollPeriodException("{$user->name} is already on this payroll.");
        }

        return DB::transaction(function () use ($period, $user, $reason, $by) {
        $onRoster = $this->roster->forMonth($period->year, $period->month)->contains(fn ($r) => $r['user']->id === $user->id);
        $period->update(['excluded_user_ids' => array_values(array_diff($period->excluded_user_ids ?? [], [$user->id]))]);

        $row  = $this->compute->manualRow($period, $user);
        $line = $period->lines()->create([
            'user_id' => $user->id, 'serial' => (int) $period->lines()->max('serial') + 1, 'section' => $row['section'],
            'name' => $user->name, 'position' => $user->position, 'is_manual_add' => ! $onRoster,
        ]);
        $this->compute->refreshLine($period, $line, $by);
        $this->flags->applyToPeriod($period, $user->id);
        $this->audit('payroll_employee_added', $line, ['employee' => $user->name, 'reason' => trim($reason)]);

        return $line->fresh();
        });
    }

    public function removeEmployee(PayrollPeriodLine $line, string $reason, ?int $by): void
    {
        $period = $line->period;
        $this->assertEditable($period);
        if (trim($reason) === '') {
            throw new PayrollPeriodException('A reason is required to remove an employee.');
        }

        DB::transaction(function () use ($line, $period, $reason) {
            if (! $line->is_manual_add) {
                $period->update(['excluded_user_ids' => array_values(array_unique(array_merge($period->excluded_user_ids ?? [], [$line->user_id])))]);
            }
            $this->audit('payroll_employee_removed', $line, ['employee' => $line->name, 'reason' => trim($reason)]);
            $line->delete();
            $period->update(['totals_json' => $this->compute->totals($period)]);
        });
    }

    private function afterEdit(PayrollPeriodLine $line): void
    {
        $this->compute->recomputeTotals($line->fresh('amounts'));
        $this->flags->applyToPeriod($line->period, $line->user_id);
        $line->period->update(['totals_json' => $this->compute->totals($line->period)]);
    }

    private function assertEditable(PayrollPeriod $period): void
    {
        if (! $period->isEditable()) {
            throw new PayrollPeriodException(in_array($period->status, ['in_certification', 'approved', 'paid'], true)
                ? 'This payroll is in certification — reopen it to make changes.'
                : 'This payroll period is closed and cannot be edited.');
        }
    }

    private function audit(string $action, \Illuminate\Database\Eloquent\Model $model, array $values): void
    {
        AuditLogger::log(['action' => $action, 'auditable_type' => $model::class, 'auditable_id' => $model->getKey(), 'new_values' => $values]);
    }
}
