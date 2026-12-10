<?php

namespace App\Services\HR;

use App\Models\HR\LeaveType;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Date-of-filing rules for a leave application, driven by the leave type's settings:
 *   min_days_notice    file at least N calendar days before the first leave date
 *   max_days_after     how many calendar days back the first leave date may be (0 = no past dates)
 *   allows_late_filing false = refuse short-notice and past-dated filings outright
 *
 * A filing inside the notice period, or dated in the past, is "short_notice" / "late". Where the type has a
 * notice period the filer must tick the emergency acknowledgement; where it has none (Sick, Wellness ...) a
 * past-dated filing within the limit is simply filed on return. The reason is always required (validated by
 * the caller). Days are calendar days, counted from the Manila filing date.
 */
class LeaveFilingRules
{
    public const FLAG_SHORT_NOTICE = 'short_notice';

    public const FLAG_LATE = 'late';

    /**
     * @param  array<int,string>  $dates  Y-m-d dates of the leave
     * @return array{ok:bool,blocked:bool,needs_ack:bool,flag:?string,level:string,title:string,message:string,first_date:?string,days_ahead:?int}
     */
    public function evaluate(LeaveType $type, array $dates, ?CarbonInterface $filedOn = null, bool $acknowledged = false): array
    {
        $dates = array_values(array_filter($dates));
        if ($dates === []) {
            return $this->result(true, false, false, null, 'info', '', '', null, null);
        }

        $today = ($filedOn ? Carbon::instance($filedOn) : Carbon::now(config('app.timezone')))->startOfDay();
        $first = collect($dates)->map(fn ($d) => Carbon::parse($d)->startOfDay())->sort()->first();
        $daysAhead = (int) $today->diffInDays($first, false);
        $notice = (int) $type->min_days_notice;
        $window = (int) $type->max_days_after;
        $firstLabel = $first->format('F j, Y');

        if ($daysAhead < 0) {
            $back = -$daysAhead;

            if (! $type->allows_late_filing) {
                return $this->result(false, true, false, self::FLAG_LATE, 'danger', 'This leave cannot be filed after its date',
                    "{$type->name} must be filed before the leave starts. Your first date ({$firstLabel}) has already passed.", $first->toDateString(), $daysAhead);
            }
            if ($back > $window) {
                $limit = $window === 0 ? 'No past dates are accepted for this leave.' : "The first date can be at most {$window} day(s) before the filing date.";

                return $this->result(false, true, false, self::FLAG_LATE, 'danger', 'The first leave date is too far back',
                    "Your first date ({$firstLabel}) is {$back} day(s) ago. {$limit} Ask HR if this is an exception.", $first->toDateString(), $daysAhead);
            }

            $needsAck = $notice > 0;

            return $this->result(true, false, $needsAck && ! $acknowledged, self::FLAG_LATE, 'warning', 'Late filing',
                $needsAck
                    ? "{$type->name} is normally filed at least {$notice} day(s) before the leave. Your first date ({$firstLabel}) is {$back} day(s) ago, so tick the emergency box and explain the reason."
                    : "Your first date ({$firstLabel}) is {$back} day(s) ago. It will be filed as a late filing and approvers will see that.",
                $first->toDateString(), $daysAhead);
        }

        if ($daysAhead < $notice) {
            if (! $type->allows_late_filing) {
                return $this->result(false, true, false, self::FLAG_SHORT_NOTICE, 'danger', 'More notice is needed',
                    "{$type->name} must be filed at least {$notice} day(s) before the leave. Your first date ({$firstLabel}) is in {$daysAhead} day(s).", $first->toDateString(), $daysAhead);
            }

            return $this->result(true, false, ! $acknowledged, self::FLAG_SHORT_NOTICE, 'warning', 'Short notice',
                "{$type->name} is normally filed at least {$notice} day(s) before the leave, and your first date ({$firstLabel}) is in {$daysAhead} day(s). Tick the emergency box and explain the reason.",
                $first->toDateString(), $daysAhead);
        }

        return $this->result(true, false, false, null, 'info', 'On time',
            $notice > 0 ? "Filed {$daysAhead} day(s) ahead; {$type->name} needs at least {$notice}." : 'No advance notice is required for this leave.',
            $first->toDateString(), $daysAhead);
    }

    /** One plain sentence describing the rule, for the form and the HR rules screen. */
    public function describe(LeaveType $type): string
    {
        $parts = [];
        $parts[] = (int) $type->min_days_notice > 0
            ? "File at least {$type->min_days_notice} day(s) before the first leave date."
            : 'No advance notice is required.';

        if (! $type->allows_late_filing) {
            $parts[] = 'Filings inside the notice period or after the leave date are not accepted.';
        } elseif ((int) $type->max_days_after > 0) {
            $parts[] = (int) $type->min_days_notice > 0
                ? "Emergencies can be filed up to {$type->max_days_after} day(s) after the first leave date, with the emergency box ticked."
                : "It can be filed on return, up to {$type->max_days_after} day(s) after the first leave date.";
        } else {
            $parts[] = 'The leave dates cannot be in the past.';
        }

        return implode(' ', $parts);
    }

    private function result(bool $ok, bool $blocked, bool $needsAck, ?string $flag, string $level, string $title, string $message, ?string $first, ?int $daysAhead): array
    {
        return [
            'ok' => $ok, 'blocked' => $blocked, 'needs_ack' => $needsAck, 'flag' => $flag, 'level' => $level,
            'title' => $title, 'message' => $message, 'first_date' => $first, 'days_ahead' => $daysAhead,
        ];
    }
}
