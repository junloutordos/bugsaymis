<?php

namespace App\Services\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class LeaveCreditService
{
    // emp_category values that are considered Teaching personnel
    private const TEACHING_CATEGORIES = ['Plantilla Teaching', 'COS Teaching'];

    // COS (contract of service) personnel are not entitled to any leave credits:
    // no VL/SL accrual, no leave deductions, no Service Credits.
    // NOTE: "COS Non Teaching" has no hyphen (unlike "Plantilla Non-Teaching").
    public const COS_CATEGORIES = ['COS Teaching', 'COS Non Teaching'];

    // Categories HR may initialize/adjust credits for (Plantilla only)
    public const CREDIT_ADMIN_CATEGORIES = ['Plantilla Teaching', 'Plantilla Non-Teaching'];

    public const COS_WITHOUT_PAY_NOTICE = 'COS personnel are not entitled to leave credits; absences are without pay.';

    // VL and SL monthly accrual rate for Non-Teaching staff (CSC Rule XVI)
    private const MONTHLY_ACCRUAL = 1.25;

    // Division acronyms whose teaching chiefs also earn VL/SL (special case)
    private const SPECIAL_CHIEF_DIVISIONS = ['SSD', 'CID'];

    // ── Employee Type Helpers ─────────────────────────────────────────────────

    public function isTeaching(User $user): bool
    {
        return in_array($user->emp_category, self::TEACHING_CATEGORIES, true);
    }

    public function isNonTeaching(User $user): bool
    {
        return ! $this->isTeaching($user);
    }

    public function isCos(User $user): bool
    {
        return in_array($user->emp_category, self::COS_CATEGORIES, true);
    }

    public function isPlantillaTeaching(User $user): bool
    {
        return $user->emp_category === 'Plantilla Teaching';
    }

    /** Service Credits (and CTO drawn against them) belong to Plantilla Teaching only. */
    public function isServiceCreditEligible(User $user): bool
    {
        return $this->isPlantillaTeaching($user);
    }

    /** May HR initialize/adjust credits for this employee? (Plantilla only.) */
    public function isCreditAdministrable(User $user): bool
    {
        return in_array($user->emp_category, self::CREDIT_ADMIN_CATEGORIES, true);
    }

    /** Every leave type HR can initialize or manually adjust credits for. */
    public const ADJUSTABLE_CODES = ['VL', 'SL', 'CTO', 'WL', 'FL', 'SPL'];

    /**
     * Credit types HR may initialize/adjust for this employee — the same rule the
     * Initialize screen applies: teaching staff get Wellness Leave (their other
     * time off is Service Credits), SSD/CID chiefs add VL/SL, everyone else all six.
     */
    public function adjustableLeaveCodes(User $user): array
    {
        if ($this->isTeaching($user)) {
            return $this->isSpecialDivisionChief($user) ? ['VL', 'SL', 'WL'] : ['WL'];
        }

        return self::ADJUSTABLE_CODES;
    }

    /** VL/SL entitlement: Plantilla Non-Teaching, or an SSD/CID chief who is Plantilla Teaching. */
    public function isEntitledToLeaveCredits(User $user): bool
    {
        return $user->emp_category === 'Plantilla Non-Teaching'
            || $this->isSpecialDivisionChief($user);
    }

    /**
     * Teaching faculty who are the active division chief of SSD or CID.
     * Special case: they earn VL + SL in addition to their teaching benefits.
     */
    public function isSpecialDivisionChief(User $user): bool
    {
        if (! $this->isPlantillaTeaching($user)) {
            return false;
        }

        return Division::whereIn('acronym', self::SPECIAL_CHIEF_DIVISIONS)
            ->where('division_chief_id', $user->id)
            ->where('status', 'active')
            ->exists();
    }

    /**
     * Return the set of special division chief user IDs for SSD and CID.
     * Used by controllers to pass the list to the frontend.
     */
    public function specialDivisionChiefIds(): array
    {
        $chiefIds = Division::whereIn('acronym', self::SPECIAL_CHIEF_DIVISIONS)
            ->where('status', 'active')
            ->pluck('division_chief_id')
            ->toArray();

        return User::whereIn('id', $chiefIds)
            ->where('emp_category', 'Plantilla Teaching')
            ->pluck('id')
            ->toArray();
    }

    // ── 1. getEmployeeLeaveBalance ────────────────────────────────────────────

