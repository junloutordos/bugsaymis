<?php

namespace App\Services\Calendar;

use App\Models\User;
use App\Services\PersonalDashboardService;
use Illuminate\Support\Carbon;

/** Everything on one employee's calendar for a range: Atlas items + personal + Google-origin events. */
class CalendarFeedService
{
    public function __construct(
        private PersonalDashboardService $dashboard,
        private PersonalCalendarService $personal,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function events(User $user, Carbon $start, Carbon $end): array
    {
        $atlas = array_map(
            fn (array $e) => $e + ['editable' => false],
            $this->dashboard->calendarEvents($user, $start, $end)
        );

        $own = $this->personal->inRange($user, $start, $end)
            ->map(fn ($e) => $this->personal->serialize($e))
            ->all();

        return collect($atlas)->concat($own)->sortBy('start')->values()->all();
    }
}
