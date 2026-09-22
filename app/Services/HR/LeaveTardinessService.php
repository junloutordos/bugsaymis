<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\User;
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
        $d->save();

        return $d->fresh();
    }
}