    /**
     * Return current leave balances for a user in a given year.
     *
     * Returns a keyed array:
     *   ['VL' => 15.00, 'SL' => 10.00, ...]
     *
     * For Teaching staff, also includes service_credits (sum of approved,
     * active ServiceCreditRecord days).
     */
    public function getEmployeeLeaveBalance(int $userId, ?int $year = null): array
    {
        $year ??= now()->year;
        $user   = User::findOrFail($userId);

        // COS personnel are not entitled to any credits (VL/SL or Service Credits)
        if ($this->isCos($user)) {
            return [];
        }

        $credits = LeaveCredit::with('leaveType')
            ->where('user_id', $userId)
            ->where('year', $year)
            ->get();

        $balances = [];
        foreach ($credits as $credit) {
            $balances[$credit->leaveType->code] = [
                'leave_type_id' => $credit->leave_type_id,
                'earned'        => (float) $credit->earned,
                'carried_over'  => (float) $credit->carried_over,
                'used'          => (float) $credit->used,
                'forfeited'     => (float) $credit->forfeited,
                'monetized'     => (float) $credit->monetized,
                'balance'       => (float) $credit->balance,
            ];
        }

        // Teaching staff: aggregate approved service credits not yet consumed (separate from CTO)
        if ($this->isTeaching($user)) {
            $serviceDays = ServiceCreditRecord::active()
                ->where('user_id', $userId)
                ->sum('days_equivalent');

            $balances['SC'] = ['balance' => (float) $serviceDays, 'is_service_credit' => true];
        }

        return $balances;
    }

    /**
     * Preview (read-only, no mutation) how a Teaching employee's Sick Leave
     * filing would be covered: real SL balance first (SSD/CID special
     * division chief exception), then Service Credits for any shortfall,
     * then whatever's left is LWOP. Mirrors the order deductTeachingSickLeave()
     * actually applies on approval — used by the filing page and its
     * pre-submit warning so Teaching staff see accurate coverage instead of
     * a blanket "0.00 balance" that reads as a hard block.
     */
    public function previewTeachingSickLeaveCoverage(User $user, float $days, int $year): array
    {
        $slType = LeaveType::where('code', 'SL')->first();

        $slBalance = 0.0;
        if ($slType) {
            $credit = LeaveCredit::where('user_id', $user->id)
                ->where('leave_type_id', $slType->id)
                ->where('year', $year)
                ->first();
            $slBalance = $credit ? (float) $credit->balance : 0.0;
        }

        $fromSl    = min($days, max($slBalance, 0));
        $remaining = round($days - $fromSl, 4);

        $scBalance = (float) ServiceCreditRecord::active()
            ->where('user_id', $user->id)
            ->sum('days_equivalent');

        $fromSc = min($remaining, max($scBalance, 0));
        $lwop   = max(0, round($remaining - $fromSc, 4));

        return [
            'from_sl' => round($fromSl, 4),
            'from_sc' => round($fromSc, 4),
            'lwop'    => $lwop,
        ];
    }

    // ── 2. initializeLeaveCredits ─────────────────────────────────────────────

