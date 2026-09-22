<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveTardinessDeductionLine;
use App\Support\HR\CscTimeConversion;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Monthly Lates & Undertime deductions (CSC MC 41 s.1998 Sec. 34): one draft per
 * Plantilla employee per month, built from dtr_records, reviewed by HR, then posted
 * to the leave-credit ledger (Track A, VL) or advised as a salary deduction (Track B).
 */
class LeaveTardinessService
{
    public function __construct(
        private EmployeeMonthlySalaryResolver $salary,
        private LeaveCreditService $credits,
    ) {}

    // ── Period & eligibility ──────────────────────────────────────────────────

    public function firstMonth(): Carbon
    {
        return Carbon::parse(config('leave_tardiness.first_month').'-01')->startOfMonth();
    }

    public function assertMonthAllowed(int $year, int $month): void
    {
        if (Carbon::create($year, $month, 1)->startOfMonth()->lt($this->firstMonth())) {
            throw new RuntimeException(
                'Lates & Undertime processing starts with '.$this->firstMonth()->format('F Y')
                .'; earlier months were deducted manually.'
            );
        }
    }

    /** @return array{0: Carbon, 1: Carbon} first and last day of the month */
    public function periodBounds(int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();

        return [$start, $start->copy()->endOfMonth()->startOfDay()];
    }

