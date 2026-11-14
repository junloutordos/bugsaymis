<?php

namespace App\Services\Calendar;

use App\Models\User;
use App\Services\PersonalDashboardService;
use Illuminate\Support\Carbon;

/** Everything on one employee's calendar for a range: Atlas items + personal + Google-origin events. */
class CalendarFeedService
{
    public function __construct(private PersonalDashboardService $dashboard) {}

    /** @return array<int, array<string, mixed>> */
    public function events(User $user, Carbon $start, Carbon $end): array
    {
        // PersonalDashboardService already merges the user's own events; Atlas-sourced items carry no `editable`, so they default to read-only.
        return array_map(
            fn (array $e) => $e + ['editable' => false],
            $this->dashboard->calendarEvents($user, $start, $end)
        );
    }
}