    /**
     * Set opening balances for an employee (migration from legacy records).
     *
     * $values example: ['VL' => 25.50, 'SL' => 18.75]
     *
     * Each leave type is inserted into leave_credits (carried_over column) and
     * logged as an INITIAL transaction.  Throws if the row already has credits
     * for the year UNLESS $force = true.
     *
     * @throws RuntimeException when credits already exist and $force is false
     */
    public function initializeLeaveCredits(
        int    $userId,
        array  $values,
        string $remarks,
        int    $year      = null,
        bool   $force     = false,
        ?int   $recordedBy = null,
    ): void {
        $year ??= now()->year;

        DB::transaction(function () use ($userId, $values, $remarks, $year, $force, $recordedBy) {
            $leaveTypes = LeaveType::whereIn('code', array_keys($values))->pluck('id', 'code');

            foreach ($values as $code => $amount) {
                $amount = (float) $amount;

                if (! isset($leaveTypes[$code])) {
                    throw new RuntimeException("Unknown leave type code: {$code}");
                }

                $leaveTypeId = $leaveTypes[$code];

                $existing = LeaveCredit::where('user_id', $userId)
                    ->where('leave_type_id', $leaveTypeId)
                    ->where('year', $year)
                    ->first();

                if ($existing && ! $force) {
                    throw new RuntimeException(
                        "Leave credits for {$code} / {$year} already exist for user {$userId}. Use \$force=true to override."
                    );
                }

                if ($existing) {
                    // Only carried_over is rewritten; used/forfeited/monetized stay. An opening
                    // balance below what is already consumed would leave a negative balance
                    // (e.g. typing the REMAINING balance after days were already deducted).
                    $minOpening = max(
                        0.0,
                        (float) $existing->used + (float) $existing->forfeited + (float) $existing->monetized - (float) $existing->earned,
                    );
                    if ($amount < $minOpening) {
                        throw new RuntimeException(
                            "Opening balance {$amount} for {$code} / {$year} is below the "
                            . round($minOpening, 4) . ' day(s) already used or deducted. '
                            . 'Enter at least ' . round($minOpening, 4) . ', or use an adjustment instead.'
                        );
                    }

                    // Forced re-initialization: adjust carried_over to new value
                    $delta = $amount - (float) $existing->carried_over;
                    $existing->increment('carried_over', $delta);
                    $credit = $existing->fresh();
                } else {
                    // fresh(): `balance` is a DB-generated column, absent on the just-created model.
                    $credit = LeaveCredit::create([
                        'user_id'       => $userId,
                        'leave_type_id' => $leaveTypeId,
                        'year'          => $year,
                        'earned'        => 0,
                        'carried_over'  => $amount,
                        'used'          => 0,
                        'forfeited'     => 0,
                        'monetized'     => 0,
                    ])->fresh();
                }

                LeaveCreditTransaction::create([
                    'user_id'       => $userId,
                    'leave_type_id' => $leaveTypeId,
                    'year'          => $year,
                    'type'          => 'INITIAL',
                    'amount'        => $amount,
                    'balance_after' => (float) $credit->balance,
                    'remarks'       => $remarks,
                    'recorded_by'   => $recordedBy,
                ]);
            }
        });
    }

    // ── 3. accrueMonthlyCredits ───────────────────────────────────────────────

    /**
     * Accrue 1.25 VL + 1.25 SL for all active Non-Teaching employees.
     *
     * Should be triggered by a scheduled command on the 1st of each month.
     * Idempotent: skips users who already have an ACCRUAL transaction for the
     * current month (prevents double-accrual on re-run).
     *
     * Returns the number of users accrued.
     */
    public function accrueMonthlyCredits(?int $year = null, ?int $month = null): int
    {
        $year  ??= now()->year;
        $month ??= now()->month;

        $vlType = LeaveType::where('code', 'VL')->firstOrFail();
        $slType = LeaveType::where('code', 'SL')->firstOrFail();

        // Plantilla Non-Teaching personnel + Plantilla Teaching faculty who are SSD/CID
        // division chiefs. COS personnel are not entitled to leave credits.
        $specialChiefIds = $this->specialDivisionChiefIds();
        $nonTeaching     = User::where('emp_category', 'Plantilla Non-Teaching')->get();
        $specialChiefs   = $specialChiefIds
            ? User::whereIn('id', $specialChiefIds)->get()
            : collect();
        // A second account of the same person is excluded so only one of the two earns credits.
        $users = $nonTeaching->merge($specialChiefs)->reject(fn (User $u) => (bool) $u->leave_accrual_excluded);

        $count = 0;

        DB::transaction(function () use ($users, $vlType, $slType, $year, $month, &$count) {
            foreach ($users as $user) {
                foreach ([$vlType, $slType] as $leaveType) {
                    // Idempotency: skip if already accrued this month
                    $accrualRemark = "Monthly accrual — {$year}-{$month}";
                    $alreadyAccrued = LeaveCreditTransaction::where('user_id', $user->id)
                        ->where('leave_type_id', $leaveType->id)
                        ->where('year', $year)
                        ->where('type', 'ACCRUAL')
                        ->where('remarks', $accrualRemark)
                        ->exists();

                    if ($alreadyAccrued) continue;

                    $credit = $this->ensureCreditRow($user->id, $leaveType->id, $year);
                    $credit->increment('earned', self::MONTHLY_ACCRUAL);
                    $credit = $credit->fresh();

                    LeaveCreditTransaction::create([
                        'user_id'       => $user->id,
                        'leave_type_id' => $leaveType->id,
                        'year'          => $year,
                        'type'          => 'ACCRUAL',
                        'amount'        => self::MONTHLY_ACCRUAL,
                        'balance_after' => (float) $credit->balance,
                        'remarks'       => "Monthly accrual — {$year}-{$month}",
                        'recorded_by'   => null, // system-generated
                    ]);
                }
                $count++;
            }
        });

        Log::info("LeaveCreditService: accrued credits for {$count} employees (Plantilla non-teaching + special chiefs) ({$year}-{$month}).");

        return $count;
    }

