<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollLoan;
use App\Models\Payroll\PayrollLoanEntry;
use App\Models\Payroll\PayrollPeriod;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Employee loans and recurring deductions: CRUD (always audited, reasons required),
 * the per-month schedule the workbench reads, and the release-time ledger posting.
 * Money is handled in integer centavos.
 */
class PayrollLoanService
{
    // ── CRUD ────────────────────────────────────────────────────────────────

    /** @param array{lender:string,monthly_amortization:float|string,start_period:string,reference_no?:?string,principal?:mixed,term_months?:?int,end_period?:?string,opening_balance?:mixed,notes?:?string} $data */
    public function create(User $user, PayrollComponent $component, array $data, ?int $by): PayrollLoan
    {
        if ($component->calc !== 'loan' || ! $component->is_active) {
            throw new PayrollLoanException('That deduction type is not a loan type.');
        }
        if (! in_array($data['lender'] ?? null, PayrollLoan::LENDERS, true)) {
            throw new PayrollLoanException('Choose a lender: '.implode(', ', PayrollLoan::LENDERS).'.');
        }
        if ((float) ($data['monthly_amortization'] ?? 0) <= 0) {
            throw new PayrollLoanException('The monthly amortization must be greater than zero.');
        }

        $start = Carbon::parse($data['start_period'])->startOfMonth();
        $term  = ! empty($data['term_months']) ? (int) $data['term_months'] : null;
        $end   = ! empty($data['end_period']) ? Carbon::parse($data['end_period'])->startOfMonth()
            : ($term ? $start->copy()->addMonths($term - 1) : null);
        $opening = isset($data['opening_balance']) && $data['opening_balance'] !== '' ? round((float) $data['opening_balance'], 2) : null;

        $loan = PayrollLoan::create([
            'user_id' => $user->id, 'component_id' => $component->id, 'lender' => $data['lender'],
            'reference_no' => $data['reference_no'] ?? null,
            'principal' => isset($data['principal']) && $data['principal'] !== '' ? round((float) $data['principal'], 2) : null,
            'monthly_amortization' => round((float) $data['monthly_amortization'], 2),
            'term_months' => $term, 'start_period' => $start->toDateString(), 'end_period' => $end?->toDateString(),
            'opening_balance' => $opening, 'balance' => $opening, 'status' => 'active',
            'notes' => $data['notes'] ?? null, 'created_by' => $by, 'updated_by' => $by,
        ]);
        $this->audit('payroll_loan_created', $loan, ['employee' => $user->name, 'type' => $component->code, 'amortization' => (float) $loan->monthly_amortization]);

        return $loan;
    }

    public function update(PayrollLoan $loan, array $data, string $reason, ?int $by): PayrollLoan
    {
        $this->needReason($reason);
        if (! in_array($loan->status, ['active', 'paused'], true)) {
            throw new PayrollLoanException("A {$loan->status} loan cannot be edited. Record a balance adjustment instead.");
        }
        $allowed = array_intersect_key($data, array_flip(['reference_no', 'principal', 'monthly_amortization', 'term_months', 'end_period', 'balance', 'notes']));
        if (isset($allowed['monthly_amortization']) && (float) $allowed['monthly_amortization'] <= 0) {
            throw new PayrollLoanException('The monthly amortization must be greater than zero.');
        }
        if (array_key_exists('end_period', $allowed) && $allowed['end_period']) {
            $allowed['end_period'] = Carbon::parse($allowed['end_period'])->startOfMonth()->toDateString();
        }

        if (! empty($allowed['end_period']) && Carbon::parse($allowed['end_period'])->lt($loan->start_period)) {
            throw new PayrollLoanException('The last deduction month cannot be before the first one.');
        }

        $old = $loan->only(array_keys($allowed));
        $loan->update($allowed + ['updated_by' => $by]);
        $this->audit('payroll_loan_updated', $loan, ['from' => $old, 'to' => $allowed, 'reason' => trim($reason)]);

        return $loan->fresh();
    }

    public function pause(PayrollLoan $loan, string $reason, ?int $by): PayrollLoan
    {
        return $this->transition($loan, ['active'], 'paused', 'payroll_loan_paused', $reason, $by);
    }

    public function resume(PayrollLoan $loan, string $reason, ?int $by): PayrollLoan
    {
        return $this->transition($loan, ['paused'], 'active', 'payroll_loan_resumed', $reason, $by);
    }

    public function cancel(PayrollLoan $loan, string $reason, ?int $by): PayrollLoan
    {
        return $this->transition($loan, ['active', 'paused'], 'cancelled', 'payroll_loan_cancelled', $reason, $by);
    }

