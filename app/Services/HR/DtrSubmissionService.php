<?php

namespace App\Services\HR;

use App\Models\HR\DtrSubmission;
use App\Models\HR\DtrSubmissionSetting;
use App\Models\HR\Holiday;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Period, coverage, due-date and lock rules for the per-period DTR penned-entry submission.
 * Plantilla submit a fixed calendar month; non-plantilla (COS) declare their own cut-off range.
 */
class DtrSubmissionService
{
    public const PLANTILLA = ['Plantilla Teaching', 'Plantilla Non-Teaching'];
    public const NON_PLANTILLA = ['COS Teaching', 'COS Non Teaching'];
    public const TEACHING = ['Plantilla Teaching', 'COS Teaching'];
    public const MAX_RANGE_DAYS = 31;

    /** @var array<string, DtrSubmissionSetting> */
    private array $settings = [];

    public function groupFor(User $u): ?string
    {
        return match (true) {
            in_array($u->emp_category, self::PLANTILLA, true)     => 'plantilla',
            in_array($u->emp_category, self::NON_PLANTILLA, true) => 'non_plantilla',
            default                                               => null,
        };
    }

    public function settings(string $group): DtrSubmissionSetting
    {
        return $this->settings[$group] ??= DtrSubmissionSetting::forGroup($group);
    }

    /** Last day already covered by a submitted/approved period; the day before `required_from` when none. */
    public function coveredThrough(User $u): Carbon
    {
        $group = $this->groupFor($u);
        $last = DtrSubmission::where('user_id', $u->id)->whereIn('status', ['submitted', 'approved'])->max('date_to');

        return $last
            ? Carbon::parse($last)->startOfDay()
            : Carbon::parse($this->settings($group)->required_from)->startOfDay()->subDay();
    }

    /** @return array{from:Carbon,to:?Carbon,group:string}|null */
    public function nextPeriod(User $u): ?array
    {
        $group = $this->groupFor($u);
        if (! $group) {
            return null;
        }
        $from = $this->coveredThrough($u)->addDay();

        return [
            'from'  => $from,
            'to'    => $group === 'plantilla' ? $from->copy()->endOfMonth()->startOfDay() : null,
            'group' => $group,
        ];
    }

    /** End of the period the due/lock dates count from (non-plantilla: the expected cycle after the last covered day). */
    public function referenceEnd(User $u): Carbon
    {
        $p = $this->nextPeriod($u);

        return $p['to'] ?? $p['from']->copy()->addDays($this->settings($p['group'])->expected_cycle_days - 1);
    }

    public function dueDate(User $u): Carbon
    {
        $group = $this->groupFor($u);

        return $this->referenceEnd($u)->addDays($this->settings($group)->due_days_after_period_end);
    }

    public function lockDate(User $u): Carbon
    {
        $group = $this->groupFor($u);

        return $this->addWorkingDays($this->referenceEnd($u), $this->settings($group)->auto_lock_working_days, $u->emp_category);
    }

    /** Skips Saturdays, Sundays and whole-day holidays that apply to the category. */
    public function addWorkingDays(Carbon $from, int $n, ?string $empCategory = null): Carbon
    {
        $holidays = Holiday::where('is_active', true)->get()
            ->filter(fn (Holiday $h) => $h->excusesWork() && ! $h->isPartial() && $h->appliesToEmployee($empCategory));

        $d = $from->copy();
        while ($n > 0) {
            $d->addDay();
            if ($d->isWeekend() || $holidays->contains(fn (Holiday $h) => $h->appliesOn($d))) {
                continue;
            }
            $n--;
        }

        return $d;
    }

    /** @throws ValidationException */
    public function validateRange(User $u, string $from, string $to, ?Carbon $today = null): void
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $period = $this->nextPeriod($u);
        if (! $period) {
            $this->fail('date_from', 'Your employment category does not submit a DTR period.');
        }
        $f = Carbon::parse($from)->startOfDay();
        $t = Carbon::parse($to)->startOfDay();

        if (! $f->isSameDay($period['from'])) {
            $this->fail('date_from', 'Your next period starts on ' . $period['from']->format('F j, Y') . '.');
        }
        if ($period['group'] === 'plantilla' && ! $t->isSameDay($period['to'])) {
            $this->fail('date_to', 'Plantilla DTR is submitted for the whole month, ending ' . $period['to']->format('F j, Y') . '.');
        }
        if ($t->lt($f)) {
            $this->fail('date_to', 'The end date cannot be before the start date.');
        }
        if ($t->gt($today)) {
            $this->fail('date_to', 'You can only submit a period that has already ended.');
        }
        if ($f->diffInDays($t) + 1 > self::MAX_RANGE_DAYS) {
            $this->fail('date_to', 'A period cannot be longer than ' . self::MAX_RANGE_DAYS . ' days.');
        }
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
