<?php

namespace App\Services\HR;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeavePartialCancellation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancel only some of the dates of a multi-date leave (e.g. a Wellness Leave filed for several separate
 * days), crediting back the leave days they carried.
 *
 * The application stays in force with the remaining dates: `dates` and `days_applied` shrink (the
 * originals are kept once), `date_from`/`date_to` stay as the filing bounds so the credit year and every
 * range query are unchanged. Cancelling every remaining date is an ordinary full cancellation and does
 * not come through here.
 */
class LeavePartialCancellationService
{
    public function __construct(
        private LeaveCreditService $credits,
        private DTRService $dtr,
        private SubstitutionService $substitutions,
    ) {}

    /** Leave days a set of dates carries: weekdays count 1, weekends 0 (as when filing). */
    public static function daysFor(array $dates): float
    {
        $days = 0.0;
        foreach ($dates as $d) {
            if (! Carbon::parse($d)->isWeekend()) {
                $days++;
            }
        }

        return $days;
    }

    /** Why only part of this application can't be cancelled, or null when it can. */
    public function unsupportedReason(LeaveApplication $app): ?string
    {
        if ($app->source === 'legacy' || empty($app->dates)) {
            return 'This leave was imported from legacy records and has no per-date data. Cancel the whole application instead.';
        }

        // Credits are only deducted once approved, so the restriction applies from then on.
        if ($app->status === 'approved' && ! $this->credits->supportsPartialRestore($app)) {
            return 'This leave draws on Service Credits, which are restored as a whole. Cancel the whole application and file again for the dates you still need.';
        }

        return null;
    }

    /**
     * Turn the dates a user ticked into the partial-cancellation selection.
     * Returns null for "cancel the whole application" (nothing ticked, or every day-carrying date ticked).
     *
     * @param  array<int, string>|null  $dates
     * @return array<int, string>|null  sorted Y-m-d
     *
     * @throws ValidationException
     */
    public function normaliseSelection(LeaveApplication $app, ?array $dates): ?array
    {
        if (empty($dates)) {
            return null;
        }

        $selected = collect($dates)->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->sort()->values()->all();
        $all      = $app->leaveDates();

        $unknown = array_diff($selected, $all);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['dates' => ['These dates are not part of this leave: ' . implode(', ', $unknown) . '.']]);
        }

        $remaining = array_values(array_diff($all, $selected));
        if ($remaining === [] || self::daysFor($remaining) <= 0) {
            return null;   // nothing left that carries a leave day: this is a full cancellation
        }

        if (self::daysFor($selected) <= 0) {
            throw ValidationException::withMessages(['dates' => ['The selected dates are weekends and carry no leave day.']]);
        }

        if ($reason = $this->unsupportedReason($app)) {
            throw ValidationException::withMessages(['dates' => [$reason]]);
        }

        return $selected;
    }

    /**
     * Drop $dates from the application and give the credits for them back.
     *
     * @param  array<int, string>  $dates  already normalised by normaliseSelection()
     * @return array{restored: float, locked_dtr: int, record: LeavePartialCancellation}
     */
    public function apply(LeaveApplication $leave, array $dates, User $actor, ?string $reason, ?string $remarks): array
    {
        $outcome = DB::transaction(function () use ($leave, $dates, $actor, $reason, $remarks) {
            $app = LeaveApplication::with(['user', 'leaveType'])->lockForUpdate()->findOrFail($leave->id);

            $all = $app->leaveDates();
            if (array_diff($dates, $all) !== []) {
                throw ValidationException::withMessages(['dates' => ['Some of these dates were already cancelled.']]);
            }

            $remaining     = array_values(array_diff($all, $dates));
            $cancelledDays = self::daysFor($dates);
            $newApplied    = round(max(0.0, (float) $app->days_applied - $cancelledDays), 2);

            $restored   = 0.0;
            $isApproved = $app->status === 'approved';
            if ($isApproved) {
                $restored = $this->credits->restorePartialLeaveCredits($app->id, $newApplied, $dates, $actor->id);
                $app->refresh();
            }

            $isCos = $app->user && $this->credits->isCos($app->user);

            $changes = [
                'dates'                 => $remaining,
                'days_applied'          => $newApplied,
                'original_dates'        => $app->original_dates ?? $all,
                'original_days_applied' => $app->original_days_applied ?? $app->days_applied,
                'cancellation_requested_by'     => null,
                'cancellation_requested_at'     => null,
                'cancellation_reason'           => null,
                'cancellation_status'           => null,
                'cancellation_dates'            => null,
                'cancellation_decided_by'       => null,
                'cancellation_decided_at'       => null,
                'cancellation_decision_remarks' => null,
            ];
            if ($isApproved) {
                // Without-pay is whatever the remaining days still exceed the deducted credits by.
                $changes['is_without_pay'] = $isCos ? true : (float) $app->days_deducted + 0.0001 < $newApplied;
            }

            $record = LeavePartialCancellation::create([
                'leave_application_id' => $app->id,
                'dates'                => $dates,
                'days'                 => $cancelledDays,
                'credits_restored'     => $restored,
                'lwop_days_cancelled'  => $isApproved ? max(0.0, round($cancelledDays - $restored, 3)) : 0,
                'reason'               => $app->cancellation_reason ?? $reason,
                'requested_by'         => $app->cancellation_requested_by ?? $actor->id,
                'requested_at'         => $app->cancellation_requested_at ?? now(),
                'decided_by'           => $actor->id,
                'decided_at'           => now(),
                'decision_remarks'     => $remarks,
            ]);

            $app->update($changes);

            return ['restored' => $restored, 'record' => $record, 'app' => $app->fresh()];
        });

        $app = $outcome['app'];

        // Side effects that read the trimmed application, once it is committed.
        $lockedDtr = $app->status === 'approved' ? $this->dtr->releaseLeaveDates($app, $dates) : 0;
        $this->substitutions->revokeForTrimmedAbsence($app);

        return ['restored' => $outcome['restored'], 'locked_dtr' => $lockedDtr, 'record' => $outcome['record']];
    }
}