    // ── 4. applyLeaveDeduction ────────────────────────────────────────────────

    /**
     * Deduct leave credits when a leave application is approved.
     *
     * - Teaching staff: deducts from approved ServiceCreditRecords (FIFO by service_date)
     * - Non-Teaching staff: deducts from leave_credits for the matching leave_type_id
     * - Half-day leaves (days_applied = 0.5) are handled naturally
     * - Sets is_without_pay = true when balance is insufficient (AWOL scenario)
     *
     * @throws RuntimeException if the application is not in 'approved' status
     */
    public function applyLeaveDeduction(int $leaveApplicationId, ?int $recordedBy = null): void
    {
        DB::transaction(function () use ($leaveApplicationId, $recordedBy) {
            $app = LeaveApplication::with(['user', 'leaveType'])->lockForUpdate()->findOrFail($leaveApplicationId);

            if ($app->status !== 'approved') {
                throw new RuntimeException("Cannot deduct credits: leave application #{$leaveApplicationId} is not approved.");
            }

            // Prevent double-deduction
            if ($app->days_deducted > 0) {
                return;
            }

            $days = (float) $app->days_applied;
            $year = $app->date_from->year;
            $user = $app->user;

            // COS personnel are not entitled to leave credits: the leave is without pay
            // and nothing is deducted (no ledger row, no Service Credit consumption).
            if ($this->isCos($user)) {
                $app->update(['days_deducted' => 0, 'is_without_pay' => true]);

                return;
            }

            if ($this->isTeaching($user) && $app->leaveType->code === 'CTO') {
                $this->deductServiceCredits($user->id, $days, $app, $recordedBy);
            } elseif ($this->isTeaching($user) && $app->leaveType->code === 'SL') {
                $this->deductTeachingSickLeave($user->id, $days, $year, $app, $recordedBy);
            } else {
                $this->deductLeaveCredits($user->id, $app->leave_type_id, $days, $year, $app, $recordedBy);
            }
        });
    }

    // ── 5. restoreLeaveCredits ────────────────────────────────────────────────

    /**
     * Restore previously-deducted credits when a leave application is
     * cancelled or rejected after approval.
     *
     * Does nothing if days_deducted is 0 (never deducted).
     */
    public function restoreLeaveCredits(int $leaveApplicationId, ?int $recordedBy = null): void
    {
        DB::transaction(function () use ($leaveApplicationId, $recordedBy) {
            $app = LeaveApplication::with(['user', 'leaveType'])->lockForUpdate()->findOrFail($leaveApplicationId);

            if ((float) $app->days_deducted === 0.0) {
                return; // Nothing was deducted, nothing to restore
            }

            $days = (float) $app->days_deducted;
            $year = $app->date_from->year;
            $user = $app->user;

            // Legacy COS applications may still carry days_deducted from before COS were
            // declared not entitled — never mint credits back for them.
            if ($this->isCos($user)) {
                $app->update(['days_deducted' => 0, 'is_without_pay' => true]);

                return;
            }

            if ($this->isTeaching($user) && $app->leaveType->code === 'CTO') {
                $this->restoreServiceCredits($app, $recordedBy);
            } elseif ($this->isTeaching($user) && $app->leaveType->code === 'SL') {
                $this->restoreTeachingSickLeave($app, $recordedBy);
            } else {
                $credit = $this->ensureCreditRow($user->id, $app->leave_type_id, $year);
                $credit->decrement('used', $days);
                $credit = $credit->fresh();

                LeaveCreditTransaction::create([
                    'user_id'             => $user->id,
                    'leave_type_id'       => $app->leave_type_id,
                    'year'                => $year,
                    'type'                => 'RESTORATION',
                    'amount'              => $days,
                    'balance_after'       => (float) $credit->balance,
                    'referenceable_type'  => LeaveApplication::class,
                    'referenceable_id'    => $app->id,
                    'remarks'             => "Restored: application #{$app->control_no} cancelled/rejected",
                    'recorded_by'         => $recordedBy,
                ]);
            }

            $app->update(['days_deducted' => 0, 'is_without_pay' => false]);
        });
    }