    public function eligibleEmployees(): Collection
    {
        return User::employees()
            ->whereIn('emp_category', LeaveCreditService::CREDIT_ADMIN_CATEGORIES)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'inactive'))
            ->orderBy('name')
            ->get();
    }

    // ── Prepare ───────────────────────────────────────────────────────────────

    public function prepare(int $year, int $month): Collection
    {
        $this->assertMonthAllowed($year, $month);

        return $this->eligibleEmployees()
            ->map(fn (User $user) => $this->prepareFor($user, $year, $month))
            ->values();
    }

    /**
     * Create or refresh the current draft. A posted row is returned untouched; after a
     * void the next revision is opened as a fresh draft.
     */
    public function prepareFor(User $user, int $year, int $month): LeaveTardinessDeduction
    {
        $this->assertMonthAllowed($year, $month);

        return DB::transaction(function () use ($user, $year, $month) {
            $current = LeaveTardinessDeduction::where('user_id', $user->id)
                ->where('year', $year)->where('month', $month)
                ->orderByDesc('revision')
                ->lockForUpdate()
                ->first();

            if ($current && $current->status === 'posted') {
                return $current;
            }

            if (! $current || $current->status === 'voided') {
                $current = LeaveTardinessDeduction::create([
                    'user_id'  => $user->id,
                    'year'     => $year,
                    'month'    => $month,
                    'revision' => ($current->revision ?? 0) + 1,
                    'status'   => 'draft',
                ]);
            }

            $current->basis = $this->credits->isEntitledToLeaveCredits($user) ? 'leave_credit' : 'salary';
            $current->save();

            if ($current->basis === 'salary') {
                // Track B employees have no credits to charge — SL charging is not available.
                $current->lines()->where('charge_to', 'SL')->update(['charge_to' => 'VL', 'sl_application_id' => null]);
            }

            $this->syncLines($current);

            return $this->recompute($current);
        });
    }

    /** One line per DTR day that has lates/undertime; HR's exclusions and charge-to survive a refresh. */
    private function syncLines(LeaveTardinessDeduction $d): void
    {
        [$start, $end] = $this->periodBounds($d->year, $d->month);

        $records = DtrRecord::where('user_id', $d->user_id)
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->filter(fn (DtrRecord $r) => (float) $r->late_minutes + (float) $r->undertime_minutes > 0);

        $existing = $d->lines()->get()->keyBy(fn ($l) => Carbon::parse($l->work_date)->toDateString());
        $keep     = [];

        foreach ($records as $record) {
            $date  = Carbon::parse($record->work_date)->toDateString();
            $attrs = [
                'dtr_record_id'     => $record->id,
                'late_minutes'      => $record->late_minutes,
                'undertime_minutes' => $record->undertime_minutes,
            ];

            if ($line = $existing->get($date)) {
                $line->update($attrs);
            } else {
                $d->lines()->create($attrs + ['work_date' => $date, 'charge_to' => 'VL']);
            }

            $keep[] = $date;
        }

        $d->lines()->whereNotIn('work_date', $keep)->delete();
    }

    // ── Totals ────────────────────────────────────────────────────────────────

    public function recompute(LeaveTardinessDeduction $d): LeaveTardinessDeduction
    {
        $lines  = $d->lines()->get();
        $active = $lines->where('is_excluded', false);
        $minutes = fn (Collection $c) => (float) $c->sum(fn ($l) => (float) $l->late_minutes + (float) $l->undertime_minutes);

        $d->fill([
            'days_late'             => $active->filter(fn ($l) => (float) $l->late_minutes > 0)->count(),
            'late_minutes'          => round((float) $lines->sum(fn ($l) => (float) $l->late_minutes), 2),
            'undertime_minutes'     => round((float) $lines->sum(fn ($l) => (float) $l->undertime_minutes), 2),
            'excluded_minutes'      => round($minutes($lines->where('is_excluded', true)), 2),
            'chargeable_minutes_vl' => (int) round($minutes($active->where('charge_to', 'VL'))),
            'chargeable_minutes_sl' => (int) round($minutes($active->where('charge_to', 'SL'))),
        ]);

        $this->applyCharges($d);

        return $d->fresh();
    }

    /**
     * Track A: VL first (never SL fallback), the shortfall is LWOP. Track B: everything is LWOP.
     * Pesos = lwop_days x daily rate, daily rate = monthly salary / 22 rounded to centavos.
     */
    private function applyCharges(LeaveTardinessDeduction $d): void
    {
        $fractionVl = CscTimeConversion::fractionOfDay($d->chargeable_minutes_vl);
        $fractionSl = CscTimeConversion::fractionOfDay($d->chargeable_minutes_sl);

        if ($d->basis === 'leave_credit') {
            $chargedVl = min($fractionVl, max($this->balance($d, 'VL'), 0.0));
            $chargedSl = min($fractionSl, max($this->balance($d, 'SL'), 0.0));
            $lwop      = round(($fractionVl - $chargedVl) + ($fractionSl - $chargedSl), 3);
        } else {
            $chargedVl = 0.0;
            $chargedSl = 0.0;
            $lwop      = round($fractionVl + $fractionSl, 3);
        }

        if ($d->salary_source !== 'manual') {
            $resolved = $this->salary->resolve($d->user, $d->year, $d->month);

            $d->monthly_salary     = $resolved['amount'] ?? null;
            $d->salary_source      = $resolved['source'] ?? null;
            $d->salary_source_ref  = $resolved['ref'] ?? null;
        }

        $daily = $d->monthly_salary !== null && (float) $d->monthly_salary > 0
            ? round((float) $d->monthly_salary / config('leave_tardiness.daily_rate_divisor'), 2)
            : null;

        $d->fill([
            'day_equivalent'          => round($fractionVl + $fractionSl, 3),
            'charged_vl'              => round($chargedVl, 3),
            'charged_sl'              => round($chargedSl, 3),
            'lwop_days'               => $lwop,
            'daily_rate'              => $daily,
            'salary_deduction_amount' => $daily !== null ? round($lwop * $daily, 2) : 0,
        ]);
        $d->save();
    }

    /** Current usable balance of a leave type for the deduction's year (0 when there is no row). */
    private function balance(LeaveTardinessDeduction $d, string $code): float
    {
        $type = LeaveType::where('code', $code)->first();
        if (! $type) {
            return 0.0;
        }

        return (float) (LeaveCredit::where('user_id', $d->user_id)
            ->where('leave_type_id', $type->id)
            ->where('year', $d->year)
            ->value('balance') ?? 0);
    }

    // ── HR edits (draft only) ─────────────────────────────────────────────────

    public function excludeLine(LeaveTardinessDeductionLine $line, bool $excluded, ?string $reason = null): LeaveTardinessDeduction
    {
        $d = $line->deduction;
        $this->assertDraft($d);

        if ($excluded && trim((string) $reason) === '') {
            throw new RuntimeException('A reason is required to exclude a day.');
        }

        $line->update([
            'is_excluded'      => $excluded,
            'exclusion_reason' => $excluded ? trim((string) $reason) : null,
        ]);

        return $this->recompute($d);
    }

    /**
     * Charge a day's minutes to VL (default) or, for VL-entitled employees only, to SL when an
     * approved Sick Leave application covers that date (health-related undertime, CSC Sec. 34).
     */
    public function chargeLineTo(LeaveTardinessDeductionLine $line, string $code): LeaveTardinessDeduction
    {
        $d = $line->deduction;
        $this->assertDraft($d);

        if (! in_array($code, ['VL', 'SL'], true)) {
            throw new RuntimeException('Lates and undertime can only be charged to VL or SL.');
        }

        if ($code === 'VL') {
            $line->update(['charge_to' => 'VL', 'sl_application_id' => null]);

            return $this->recompute($d);
        }

        if ($d->basis !== 'leave_credit') {
            throw new RuntimeException('This employee has no leave credits to charge — the deduction comes from salary.');
        }

        $date        = Carbon::parse($line->work_date)->toDateString();
        $application = LeaveApplication::where('user_id', $d->user_id)
            ->where('status', 'approved')
            ->whereHas('leaveType', fn ($q) => $q->where('code', 'SL'))
            ->whereDate('date_from', '<=', $date)
            ->whereDate('date_to', '>=', $date)
            ->get()
            ->first(fn (LeaveApplication $a) => empty($a->dates)
                || in_array($date, array_map(fn ($x) => Carbon::parse($x)->toDateString(), (array) $a->dates), true));

        if (! $application) {
            throw new RuntimeException("No approved Sick Leave application covers {$date}.");
        }

        $line->update(['charge_to' => 'SL', 'sl_application_id' => $application->id]);

        return $this->recompute($d);
    }

    /** HR types the monthly salary when neither the cashier upload nor a salary grade provides one. */
    public function setManualSalary(LeaveTardinessDeduction $d, float $monthlySalary): LeaveTardinessDeduction
    {
        $this->assertDraft($d);

        if ($monthlySalary <= 0) {
            throw new RuntimeException('Enter a monthly salary greater than zero.');
        }

        $d->update([
            'monthly_salary'    => round($monthlySalary, 2),
            'salary_source'     => 'manual',
            'salary_source_ref' => 'HR entry',
        ]);

        return $this->recompute($d);
    }

    private function assertDraft(LeaveTardinessDeduction $d): void
    {
        if ($d->status !== 'draft') {
            throw new RuntimeException('Only draft deductions can be edited.');
        }
    }
}
