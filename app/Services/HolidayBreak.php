<?php

namespace App\Services;

use App\Models\User;
use App\Services\HR\DtrSubmissionService;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Holiday break (System Settings > Holiday break): a greeting stands in for the signed-in pages until the break ends.
 * Not maintenance: every page answers 200 and nothing public, no API and no kiosk is touched.
 * A break without a readable end is treated as off, so a bad setting can never lock people out for good.
 */
class HolidayBreak
{
    /** Session flag: this administrator or allowed user pressed "Continue to Atlas". */
    public const SESSION_CONTINUED = 'holiday.continued';

    public const SESSION_INTENDED = 'holiday.intended';

    public function __construct(private SystemSettings $settings) {}

    public function active(): bool
    {
        $ends = $this->endsAt();

        return $this->begun() && $ends !== null && Carbon::now()->lt($ends);
    }

    public function endsAt(): ?Carbon
    {
        return $this->date('holiday.ends_at');
    }

    public function message(): string
    {
        return (string) $this->settings->get('holiday.message');
    }

    public function canSkip(?User $user): bool
    {
        return $user !== null && ($user->isSuperAdmin()
            || in_array((int) $user->id, array_map('intval', (array) $this->settings->get('holiday.bypass_user_ids')), true));
    }

    /** People could not submit during the break, so auto-lock also waits for the first full working day after it. */
    public function pausesDtrLock(): bool
    {
        $ends = $this->endsAt();
        if (! $this->begun() || $ends === null) {
            return false;
        }

        $dayBefore = $ends->copy()->subSecond()->startOfDay();

        return Carbon::now()->lte(app(DtrSubmissionService::class)->addWorkingDays($dayBefore, 1)->endOfDay());
    }

    /** Switched on and past its start (no start means at once). */
    private function begun(): bool
    {
        if ($this->settings->get('holiday.enabled') !== true) {
            return false;
        }

        $starts = $this->date('holiday.starts_at');

        return $starts === null || Carbon::now()->gte($starts);
    }

    private function date(string $key): ?Carbon
    {
        $value = $this->settings->get($key);

        try {
            return $value ? Carbon::parse($value)->setTimezone(config('app.timezone')) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