    // ── 5b. restorePartialLeaveCredits ────────────────────────────────────────

    /**
     * Whether a leave's credits can be given back for only some of its dates. Teaching Sick Leave and
     * CTO draw from Service Credit records split across sources, which are restored whole only.
     * COS leaves never hold credits, so any date can be dropped.
     */
    public function supportsPartialRestore(LeaveApplication $app): bool
    {
        $user = $app->user;
        if (! $user || $this->isCos($user)) {
            return true;
        }

        return ! ($this->isTeaching($user) && in_array($app->leaveType?->code, ['SL', 'CTO'], true));
    }

    /**
     * Give back the credits for dates dropped from an approved leave, leaving the rest deducted.
     *
     * $remainingDays is what the leave still covers. Credits go back only for days that were actually
     * deducted and are no longer needed: without-pay days are dropped first, so
     * restored = max(0, days_deducted - remainingDays). The credit year stays that of the original
     * deduction. Returns the days restored (0 when nothing had been deducted).
     *
     * @param  array<int, string>  $cancelledDates  Y-m-d, only used for the ledger remark
     */
    public function restorePartialLeaveCredits(int $leaveApplicationId, float $remainingDays, array $cancelledDates, ?int $recordedBy = null): float
    {
        return DB::transaction(function () use ($leaveApplicationId, $remainingDays, $cancelledDates, $recordedBy) {
            $app = LeaveApplication::with(['user', 'leaveType'])->lockForUpdate()->findOrFail($leaveApplicationId);

            $deducted = (float) $app->days_deducted;
            if ($deducted <= 0 || ! $app->user || $this->isCos($app->user)) {
                return 0.0;
            }

            if (! $this->supportsPartialRestore($app)) {
                throw new RuntimeException('Partial restore is not supported for this leave type; cancel the whole application instead.');
            }

            $restore = round(max(0.0, $deducted - max($remainingDays, 0.0)), 4);
            if ($restore <= 0) {
                return 0.0;
            }

            $year   = $app->date_from->year;
            $credit = $this->ensureCreditRow($app->user_id, $app->leave_type_id, $year);
            $credit->decrement('used', $restore);
            $credit = $credit->fresh();

            LeaveCreditTransaction::create([
                'user_id'            => $app->user_id,
                'leave_type_id'      => $app->leave_type_id,
                'year'               => $year,
                'type'               => 'RESTORATION',
                'amount'             => $restore,
                'balance_after'      => (float) $credit->balance,
                'referenceable_type' => LeaveApplication::class,
                'referenceable_id'   => $app->id,
                'remarks'            => "Restored: {$restore}d for cancelled date(s) " . implode(', ', $cancelledDates)
                    . " of application #{$app->control_no}",
                'recorded_by'        => $recordedBy,
            ]);

            $app->update(['days_deducted' => round($deducted - $restore, 4)]);

            return $restore;
        });
    }

    // ── 6. addServiceCredits ──────────────────────────────────────────────────

    /**
     * Submit a service credit earning record for a Teaching employee.
     * Status starts at 'pending'; use approveServiceCredits() to confirm.
     */
    public function addServiceCredits(
        int    $userId,
        float  $hoursRendered,
        string $serviceType,
        string $serviceDate,
        string $remarks = '',
    ): ServiceCreditRecord {
        if (! $this->isServiceCreditEligible(User::findOrFail($userId))) {
            throw new RuntimeException('Service credits are for Plantilla Teaching personnel only.');
        }

        $days = ServiceCreditRecord::hoursToDays($hoursRendered);

        if ($days <= 0) {
            throw new RuntimeException("Hours rendered ({$hoursRendered}h) converts to 0 days — minimum is 4 hours.");
        }

        return ServiceCreditRecord::create([
            'user_id'         => $userId,
            'service_date'    => $serviceDate,
            'service_type'    => $serviceType,
            'hours_rendered'  => $hoursRendered,
            'days_equivalent' => $days,
            'status'          => 'pending',
            'expires_at'      => \Carbon\Carbon::parse($serviceDate)->addYear()->toDateString(),
            'remarks'         => $remarks,
        ]);
    }

