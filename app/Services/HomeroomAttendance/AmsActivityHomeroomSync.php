<?php

namespace App\Services\HomeroomAttendance;

use App\Models\AMS\Activity;
use App\Models\AMS\ActivityAttendanceDay;
use App\Models\AMS\ActivityStudentAttendance;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\Registrar\StudentEnrollment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * SWR-2026-0045 — attendance an organiser records in AMS (yes/no per student, per day for a multi-day activity)
 * is written into each student's home section as a Homeroom activity log, so an absence reaches the Class
 * Admission Slip queue without the adviser typing it twice.
 *
 * Safety rules:
 *  - nothing is written for a day until at least one student is marked attended (an untouched AMS sheet is
 *    "not taken", never a mass absence), and weekends of a multi-day activity are skipped;
 *  - activities before AdmissionSlip::ACTIVITY_SLIPS_FROM are not written (they never resurface as slips);
 *  - an adviser's own log for the same AMS activity and day is never touched, and a synced log the adviser later
 *    edits (ams_synced = false) is theirs from then on;
 *  - a record a slip already resolved is never changed; a locked (submitted) month is skipped, not an error.
 */
class AmsActivityHomeroomSync
{
    public function __construct(
        private ActivityAttendanceService $attendance,
        private AdmissionSlipService $slips,
    ) {
    }

    /** @return int number of section-days written or refreshed */
    public function sync(Activity $activity, int $userId): int
    {
        $sy = SchoolYear::where('is_current', true)->first();
        if (! $sy || $activity->isCancelled()) {
            return 0;
        }

        $overall = ActivityStudentAttendance::where('activity_id', $activity->id)->pluck('attended', 'participant_id');
        if ($overall->isEmpty()) {
            return 0;
        }

        $daily = $activity->isMultiDay()
            ? ActivityAttendanceDay::where('activity_id', $activity->id)->where('participant_type', 'student')->get()
                ->groupBy(fn ($r) => Carbon::parse($r->date)->toDateString())
                ->map(fn ($g) => $g->pluck('attended', 'participant_id'))
            : collect();

        $homeSection = StudentEnrollment::whereIn('student_id', $overall->keys())
            ->where('school_year_id', $sy->id)->where('status', 'enrolled')
            ->pluck('section_id', 'student_id');

        $written = 0;
        foreach ($this->days($activity) as $day) {
            $attended = fn ($studentId) => ($daily->get($day)?->get($studentId) ?? $overall->get($studentId)) === 'yes';
            if (! $overall->keys()->contains(fn ($id) => $attended($id))) {
                continue;
            }

            $bySection = $overall->keys()->filter(fn ($id) => $homeSection->has($id))->groupBy(fn ($id) => (int) $homeSection->get($id));
            foreach ($bySection as $sectionId => $studentIds) {
                $rows = $studentIds->map(function ($id) use ($attended) {
                    $status = $attended($id) ? 'present' : 'absent';

                    return ['student_id' => (int) $id, 'am_status' => $status, 'pm_status' => $status];
                })->values()->all();

                $written += $this->syncSectionDay($activity, (int) $sectionId, $sy->id, $day, $rows, $userId) ? 1 : 0;
            }
        }

        return $written;
    }

    /** @return list<string> weekdays the activity runs on, from the slip cutoff on */
    private function days(Activity $activity): array
    {
        $days = $activity->isMultiDay() ? $activity->attendanceDayList() : [$activity->start_date->toDateString()];

        return array_values(array_filter($days, fn ($d) => $d >= AdmissionSlip::ACTIVITY_SLIPS_FROM && ! Carbon::parse($d)->isWeekend()));
    }

    private function syncSectionDay(Activity $activity, int $sectionId, int $schoolYearId, string $day, array $rows, int $userId): bool
    {
        try {
            $log = ActivityLog::where('section_id', $sectionId)->where('activity_date', $day)
                ->where('ams_activity_id', $activity->id)->first();

            if ($log && ! $log->ams_synced) {
                return false;   // the adviser's own log
            }

            if ($log && ! $log->records()->where('excused_status', '!=', 'n_a')->exists()) {
                $this->attendance->delete($log);   // nothing resolved: rewrite cleanly (also undoes a Daily mirror)
                $log = null;
            }

            if (! $log) {
                $created = $this->attendance->record($sectionId, $schoolYearId, $activity->title, $day, false, $userId, $rows, 'whole', $activity->id);
                $created->update(['ams_synced' => true]);

                return true;
            }

            DB::transaction(function () use ($log, $rows) {
                foreach ($rows as $row) {
                    $record = ActivityRecord::where('homeroom_activity_log_id', $log->id)->where('student_id', $row['student_id'])->first();
                    if (! $record) {
                        $record = ActivityRecord::create(['homeroom_activity_log_id' => $log->id] + $row);
                        $record->setRelation('activityLog', $log);
                        $this->slips->linkActivityToExistingSlip($record, $log->activity_date->toDateString());
                    } elseif ($record->excused_status === 'n_a') {
                        $record->update(['am_status' => $row['am_status'], 'pm_status' => $row['pm_status']]);
                    }
                }
            });

            return true;
        } catch (HttpException) {
            return false;   // e.g. the month's report was already submitted
        }
    }
}
