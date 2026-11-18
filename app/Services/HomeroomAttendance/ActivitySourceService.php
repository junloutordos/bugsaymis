<?php

namespace App\Services\HomeroomAttendance;

use App\Models\AMS\Activity;
use App\Models\AMS\ActivityAttendanceDay;
use App\Models\AMS\ActivityParticipant;
use App\Models\AMS\ActivityStudentAttendance;
use App\Models\FacultyLoading\ClassScheduleDayAdjustment;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\ActivityLog;
use Illuminate\Support\Collection;

/**
 * Where an adviser's activity log can start from instead of being typed twice: the AMS activity (Special Order)
 * the section's students are on, or the published Class Schedule day adjustment that carries an activity title.
 * Read-only: it only suggests a title and per-student statuses; the adviser still saves the Homeroom log, and the
 * Class Admission Slip rules (ActivityRecord) apply to that log exactly as for a hand-typed one.
 */
class ActivitySourceService
{
    public function __construct(private RosterService $roster)
    {
    }

    /**
     * @return array{ams: list<array<string,mixed>>, adjustments: list<array<string,mixed>>}
     */
    public function options(Section $section, int $schoolYearId, string $date): array
    {
        $rosterIds = $this->roster->studentsForSection($section->id, $schoolYearId)->pluck('id');

        $taken = ActivityLog::where('section_id', $section->id)->where('activity_date', $date)
            ->whereNotNull('ams_activity_id')->pluck('ams_activity_id');

        $ams = Activity::query()
            ->where('status', '<>', Activity::STATUS_CANCELLED)
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->where(fn ($q) => $q
                ->whereHas('participants', fn ($p) => $p->where('participant_type', 'section')->where('participant_id', $section->id))
                ->orWhereHas('participants', fn ($p) => $p->where('participant_type', 'student')->whereIn('participant_id', $rosterIds)))
            ->orderBy('start_date')
            ->get(['id', 'title', 'start_date', 'end_date', 'venue'])
            ->map(fn (Activity $a) => [
                'id'         => $a->id,
                'title'      => $a->title,
                'venue'      => $a->venue,
                'start_date' => $a->start_date->toDateString(),
                'end_date'   => $a->end_date->toDateString(),
                'logged'     => $taken->contains($a->id),
            ])->values()->all();

        $adjustments = ClassScheduleDayAdjustment::query()
            ->where('status', 'published')
            ->whereDate('effective_date', $date)
            ->whereNotNull('activity_title')
            ->get(['id', 'activity_title', 'grade_levels'])
            ->filter(fn ($a) => empty($a->grade_levels) || in_array((int) $section->levelid, array_map('intval', $a->grade_levels), true))
            ->map(fn ($a) => ['id' => $a->id, 'title' => $a->activity_title])
            ->values()->all();

        return ['ams' => $ams, 'adjustments' => $adjustments];
    }

    /**
     * Per-student statuses for one AMS activity on one day. AMS records attendance as yes/no (per day for a
     * multi-day activity); yes becomes Present for both sessions, no becomes Absent. Only students actually on the
     * activity's roster are returned (the whole section when the section was invited, otherwise just the students
     * added one by one) — the rest were in class and are left "not logged".
     *
     * When nobody is marked attended yet, AMS attendance simply has not been taken: every student comes back
     * Present with `attendance_recorded` false, so an empty AMS sheet can never read as a section-wide absence.
     *
     * @return array{title:string, attendance_recorded:bool, rows:list<array{student_id:int, am_status:string, pm_status:string}>}
     */
    public function prefillFromAms(Section $section, int $schoolYearId, Activity $activity, string $date): array
    {
        $participants = ActivityParticipant::where('activity_id', $activity->id)->get();
        $wholeSection = $participants->contains(fn ($p) => $p->participant_type === 'section' && (int) $p->participant_id === $section->id);
        $individual = $participants->where('participant_type', 'student')->pluck('participant_id')->map(fn ($i) => (int) $i);

        $students = $this->roster->studentsForSection($section->id, $schoolYearId)
            ->filter(fn ($s) => $wholeSection || $individual->contains((int) $s->id));

        $overall = ActivityStudentAttendance::where('activity_id', $activity->id)->pluck('attended', 'participant_id');
        $daily = $activity->isMultiDay()
            ? ActivityAttendanceDay::where('activity_id', $activity->id)->where('participant_type', 'student')
                ->whereDate('date', $date)->pluck('attended', 'participant_id')
            : collect();

        $attended = fn ($studentId) => ($daily->has($studentId) ? $daily->get($studentId) : $overall->get($studentId)) === 'yes';
        $recorded = $students->contains(fn ($s) => $attended($s->id));

        return [
            'title'               => $activity->title,
            'attendance_recorded' => $recorded,
            'rows'                => $students->map(function ($s) use ($attended, $recorded) {
                $status = ! $recorded || $attended($s->id) ? 'present' : 'absent';

                return ['student_id' => (int) $s->id, 'am_status' => $status, 'pm_status' => $status];
            })->values()->all(),
        ];
    }
}