    // ── 7. approveServiceCredits ──────────────────────────────────────────────

    /**
     * Approve a pending ServiceCreditRecord.
     * Only approved records count toward the employee's CTO balance.
     */
    public function approveServiceCredits(int $recordId, int $approvedBy): ServiceCreditRecord
    {
        $record = ServiceCreditRecord::with('user')->findOrFail($recordId);

        if ($record->status !== 'pending') {
            throw new RuntimeException("Service credit record #{$recordId} is not pending (current: {$record->status}).");
        }

        if (! $this->isServiceCreditEligible($record->user)) {
            throw new RuntimeException('Service credits are for Plantilla Teaching personnel only — reject this record.');
        }

        $record->update([
            'status'      => 'approved',
            'approved_by' => $approvedBy,
            'approved_at' => now()->toDateString(),
        ]);

        return $record;
    }

    // ── 8. adjustLeaveCredits ─────────────────────────────────────────────────

    /**
     * Manual positive or negative adjustment of leave credits (HR use only).
     *
     * $type    : 'ADJUSTMENT'
     * $amount  : positive to add credits, negative to remove
     * $remarks : REQUIRED — must state the reason for the adjustment
     */
    public function adjustLeaveCredits(
        int    $userId,
        string $leaveTypeCode,
        float  $amount,
        string $remarks,
        int    $year       = null,
        ?int   $recordedBy = null,
    ): void {
        if (trim($remarks) === '') {
            throw new RuntimeException('Remarks are required for manual credit adjustments.');
        }

        $year ??= now()->year;

        DB::transaction(function () use ($userId, $leaveTypeCode, $amount, $remarks, $year, $recordedBy) {
            $leaveType = LeaveType::where('code', $leaveTypeCode)->firstOrFail();
            $credit    = $this->ensureCreditRow($userId, $leaveType->id, $year);

            // A deduction above the balance would leave the row negative.
            if ($amount < 0 && abs($amount) > (float) $credit->balance) {
                throw new RuntimeException(
                    'Cannot deduct ' . abs($amount) . " day(s) of {$leaveTypeCode}: the {$year} balance is only "
                    . round((float) $credit->balance, 4) . '.'
                );
            }

            if ($amount >= 0) {
                $credit->increment('earned', $amount);
            } else {
                // Treat negative adjustments as additional 'used' to keep balance formula intact
                $credit->increment('used', abs($amount));
            }

            $credit = $credit->fresh();

            LeaveCreditTransaction::create([
                'user_id'       => $userId,
                'leave_type_id' => $leaveType->id,
                'year'          => $year,
                'type'          => 'ADJUSTMENT',
                'amount'        => $amount,
                'balance_after' => (float) $credit->balance,
                'remarks'       => $remarks,
                'recorded_by'   => $recordedBy,
            ]);
        });
    }

    // ── Private Helpers ───────────────────────────────────────────────────────

    /**
     * Return (or create) a leave_credits row for the given user/type/year.
     */
    /**
     * Get-or-create the leave_credits row for a user/leave-type/year. New
     * rows normally start at earned=0 — HR posts the actual accrual via the
     * Initialize/Adjust screens (VL, SL, FL, SPL, etc., which are genuinely
     * earned incrementally). For a leave type explicitly flagged
     * 'auto_grant_annual' (a flat-rate universal entitlement — currently
     * only Wellness Leave, 5 days/year), a brand-new row is seeded with the
     * full days_per_year instead, so the first-ever leave_credits row for
     * that employee/year already reflects the entitlement without HR
     * having to manually initialize every single employee.
     */
    private function ensureCreditRow(int $userId, int $leaveTypeId, int $year): LeaveCredit
    {
        $leaveType = LeaveType::find($leaveTypeId);
        $initialEarned = ($leaveType && $leaveType->auto_grant_annual)
            ? (float) ($leaveType->days_per_year ?? 0)
            : 0;

        $credit = LeaveCredit::firstOrCreate(
            ['user_id' => $userId, 'leave_type_id' => $leaveTypeId, 'year' => $year],
            ['earned' => $initialEarned, 'carried_over' => 0, 'used' => 0, 'forfeited' => 0, 'monetized' => 0],
        );

        // 'balance' is a MySQL generated (STORED) column — firstOrCreate()'s
        // in-memory model only has the attributes it explicitly set/matched
        // on, not the DB-computed value, so a freshly-inserted row's
        // ->balance is null/0 until re-fetched. Callers immediately read
        // ->balance right after this call, so refresh whenever a new row
        // was actually created.
        return $credit->wasRecentlyCreated ? $credit->fresh() : $credit;
    }

