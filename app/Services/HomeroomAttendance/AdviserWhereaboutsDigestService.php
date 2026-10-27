<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\LoadAssignment;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\SchoolCalendarService;
use Illuminate\Support\Carbon;

/**
 * End-of-day note to each homeroom adviser listing which of their students need attention today (present at
 * homeroom but absent/cut in a period, or no gate scan). One notice per adviser per day; sent only when there is
 * something to report, and only on school days, so a teacher correcting a mark during the day never pings anyone.
 */
class AdviserWhereaboutsDigestService
{
    public function __construct(
        private RosterService $roster,
        private StudentWhereaboutsService $whereabouts,
        private SchoolCalendarService $calendar,
    ) {
    }

    /** @return array{advisers:int, notified:int} */
    public function run(?Carbon $now = null): array
    {
        $now ??= now();
        $result = ['advisers' => 0, 'notified' => 0];
        $date = $now->toDateString();

        if (! $this->calendar->isSchoolDay($date)) {
            return $result;
        }

        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $userIds = LoadAssignment::where('academic_term_id', $term->id)->whereNotNull('designation_id')->pluck('user_id')->unique();
        User::whereIn('id', $userIds)->where('status', '<>', 'inactive')->get()->each(function (User $adviser) use ($term, $sy, $date, &$result) {
            $sections = $this->roster->myAdvisorySections($adviser, $term->id, $sy->id);
            if ($sections->isEmpty()) {
                return;
            }
            $result['advisers']++;

            $lines = [];
            foreach ($sections as $section) {
                $rows = $this->whereabouts->forDay($this->roster->studentsForSection($section->id, $sy->id), $section->id, $sy->id, $date);
                foreach ($rows as $row) {
                    foreach ($row['alerts'] as $alert) {
                        $lines[] = "{$row['name']} — {$alert}";
                    }
                }
            }
            if ($lines === []) {
                return;
            }

            $shown = array_slice($lines, 0, 8);
            $more = count($lines) - count($shown);
            NotificationService::notifyUser(
                $adviser, 'Homeroom Advisory', 'Whereabouts '.$date, 'Students need your attention',
                route('homeroom-attendance.my-advisory.whereabouts', ['date' => $date]),
                implode("\n", $shown).($more > 0 ? "\n…and {$more} more" : ''),
            );
            $result['notified']++;
        });

        return $result;
    }
}
