<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\ClassSchedule;
use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * LeAP Advising attendance (SWR-2026-0079). The LeAP adviser is whoever holds the section's "LeAP Advising"
 * block in Faculty Loading — usually not the homeroom adviser. One entry per section and date, stored as a
 * Homeroom activity (is_leap) so the Class Admission Slip rules apply to it unchanged.
 */
class LeapAttendanceService
{
    public const TITLE = 'LeAP Advising';

    public function __construct(
        private RosterService $roster,
        private ActivityAttendanceService $activity,
    ) {
    }

    public function isLeapAdviser(User $user): bool
    {
        return $this->blocks()->where('user_id', $user->id)->exists();
    }

    /**
     * The LeAP sections this user records: their own, or every one for homeroom-attendance.admin.
     *
     * @return Collection<int, array{id:int, name:string, level:mixed, day:string, start:string, end:string}> keyed by section id
     */
    public function sectionsFor(User $user): Collection
    {
        return $this->blocks()
            ->with('section:id,levelid,sectionname')
            ->when(! $user->hasPermission('homeroom-attendance.admin'), fn ($q) => $q->where('user_id', $user->id))
            ->get()
            ->filter(fn (ClassSchedule $b) => $b->section !== null)
            ->sortBy(fn (ClassSchedule $b) => sprintf('%02d %s', $b->section->levelid, $b->section->sectionname))
            ->mapWithKeys(fn (ClassSchedule $b) => [(int) $b->section_id => [
                'id' => (int) $b->section_id,
                'name' => $b->section->sectionname,
                'level' => $b->section->levelid,
                'day' => $b->day_of_week,
                'start' => substr((string) $b->start_time, 0, 5),
                'end' => substr((string) $b->end_time, 0, 5),
            ]]);
    }

    /** The most recent date (today or earlier) that falls on the block's weekday. */
    public function lastMeetingDate(string $day): string
    {
        $date = today();

        return ($date->format('l') === $day ? $date : $date->previous($day))->toDateString();
    }

    public function entry(int $sectionId, string $date): ?ActivityLog
    {
        return ActivityLog::where('is_leap', true)->where('section_id', $sectionId)->where('activity_date', $date)->first();
    }

    /**
     * Create or correct the day's entry. Every roster student gets a record, so "present" is recorded too.
     *
     * @param  array{id:int, start:string}  $section  one item of sectionsFor()
     * @param  array<int, array{student_id:int, status:string, remarks?:?string}>  $rows
     */
    public function save(array $section, string $date, array $rows, User $user): ActivityLog
    {
        $schoolYearId = $this->roster->currentSchoolYear()->id;
        $half = Carbon::parse($section['start'])->hour < 12 ? 'am' : 'pm';

        $rows = array_map(fn (array $r) => [
            'student_id' => (int) $r['student_id'],
            'am_status' => $half === 'am' ? $r['status'] : 'present',
            'pm_status' => $half === 'pm' ? $r['status'] : 'present',
            'remarks' => $r['remarks'] ?? null,
        ], $rows);

        if ($log = $this->entry($section['id'], $date)) {
            return $this->activity->update($log, $schoolYearId, self::TITLE, $date, false, $log->session, $user->id, $rows);
        }

        return $this->activity->record($section['id'], $schoolYearId, self::TITLE, $date, false, $user->id, $rows, $half, isLeap: true);
    }

    public function delete(ActivityLog $log): void
    {
        $this->activity->delete($log);
    }

    private function blocks()
    {
        return ClassSchedule::query()
            ->nonTeaching()
            ->active()
            ->where('title', 'like', self::TITLE.'%')
            ->whereNotNull('section_id')
            ->whereNotNull('user_id')
            ->whereIn('academic_term_id', fn ($q) => $q->select('academic_terms.id')->from('academic_terms')
                ->join('school_years', 'school_years.id', '=', 'academic_terms.school_year_id')
                ->where('school_years.is_current', true)
                ->where('academic_terms.is_current', true));
    }
}
