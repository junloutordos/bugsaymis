<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveTardinessDeductionLine;
use App\Services\NotificationService;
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

    // ── Warnings ──────────────────────────────────────────────────────────────

    /**
     * @param  Collection|null  $unlockedDtrIds  collection keyed by unlocked dtr_records.id
     * @return list<array{code: string, message: string}>
     */
    public function warnings(LeaveTardinessDeduction $d, ?Collection $unlockedDtrIds = null): array
    {
        $warnings = [];
        [, $end]  = $this->periodBounds($d->year, $d->month);

        if ($end->toDateString() >= today()->toDateString()) {
            $warnings[] = ['code' => 'month_not_ended', 'message' => 'The month has not ended — more lates may still be recorded.'];
        }

        $dtrIds = $d->relationLoaded('lines')
            ? $d->lines->pluck('dtr_record_id')->filter()
            : $d->lines()->whereNotNull('dtr_record_id')->pluck('dtr_record_id');

        $unlocked = $unlockedDtrIds !== null
            ? $dtrIds->filter(fn ($id) => $unlockedDtrIds->has($id))->count()
            : DtrRecord::whereIn('id', $dtrIds)->where('is_locked', false)->count();

        if ($unlocked > 0) {
            $warnings[] = ['code' => 'unlocked_dtr', 'message' => "{$unlocked} DTR day(s) are not locked yet."];
        }

        return $warnings;
    }

    // ── Post & void ───────────────────────────────────────────────────────────

    public function post(LeaveTardinessDeduction $d, int $postedBy, bool $override = false): LeaveTardinessDeduction
    {
        return DB::transaction(function () use ($d, $postedBy, $override) {
            $d = LeaveTardinessDeduction::whereKey($d->id)->lockForUpdate()->firstOrFail();

            if ($d->status !== 'draft') {
                throw new RuntimeException('Only draft deductions can be posted.');
            }

            $d    = $this->recompute($d);          // fresh balances and salary
            $name = $d->user->name;

            if (! $override && ($warnings = $this->warnings($d))) {
                throw new RuntimeException("{$name}: ".implode(' ', array_column($warnings, 'message')).' Confirm the override to post anyway.');
            }
            if ((float) $d->day_equivalent <= 0) {
                throw new RuntimeException("{$name}: nothing to post — no chargeable lates or undertime.");
            }
            if ((float) $d->lwop_days > 0 && $d->monthly_salary === null) {
                throw new RuntimeException("{$name}: no monthly salary on file — enter it before posting.");
            }

            foreach (['VL' => 'vl', 'SL' => 'sl'] as $code => $key) {
                $charged = (float) $d->{'charged_'.$key};
                if ($charged > 0) {
                    $minutes  = (int) $d->{'chargeable_minutes_'.$key};
                    $fraction = CscTimeConversion::fractionOfDay($minutes);
                    $d->{$key.'_transaction_id'} = $this->debit($d, $code, $charged, $minutes, $fraction, $postedBy)->id;
                }
            }

            $d->fill(['status' => 'posted', 'posted_by' => $postedBy, 'posted_at' => now()])->save();
            $d = $d->fresh();

            $this->notifyPosted($d);

            return $d;
        });
    }

    private function notifyPosted(LeaveTardinessDeduction $d): void
    {
        $message = $d->basis === 'leave_credit'
            ? number_format((float) $d->charged_vl, 3).' day(s) charged to Vacation Leave'
                .((float) $d->lwop_days > 0 ? '; '.number_format((float) $d->lwop_days, 3).' day(s) without pay' : '')
            : '₱'.number_format((float) $d->salary_deduction_amount, 2).' deducted from salary';

        NotificationService::notifyUser(
            $d->user,
            'Lates & Undertime Deduction',
            $this->monthLabel($d),
            $message,
            route('hr.leave-credits.my'),
        );
    }

    /** Void a posted deduction (credits restored) and open the next draft revision for re-processing. */
    public function void(LeaveTardinessDeduction $d, int $by, string $reason): LeaveTardinessDeduction
    {
        if (trim($reason) === '') {
            throw new RuntimeException('A reason is required to void a posted deduction.');
        }

        return DB::transaction(function () use ($d, $by, $reason) {
            $d = LeaveTardinessDeduction::whereKey($d->id)->lockForUpdate()->firstOrFail();

            if ($d->status !== 'posted') {
                throw new RuntimeException('Only posted deductions can be voided.');
            }

            $this->restore($d, $d->vl_transaction_id, $reason, $by);
            $this->restore($d, $d->sl_transaction_id, $reason, $by);

            $d->fill([
                'status'      => 'voided',
                'voided_by'   => $by,
                'voided_at'   => now(),
                'void_reason' => trim($reason),
            ])->save();

            return $this->prepareFor($d->user, $d->year, $d->month);
        });
    }

    private function debit(LeaveTardinessDeduction $d, string $code, float $days, int $minutes, float $fraction, int $by): LeaveCreditTransaction
    {
        $type   = LeaveType::where('code', $code)->firstOrFail();
        // The stored `balance` column is only populated after a re-read.
        $credit = LeaveCredit::firstOrCreate(
            ['user_id' => $d->user_id, 'leave_type_id' => $type->id, 'year' => $d->year],
            ['earned' => 0, 'carried_over' => 0, 'used' => 0, 'forfeited' => 0, 'monetized' => 0],
        )->fresh();

        if ($days > (float) $credit->balance + 0.0005) {
            throw new RuntimeException("{$code} balance changed while posting — refresh and try again.");
        }

        $credit->increment('used', $days);
        $credit = $credit->fresh();
        $short  = round($fraction - $days, 3);

        return LeaveCreditTransaction::create([
            'user_id'            => $d->user_id,
            'leave_type_id'      => $type->id,
            'year'               => $d->year,
            'type'               => 'DEDUCTION',
            'amount'             => -$days,
            'balance_after'      => (float) $credit->balance,
            'referenceable_type' => LeaveTardinessDeduction::class,
            'referenceable_id'   => $d->id,
            'remarks'            => sprintf(
                'Lates/UT — %s: %d min = %s day%s',
                $this->monthLabel($d),
                $minutes,
                number_format($fraction, 3),
                $short > 0 ? '; '.number_format($short, 3).' day without pay' : ''
            ),
            'recorded_by'        => $by,
        ]);
    }

    private function restore(LeaveTardinessDeduction $d, ?int $transactionId, string $reason, int $by): void
    {
        if (! $transactionId) {
            return;
        }

        $tx     = LeaveCreditTransaction::findOrFail($transactionId);
        $days   = abs((float) $tx->amount);
        $credit = LeaveCredit::where('user_id', $tx->user_id)
            ->where('leave_type_id', $tx->leave_type_id)
            ->where('year', $tx->year)
            ->firstOrFail();

        $credit->decrement('used', $days);
        $credit = $credit->fresh();

        LeaveCreditTransaction::create([
            'user_id'            => $tx->user_id,
            'leave_type_id'      => $tx->leave_type_id,
            'year'               => $tx->year,
            'type'               => 'RESTORATION',
            'amount'             => $days,
            'balance_after'      => (float) $credit->balance,
            'referenceable_type' => LeaveTardinessDeduction::class,
            'referenceable_id'   => $d->id,
            'remarks'            => sprintf('Voided lates/UT — %s: %s', $this->monthLabel($d), trim($reason)),
            'recorded_by'        => $by,
        ]);
    }

    private function monthLabel(LeaveTardinessDeduction $d): string
    {
        return Carbon::create($d->year, $d->month, 1)->format('M Y');
    }

    // ── Workbench payload ─────────────────────────────────────────────────────

    /** The last completed month, never earlier than the go-live month. */
    public function defaultMonth(): Carbon
    {
        $last = now()->startOfMonth()->subMonthNoOverflow();

        return $last->lt($this->firstMonth()) ? $this->firstMonth() : $last;
    }

    /** @return array{rows: list<array<string, mixed>>, kpis: array<string, mixed>} */
    public function workbench(int $year, int $month): array
    {
        $latest = LeaveTardinessDeduction::with(['user:id,name,badge_id,position,emp_category', 'lines'])
            ->where('year', $year)->where('month', $month)
            ->orderByDesc('revision')
            ->get()
            ->unique('user_id')
            ->filter(fn ($d) => $d->lines->isNotEmpty() || $d->status === 'posted')
            ->values();

        $vlType   = LeaveType::where('code', 'VL')->first();
        $balances = $vlType
            ? LeaveCredit::where('year', $year)->where('leave_type_id', $vlType->id)
                ->whereIn('user_id', $latest->pluck('user_id'))->pluck('balance', 'user_id')
            : collect();

        $dtrIds   = $latest->flatMap(fn ($d) => $d->lines->pluck('dtr_record_id'))->filter()->unique();
        $unlocked = DtrRecord::whereIn('id', $dtrIds)->where('is_locked', false)->pluck('id')->flip();

        $rows = $latest
            ->sortBy(fn ($d) => $d->user->name)
            ->map(fn ($d) => $this->rowPayload($d, (float) ($balances[$d->user_id] ?? 0), $unlocked))
            ->values()
            ->all();

        $live = $latest->filter(fn ($d) => $d->status !== 'voided');

        return [
            'rows' => $rows,
            'kpis' => [
                'employees'      => count($rows),
                'posted'         => $latest->where('status', 'posted')->count(),
                'drafts'         => $latest->where('status', 'draft')->count(),
                'day_equivalent' => round((float) $live->sum(fn ($d) => (float) $d->day_equivalent), 3),
                'charged_vl'     => round((float) $live->sum(fn ($d) => (float) $d->charged_vl), 3),
                'lwop_days'      => round((float) $live->sum(fn ($d) => (float) $d->lwop_days), 3),
                'amount'         => round((float) $live->sum(fn ($d) => (float) $d->salary_deduction_amount), 2),
            ],
        ];
    }

    /** @return Collection<int, array<string, mixed>> one row per employee with a deduction that month */
    public function summaryRows(int $year, int $month): Collection
    {
        return LeaveTardinessDeduction::with(['user', 'lines'])
            ->where('year', $year)->where('month', $month)
            ->orderByDesc('revision')
            ->get()
            ->unique('user_id')
            // Same filter as workbench(): prepare() drafts every eligible employee, even
            // those with zero activity that month — the summary should only list employees
            // who actually have lates/undertime to report.
            ->filter(fn ($d) => $d->lines->isNotEmpty() || $d->status === 'posted')
            ->sortBy(fn ($d) => $d->user->name)
            ->map(fn (LeaveTardinessDeduction $d) => [
                'user'                    => $d->user,
                'days_late'               => (int) $d->days_late,
                'total_minutes'           => (float) $d->late_minutes + (float) $d->undertime_minutes,
                'day_equivalent'          => (float) $d->day_equivalent,
                'charged_vl'              => (float) $d->charged_vl,
                'charged_sl'              => (float) $d->charged_sl,
                'lwop_days'               => (float) $d->lwop_days,
                'salary_deduction_amount' => (float) $d->salary_deduction_amount,
                'status'                  => $d->status,
                'ledger_reference'        => $d->status === 'posted' ? $this->ledgerReference($d) : null,
            ])
            ->values();
    }

    private function ledgerReference(LeaveTardinessDeduction $d): string
    {
        return collect(['VL' => $d->vl_transaction_id, 'SL' => $d->sl_transaction_id])
            ->filter()
            ->map(fn ($id, $code) => "{$code}#{$id}")
            ->implode(', ');
    }

    private function rowPayload(LeaveTardinessDeduction $d, float $vlBalance, Collection $unlockedDtrIds): array
    {
        $blockReason = null;
        if ($d->status === 'draft') {
            if ((float) $d->day_equivalent <= 0) {
                $blockReason = 'Nothing chargeable.';
            } elseif ((float) $d->lwop_days > 0 && $d->monthly_salary === null) {
                $blockReason = 'No monthly salary — enter it first.';
            }
        }

        return [
            'id'       => $d->id,
            'status'   => $d->status,
            'revision' => (int) $d->revision,
            'basis'    => $d->basis,
            'user'     => $d->user->only('id', 'name', 'badge_id', 'position', 'emp_category'),

            'days_late'         => (int) $d->days_late,
            'late_minutes'      => (float) $d->late_minutes,
            'undertime_minutes' => (float) $d->undertime_minutes,
            'excluded_minutes'  => (float) $d->excluded_minutes,
            'total_minutes'     => (float) $d->late_minutes + (float) $d->undertime_minutes,
            'day_equivalent'    => (float) $d->day_equivalent,
            'charged_vl'        => (float) $d->charged_vl,
            'charged_sl'        => (float) $d->charged_sl,
            'lwop_days'         => (float) $d->lwop_days,
            'vl_balance'        => $vlBalance,

            'monthly_salary'          => $d->monthly_salary === null ? null : (float) $d->monthly_salary,
            'salary_source'           => $d->salary_source,
            'salary_source_ref'       => $d->salary_source_ref,
            'daily_rate'              => $d->daily_rate === null ? null : (float) $d->daily_rate,
            'salary_deduction_amount' => (float) $d->salary_deduction_amount,

            'warnings'     => $d->status === 'draft' ? $this->warnings($d, $unlockedDtrIds) : [],
            'can_post'     => $d->status === 'draft' && $blockReason === null,
            'block_reason' => $blockReason,
            'posted_at'    => $d->posted_at?->toDateTimeString(),

            'lines' => $d->lines->map(fn ($l) => [
                'id'                => $l->id,
                'work_date'         => $l->work_date->toDateString(),
                'late_minutes'      => (float) $l->late_minutes,
                'undertime_minutes' => (float) $l->undertime_minutes,
                'is_excluded'       => (bool) $l->is_excluded,
                'exclusion_reason'  => $l->exclusion_reason,
                'charge_to'         => $l->charge_to,
                'sl_application_id' => $l->sl_application_id,
            ])->values()->all(),
        ];
    }
}