    /**
     * Deduct from leave_credits for non-teaching (or teaching non-CTO) leaves.
     * Marks is_without_pay if balance is insufficient.
     */
    private function deductLeaveCredits(
        int             $userId,
        int             $leaveTypeId,
        float           $days,
        int             $year,
        LeaveApplication $app,
        ?int            $recordedBy,
    ): void {
        $credit  = $this->ensureCreditRow($userId, $leaveTypeId, $year);
        $balance = (float) $credit->balance;

        $actualDeduct = min($days, max($balance, 0));
        $withoutPay   = $days > $balance;

        if ($actualDeduct > 0) {
            $credit->increment('used', $actualDeduct);
            $credit = $credit->fresh();
        }

        LeaveCreditTransaction::create([
            'user_id'            => $userId,
            'leave_type_id'      => $leaveTypeId,
            'year'               => $year,
            'type'               => 'DEDUCTION',
            'amount'             => -$actualDeduct,
            'balance_after'      => (float) $credit->balance,
            'referenceable_type' => LeaveApplication::class,
            'referenceable_id'   => $app->id,
            'remarks'            => $withoutPay
                ? "Approved leave #{$app->control_no} — {$actualDeduct}d deducted; " . round($days - $actualDeduct, 4) . 'd without pay'
                : "Approved leave #{$app->control_no}",
            'recorded_by'        => $recordedBy,
        ]);

        $app->update([
            'days_deducted' => $actualDeduct,
            'is_without_pay' => $withoutPay,
        ]);
    }

    /**
     * Deduct from ServiceCreditRecords (FIFO by service_date) for Teaching CTO leaves.
     *
     * A record that is only PARTIALLY consumed is split in two: the consumed
     * portion becomes its own 'consumed' row linked to $app (so it can be
     * found and reversed by restoreServiceCredits() on cancel/reject), and
     * the untouched remainder stays as a separate 'approved' row with its
     * original service_date/service_type. Previously this decremented
     * days_equivalent on the original row in place with no application
     * link — restoreServiceCredits() could never find it again, permanently
     * losing the consumed days on a later restore.
     */
    private function deductServiceCredits(
        int             $userId,
        float           $days,
        LeaveApplication $app,
        ?int            $recordedBy,
    ): void {
        $remaining = $days;

        $records = ServiceCreditRecord::active()
            ->where('user_id', $userId)
            ->orderBy('service_date')  // oldest first (FIFO)
            ->lockForUpdate()
            ->get();

        foreach ($records as $record) {
            if ($remaining <= 0) break;

            $available = (float) $record->days_equivalent;
            $consume   = min($available, $remaining);
            $remaining -= $consume;

            if ($consume >= $available) {
                // Fully consumed — the existing row becomes the consumed/linked row.
                $record->update([
                    'status'               => 'consumed',
                    'leave_application_id' => $app->id,
                ]);
            } else {
                // Partially consumed — split into a consumed row (linked to
                // this application, restorable) and a leftover approved row
                // (original record, reduced to the untouched remainder).
                ServiceCreditRecord::create([
                    'user_id'              => $record->user_id,
                    'service_date'         => $record->service_date,
                    'service_type'         => $record->service_type,
                    'hours_rendered'       => $record->hours_rendered,
                    'days_equivalent'      => $consume,
                    'status'               => 'consumed',
                    'leave_application_id' => $app->id,
                    'approved_by'          => $record->approved_by,
                    'approved_at'          => $record->approved_at,
                    'expires_at'           => $record->expires_at,
                    'remarks'              => $record->remarks,
                ]);

                $record->update(['days_equivalent' => $available - $consume]);
            }
        }

        $withoutPay = $remaining > 0;

        $app->update([
            'days_deducted'  => round($days - $remaining, 4),
            'is_without_pay' => $withoutPay,
        ]);
    }

    /**
     * Re-open consumed ServiceCreditRecords linked to this application.
     */
    private function restoreServiceCredits(LeaveApplication $app, ?int $recordedBy): void
    {
        ServiceCreditRecord::where('leave_application_id', $app->id)
            ->where('status', 'consumed')
            ->each(function (ServiceCreditRecord $record) {
                $record->update(['status' => 'approved', 'leave_application_id' => null]);
            });
    }