    /** Append-only correction (e.g. a lump-sum payment): lowers the balance; never below zero. */
    public function adjust(PayrollLoan $loan, float $amount, string $reason, ?int $by): PayrollLoanEntry
    {
        $this->needReason($reason);
        if ($amount == 0.0) {
            throw new PayrollLoanException('Enter a non-zero amount.');
        }

        if ($loan->status === 'cancelled') {
            throw new PayrollLoanException('A cancelled loan cannot be adjusted.');
        }

        return DB::transaction(function () use ($loan, $amount, $reason, $by) {
            $after = $this->lowerBalance($loan, $this->cents($amount));
            if ($amount < 0 && $loan->status === 'completed' && $after !== null && $after > 0) {
                $loan->update(['status' => 'active']);            // a reversed payment puts the loan back on the schedule
            }
            $entry = PayrollLoanEntry::create([
                'loan_id' => $loan->id, 'year' => now()->year, 'month' => now()->month, 'amount' => round($amount, 2),
                'balance_after' => $after, 'source' => 'adjustment', 'reason' => trim($reason), 'created_by' => $by,
            ]);
            $this->audit('payroll_loan_adjusted', $loan, ['amount' => round($amount, 2), 'balance_after' => $after, 'reason' => trim($reason)]);

            return $entry;
        });
    }

    // ── Schedule ────────────────────────────────────────────────────────────

    public function scheduledAmount(PayrollLoan $loan, Carbon $month): float
    {
        if (! $loan->isScheduledFor($month)) {
            return 0.0;
        }
        $amort = $this->cents((float) $loan->monthly_amortization);

        return ($loan->balance === null ? $amort : min($amort, $this->cents((float) $loan->balance))) / 100;
    }

    /** @return array{amount: float, loans: array<int,array{loan_id:int,amount:float}>} */
    public function scheduledFor(int $userId, int $componentId, Carbon $month): array
    {
        $loans = PayrollLoan::where('user_id', $userId)->where('component_id', $componentId)->where('status', 'active')->get();
        $rows = [];
        $sum = 0;
        foreach ($loans as $l) {
            $a = $this->scheduledAmount($l, $month);
            if ($a > 0) {
                $rows[] = ['loan_id' => $l->id, 'amount' => $a];
                $sum += $this->cents($a);
            }
        }

        return ['amount' => $sum / 100, 'loans' => $rows];
    }

    /** @return array<int,array<int,float>> [userId][componentId] => summed scheduled amount */
    public function scheduledMap(Carbon $month, array $userIds): array
    {
        $sums = [];
        PayrollLoan::whereIn('user_id', $userIds)->where('status', 'active')->get()->each(function (PayrollLoan $l) use ($month, &$sums) {
            $a = $this->scheduledAmount($l, $month);
            if ($a > 0) {
                $sums[$l->user_id][$l->component_id] = ($sums[$l->user_id][$l->component_id] ?? 0) + $this->cents($a);
            }
        });

        return array_map(fn ($byComp) => array_map(fn ($c) => (float) ($c / 100), $byComp), $sums);
    }

    // ── Release posting ─────────────────────────────────────────────────────

    /**
     * Write the payment ledger for a released period. A component whose payroll cell differs from
     * the schedule (hand edit) is skipped and reported — never silently mis-posted. Idempotent.
     *
     * @return array{posted: int, skipped: array<int,array{loan_id:int,user_id:int,component:string,reason:string}>}
     */
    public function postPeriod(PayrollPeriod $period, ?int $by): array
    {
        $month = Carbon::create($period->year, $period->month, 1);
        $out = ['posted' => 0, 'skipped' => []];

        return DB::transaction(function () use ($period, $month, $by, &$out) {
            $done = PayrollLoanEntry::where('period_id', $period->id)->where('source', 'period')->pluck('loan_id')->flip();
            $loans = PayrollLoan::with('component')->where('status', 'active')->get()
                ->filter(fn (PayrollLoan $l) => ! $done->has($l->id) && $l->isScheduledFor($month));
            $lines = $period->lines()->get()->keyBy('user_id');
            $cells = PayrollLineAmount::whereIn('line_id', $lines->pluck('id'))->get()->groupBy('line_id');

            foreach ($loans->groupBy(fn ($l) => $l->user_id.':'.$l->component_id) as $group) {
                $first = $group->first();
                $sum = $group->sum(fn ($l) => $this->cents($this->scheduledAmount($l, $month)));
                $line = $lines->get($first->user_id);

                if (! $line) {
                    $this->skip($out, $group, 'not_on_payroll');
                    continue;
                }
                $cell = ($cells->get($line->id) ?? collect())->firstWhere('component_id', $first->component_id);
                if (! $cell || $this->cents((float) $cell->amount) !== $sum) {
                    $this->skip($out, $group, 'cell_differs');
                    continue;
                }

                foreach ($group as $loan) {
                    $amount = $this->scheduledAmount($loan, $month);
                    $after = $this->lowerBalance($loan, $this->cents($amount), $month);
                    PayrollLoanEntry::create([
                        'loan_id' => $loan->id, 'period_id' => $period->id, 'year' => $period->year, 'month' => $period->month,
                        'amount' => $amount, 'balance_after' => $after, 'source' => 'period', 'created_by' => $by,
                    ]);
                    $out['posted']++;
                }
            }

            if ($out['posted'] > 0) {
                $this->audit('payroll_loan_posted', $period, ['posted' => $out['posted'], 'skipped' => count($out['skipped'])]);
            }

            return $out;
        });
    }