    /**
     * Deduct a Teaching employee's Sick Leave filing.
     *
     * Teaching personnel never accrue SL (CSC Rule XVI carve-out) EXCEPT the
     * SSD/CID special division chief exception, who do — see
     * isSpecialDivisionChief(). So a Teaching SL filing must:
     *   1. Draw from the real leave_credits SL balance first (covers the
     *      special division chief exception; zero for everyone else).
     *   2. Draw any shortfall from the Service Credits pool (mirrors how
     *      CTO already consumes Service Credits) — otherwise every Teaching
     *      SL filing became full LWOP even with unused Service Credits.
     *   3. Any remainder still uncovered becomes LWOP, exactly as before.
     */
    private function deductTeachingSickLeave(
        int              $userId,
        float            $days,
        int              $year,
        LeaveApplication $app,
        ?int             $recordedBy,
    ): void {
        $credit    = $this->ensureCreditRow($userId, $app->leave_type_id, $year);
        $slBalance = (float) $credit->balance;

        $fromSl = min($days, max($slBalance, 0));
        if ($fromSl > 0) {
            $credit->increment('used', $fromSl);
            $credit = $credit->fresh();
        }

        LeaveCreditTransaction::create([
            'user_id'            => $userId,
            'leave_type_id'      => $app->leave_type_id,
            'year'               => $year,
            'type'               => 'DEDUCTION',
            'amount'             => -$fromSl,
            'balance_after'      => (float) $credit->balance,
            'referenceable_type' => LeaveApplication::class,
            'referenceable_id'   => $app->id,
            'remarks'            => "Approved leave #{$app->control_no} — {$fromSl}d from SL balance",
            'recorded_by'        => $recordedBy,
        ]);

        $remaining = round($days - $fromSl, 4);

        if ($remaining > 0) {
            // Draw the shortfall from Service Credits (same FIFO/split
            // mechanics as CTO), then whatever's still left is LWOP.
            $this->deductServiceCredits($userId, $remaining, $app, $recordedBy);

            // deductServiceCredits() overwrites days_deducted/is_without_pay
            // on $app for the Service-Credits portion only — combine with
            // the SL portion already drawn above.
            $app->refresh();
            $app->update([
                'days_deducted'  => round($fromSl + (float) $app->days_deducted, 4),
            ]);
        } else {
            $app->update([
                'days_deducted'  => $fromSl,
                'is_without_pay' => false,
            ]);
        }
    }

    /**
     * Reverse a Teaching Sick Leave deduction: restores the real SL balance
     * draw and re-opens any consumed Service Credit records, mirroring
     * deductTeachingSickLeave()'s two-source draw.
     */
    private function restoreTeachingSickLeave(LeaveApplication $app, ?int $recordedBy): void
    {
        $year = $app->date_from->year;

        $slCredit = LeaveCredit::where('user_id', $app->user_id)
            ->where('leave_type_id', $app->leave_type_id)
            ->where('year', $year)
            ->first();

        if ($slCredit) {
            $slDeduction = LeaveCreditTransaction::where('referenceable_type', LeaveApplication::class)
                ->where('referenceable_id', $app->id)
                ->where('leave_type_id', $app->leave_type_id)
                ->where('type', 'DEDUCTION')
                ->sum('amount');

            $slDays = abs((float) $slDeduction);

            if ($slDays > 0) {
                $slCredit->decrement('used', $slDays);
                $slCredit = $slCredit->fresh();

                LeaveCreditTransaction::create([
                    'user_id'            => $app->user_id,
                    'leave_type_id'      => $app->leave_type_id,
                    'year'               => $year,
                    'type'               => 'RESTORATION',
                    'amount'             => $slDays,
                    'balance_after'      => (float) $slCredit->balance,
                    'referenceable_type' => LeaveApplication::class,
                    'referenceable_id'   => $app->id,
                    'remarks'            => "Restored: application #{$app->control_no} cancelled/rejected — SL balance",
                    'recorded_by'        => $recordedBy,
                ]);
            }
        }

        // Re-open any Service Credits consumed for the shortfall portion.
        $this->restoreServiceCredits($app, $recordedBy);
    }
}