    // ── Import ──────────────────────────────────────────────────────────────

    /**
     * Create loans from the loan columns of a month's uploaded payroll items (balance unknown).
     * Skips an employee/type that already has an active loan with the same amortization.
     *
     * @return array{would_create: int, created: int, skipped: int, rows: array<int,array>}
     */
    public function importFromPayrollItems(int $year, int $month, bool $apply, ?int $by): array
    {
        $components = PayrollComponent::where('calc', 'loan')->where('is_active', true)->whereNotNull('maps_to_item_column')->get();
        $out = ['would_create' => 0, 'created' => 0, 'skipped' => 0, 'rows' => []];

        $items = \App\Models\Payroll\PayrollItem::where('year', $year)->where('month', $month)->whereNotNull('matched_user_id')->get();
        foreach ($items as $item) {
            $user = User::find($item->matched_user_id);
            if (! $user) {
                continue;
            }
            foreach ($components as $c) {
                $value = round((float) ($item->{$c->maps_to_item_column} ?? 0), 2);
                if ($value <= 0) {
                    continue;
                }
                $exists = PayrollLoan::where('user_id', $user->id)->where('component_id', $c->id)->where('status', 'active')
                    ->where('monthly_amortization', $value)->exists();
                if ($exists) {
                    $out['skipped']++;
                    continue;
                }
                $out['would_create']++;
                $out['rows'][] = ['user_id' => $user->id, 'name' => $user->name, 'component' => $c->code, 'amount' => $value];
                if ($apply) {
                    $this->create($user, $c, [
                        'lender' => $this->lenderFor($c), 'monthly_amortization' => $value,
                        'start_period' => sprintf('%04d-%02d-01', $year, $month), 'notes' => sprintf('Imported from payroll upload %04d-%02d', $year, $month),
                    ], $by);
                    $out['created']++;
                }
            }
        }

        return $out;
    }

    private function lenderFor(PayrollComponent $c): string
    {
        return match (true) {
            $c->group === 'GSIS loans' => 'GSIS',
            $c->group === 'Pag-IBIG' => 'PAGIBIG',
            $c->code === 'COOP' => 'COOP',
            $c->code === 'LANDBANK' => 'LANDBANK',
            default => 'OTHER',
        };
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /** Lower the balance (when known), complete the loan at zero or at its end month; returns balance_after. */
    private function lowerBalance(PayrollLoan $loan, int $cents, ?Carbon $postedMonth = null): ?float
    {
        $after = null;
        if ($loan->balance !== null) {
            $left = max(0, $this->cents((float) $loan->balance) - $cents);
            $after = $left / 100;
            $loan->balance = $after;
        }

        // At the end month a loan completes only when nothing is owed (or the balance is unknown); money left
        // over stays active so the "past its end date" flag surfaces it instead of silently dropping it.
        $done = ($after !== null && $after <= 0)
            || ($loan->balance === null && $postedMonth && $loan->end_period && $loan->end_period->isSameMonth($postedMonth));
        if ($done) {
            $loan->status = 'completed';
        }
        $loan->save();

        return $after;
    }

    private function transition(PayrollLoan $loan, array $from, string $to, string $action, string $reason, ?int $by): PayrollLoan
    {
        $this->needReason($reason);
        if (! in_array($loan->status, $from, true)) {
            throw new PayrollLoanException("A {$loan->status} loan cannot be changed to {$to}.");
        }
        $loan->update(['status' => $to, 'updated_by' => $by]);
        $this->audit($action, $loan, ['reason' => trim($reason)]);

        return $loan->fresh();
    }

    private function skip(array &$out, $group, string $reason): void
    {
        foreach ($group as $l) {
            $out['skipped'][] = ['loan_id' => $l->id, 'user_id' => $l->user_id, 'component' => $l->component->code, 'reason' => $reason];
        }
    }

    private function needReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new PayrollLoanException('A reason is required.');
        }
    }

    private function cents(float $pesos): int
    {
        return (int) round($pesos * 100);
    }

    private function audit(string $action, Model $model, array $values): void
    {
        AuditLogger::log(['action' => $action, 'auditable_type' => $model::class, 'auditable_id' => $model->getKey(), 'new_values' => $values]);
    }
}
