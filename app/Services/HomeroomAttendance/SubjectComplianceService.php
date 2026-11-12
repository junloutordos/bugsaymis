<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\HomeroomAttendance\AttendanceReminder;
use App\Models\HomeroomAttendance\ComplianceWaiver;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordRosterService;
use App\Services\NotificationService;
use App\Services\SchoolCalendarService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Did each subject teacher actually log attendance on the days their class met?"
 *
 * Expected = the section's active, regular class schedule (subject × weekday)
 * on every school day of the quarter up to today. Logged = the subject has at
 * least one Class Record attendance row for that date whose
 * synced_from_homeroom flag is false — i.e. the teacher created the date or
 * touched a cell. Rows Homeroom pre-filled from the adviser's own save are
 * deliberately ignored; counting them would make every subject look
 * "submitted" the moment the adviser saves.
 *
 * Today is "pending", not "missing" — the teacher still has the day.
 *
 * Covered classes: when the scheduled teacher is on approved travel or leave
 * that day and a different teacher logged their own attendance for this
 * section (typically under their own subject, e.g. a Computer Science teacher
 * holding the English period), the slot counts as logged and the matrix names
 * the cover in `covered`. Without that the absent teacher stays "missing",
 * because attendance is matched by subject (ERR-2026-0196).
 *
 * Shared classes: Science Core and elective classes run under their own
 * synthetic SCI-/ELEC- sections, so each is counted in the homeroom of every
 * student who belongs to it (student_enrollments.section_id), as an extra row.
 * For those rows "logged" is judged on that homeroom's own students — a
 * teacher who logged the class for other homerooms but skipped this one's
 * students is flagged to this homeroom. No homeroom is created for them.
 */
class SubjectComplianceService
{
    public function __construct(
        private QuarterService $quarters,
        private SchoolCalendarService $calendar,
        private RosterService $roster,
        private ClassRecordRosterService $classRoster,
        private ComplianceNotifier $notifier,
    ) {
    }

    // ── Matrix for one section ─────────────────────────────────────────────────

    /**
     * @param  array{0:string,1:string}|null  $range  optional [from, to] (Y-m-d) clipping the quarter's school days (reports)
     */
    public function matrix(Section $section, SchoolYear $sy, int $quarter, ?array $range = null): array
    {
        $today = CarbonImmutable::today()->toDateString();
        $dates = $this->schoolDays($section, $sy, $quarter, $today);
        if ($range) {
            $dates = array_values(array_filter($dates, fn ($d) => $d >= $range[0] && $d <= $range[1]));
        }

        $waivers = $this->waiverIndex($section->id, $dates);
        $windows = $this->calendar->windowsFor($dates, $section->levelid);   // partial-day suspensions

        $subjects = $this->expectedSubjects($section, $sy);
        $shared = $this->sharedClasses($section, $sy, $subjects);
        $subjects += $shared['rows'];
        $logged = $this->loggedSet($section, $sy, $dates);
        $sharedLogged = $this->sharedLoggedSet($section, $sy, $dates, array_merge(...array_column($shared['rows'], 'record_ids') ?: [[]]));
        $away = $this->awayIndex(array_values(array_unique(array_column($subjects, 'teacher_id'))), $dates);
        $coverLogs = $away === [] ? [] : $this->teacherLogIndex($section, $sy, $dates);

        $cells = [];
        $covered = [];
        $byDate = [];
        $rows = [];
        $teacherSubjectMissing = [];
        $waivedByDate = [];

        foreach ($subjects as $key => $subject) {
            $row = $subject + ['expected' => 0, 'logged' => 0, 'missing' => 0, 'pending' => 0, 'waived' => 0];

            foreach ($dates as $date) {
                $weekday = CarbonImmutable::parse($date)->format('l');
                if (! in_array($weekday, $subject['weekdays'], true)) {
                    continue;
                }

                // Every slot this subject has that day falls inside a suspension window: nothing was held.
                if (isset($windows[$date]) && SchoolCalendarService::allSlotsSuspended($subject['slots'][$weekday] ?? [], $windows[$date])) {
                    continue;
                }

                if ($this->isWaived($waivers, $subject['teacher_id'], $subject['subject_id'] ?? null, $date)) {
                    $cells[$key][$date] = 'waived';
                    $row['waived']++;
                    $waivedByDate[$date][] = $this->dayEntry($subject, 'waived');
                    continue;
                }

                if (isset($subject['record_id'])) {
                    $isLogged = false;
                    foreach ($subject['record_ids'] ?? [$subject['record_id']] as $recordId) {
                        if (isset($sharedLogged[$date.'|'.$recordId])) {
                            $isLogged = true;
                            break;
                        }
                    }
                } else {
                    $isLogged = isset($logged[$date.'|'.$subject['subject_id']]);
                }

                if (! $isLogged && isset($away[$subject['teacher_id'].'|'.$date])) {
                    $cover = collect($coverLogs[$date] ?? [])->except($subject['teacher_id'])->first();
                    if ($cover !== null) {
                        $isLogged = true;
                        $covered[$key][$date] = $cover;
                    }
                }

                $state = $isLogged ? 'logged' : ($date < $today ? 'missing' : 'pending');

                $cells[$key][$date] = $state;
                $row['expected']++;
                $row[$state]++;

                $byDate[$date] ??= ['expected' => 0, 'logged' => 0, 'pending' => 0, 'missing' => [], 'subjects' => []];
                $byDate[$date]['expected']++;
                $byDate[$date]['subjects'][] = $this->dayEntry($subject, $state);
                if ($state === 'logged') {
                    $byDate[$date]['logged']++;
                } elseif ($state === 'pending') {
                    $byDate[$date]['pending']++;
                } else {
                    $label = $subject['subject_name'].(isset($subject['shared']) ? ' ('.$subject['class_label'].')' : '');
                    $byDate[$date]['missing'][] = [
                        'subject' => $label, 'teacher' => $subject['teacher_name'], 'teacher_id' => $subject['teacher_id'],
                    ];
                    $teacherSubjectMissing[$subject['teacher_id']][$key] ??= [
                        'label' => $label, 'record_id' => $subject['record_id'] ?? null, 'dates' => [],
                    ];
                    $teacherSubjectMissing[$subject['teacher_id']][$key]['dates'][] = $date;
                }
            }

            $row['rate'] = ($row['logged'] + $row['missing']) > 0
                ? (int) round($row['logged'] / ($row['logged'] + $row['missing']) * 100)
                : null;
            $rows[] = $row + ['key' => $key];
        }

        foreach ($waivedByDate as $date => $entries) {
            if (isset($byDate[$date])) {
                array_push($byDate[$date]['subjects'], ...$entries);
            }
        }

        $summary = [
            'expected' => array_sum(array_column($rows, 'expected')),
            'logged'   => array_sum(array_column($rows, 'logged')),
            'missing'  => array_sum(array_column($rows, 'missing')),
            'pending'  => array_sum(array_column($rows, 'pending')),
            'waived'   => array_sum(array_column($rows, 'waived')),
        ];
        $summary['rate'] = ($summary['logged'] + $summary['missing']) > 0
            ? (int) round($summary['logged'] / ($summary['logged'] + $summary['missing']) * 100)
            : null;

        return [
            'quarter'        => $quarter,
            'dates'          => $dates,
            'subjects'       => $rows,
            'cells'          => $cells,
            'covered'        => $covered,
            'byDate'         => $byDate,
            'summary'        => $summary,
            // School days where a class met and NO teacher logged anything — the
            // gap that never shows up as a column on the Daily grid.
            'noneLoggedDays' => collect($byDate)
                ->filter(fn ($d, $date) => $date < $today && $d['logged'] === 0 && $d['expected'] > 0)
                ->keys()->values()->all(),
            'teacherMissing' => $teacherSubjectMissing,
            'unscheduledShared' => $shared['unscheduled'],
            'lastReminded'   => $this->lastReminded($section->id),
            'waivers'        => $this->waiverList($section->id, $dates),
        ];
    }

    /**
     * Teachers on approved travel or approved leave, by date.
     *
     * @param  array<int, int>  $teacherIds
     * @param  array<int, string>  $dates
     * @return array<string, true>  "teacherId|Y-m-d" => true
     */
    private function awayIndex(array $teacherIds, array $dates): array
    {
        if ($teacherIds === [] || $dates === []) {
            return [];
        }

        [$from, $to] = [min($dates), max($dates)];
        $away = [];

        // Travel Order approved by the Campus Director onward (not draft / in-review / returned / cancelled).
        DB::table('travel_requests')
            ->whereIn('traveler_id', $teacherIds)
            ->whereIn('status', ['ocd_approved', 'transport_arranged', 'cash_advance_processing', 'dv_created', 'released', 'completed', 'liquidated'])
            ->where('start_date', '<=', $to)->where('end_date', '>=', $from)
            ->get(['traveler_id', 'start_date', 'end_date'])
            ->each(function ($t) use (&$away, $dates) {
                foreach ($dates as $d) {
                    if ($d >= Carbon::parse($t->start_date)->toDateString() && $d <= Carbon::parse($t->end_date)->toDateString()) {
                        $away[$t->traveler_id.'|'.$d] = true;
                    }
                }
            });

        DB::table('leave_applications')
            ->whereIn('user_id', $teacherIds)
            ->where('status', 'approved')
            ->whereNull('deleted_at')
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)
            ->get(['user_id', 'date_from', 'date_to', 'dates'])
            ->each(function ($l) use (&$away, $dates) {
                $listed = $l->dates ? array_map(fn ($d) => Carbon::parse($d)->toDateString(), (array) json_decode($l->dates, true)) : [];
                foreach ($dates as $d) {
                    $inRange = $d >= Carbon::parse($l->date_from)->toDateString() && $d <= Carbon::parse($l->date_to)->toDateString();
                    if ($listed !== [] ? in_array($d, $listed, true) : $inRange) {
                        $away[$l->user_id.'|'.$d] = true;
                    }
                }
            });

        return $away;
    }

    /**
     * Who logged attendance for this section on each date, whatever the subject
     * (teacher-originated rows only).
     *
     * @param  array<int, string>  $dates
     * @return array<string, array<int, string>>  "Y-m-d" => [teacher_id => name]
     */
    private function teacherLogIndex(Section $section, SchoolYear $sy, array $dates): array
    {
        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'cad.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->join('users as u', 'u.id', '=', 'cr.teacher_id')
            ->where('cr.section_id', $section->id)
            ->where('cr.school_year_id', $sy->id)
            ->where('car.synced_from_homeroom', false)
            ->whereBetween('cad.date', [min($dates), max($dates)])
            ->select('cad.date', 'u.id as teacher_id', 'u.name')
            ->distinct()
            ->get();

        $index = [];
        foreach ($rows as $row) {
            $index[Carbon::parse($row->date)->toDateString()][(int) $row->teacher_id] = $row->name;
        }

        return $index;
    }

    /** One subject's state on a day, for the Daily page's day panel. */
    private function dayEntry(array $subject, string $state): array
    {
        return [
            'subject'    => $subject['subject_name'].(isset($subject['shared']) ? ' ('.$subject['class_label'].')' : ''),
            'teacher'    => $subject['teacher_name'],
            'teacher_id' => $subject['teacher_id'],
            'state'      => $state,
        ];
    }

    /** @return array<string, array<int, int|null>> "teacherId|date" => subject ids waived (null = all) */
    private function waiverIndex(int $sectionId, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $index = [];
        ComplianceWaiver::where('section_id', $sectionId)->whereIn('date', $dates)
            ->get(['teacher_id', 'subject_id', 'date'])
            ->each(function ($w) use (&$index) {
                $index[$w->teacher_id.'|'.$w->date->toDateString()][] = $w->subject_id;
            });

        return $index;
    }

    private function isWaived(array $index, int $teacherId, ?int $subjectId, string $date): bool
    {
        $subjects = $index[$teacherId.'|'.$date] ?? null;
        if ($subjects === null) {
            return false;
        }

        return in_array(null, $subjects, true) || ($subjectId !== null && in_array($subjectId, $subjects, true));
    }

    /** @return array<int, array<string, mixed>> */
    private function waiverList(int $sectionId, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        return ComplianceWaiver::where('section_id', $sectionId)->whereIn('date', $dates)
            ->with(['teacher:id,name', 'creator:id,name'])->orderBy('date')->get()
            ->map(fn ($w) => [
                'id' => $w->id, 'teacher_id' => $w->teacher_id, 'teacher' => $w->teacher?->name,
                'subject_id' => $w->subject_id, 'date' => $w->date->toDateString(),
                'reason' => $w->reason, 'by' => $w->creator?->name,
            ])->all();
    }

    /** @return array<int, string> teacher_id => ISO timestamp of the latest reminder for this section */
    private function lastReminded(int $sectionId): array
    {
        return AttendanceReminder::where('section_id', $sectionId)
            ->orderBy('sent_at')
            ->get(['teacher_id', 'sent_at'])
            ->pluck('sent_at', 'teacher_id')
            ->map(fn ($t) => $t->toIso8601String())
            ->all();
    }

    /**
     * School days to judge: the configured quarter range clamped to the school
     * year and today. With no configured range (Unassigned / uncalendared
     * quarter) fall back to dates something was actually logged on.
     *
     * @return array<int, string>
     */
    private function schoolDays(Section $section, SchoolYear $sy, int $quarter, string $today): array
    {
        $range = $quarter >= 1 ? $this->quarters->ranges($sy->id)->firstWhere('quarter', $quarter) : null;
        $syStart = Carbon::parse($sy->start_date ?? '2000-01-01')->toDateString();

        if ($range && ($range->start_date || $range->end_date)) {
            $start = max($syStart, $range->start_date?->toDateString() ?? $syStart);
            $end = min($today, $range->end_date?->toDateString() ?? $today);

            $days = [];
            for ($d = CarbonImmutable::parse($start); $d->toDateString() <= $end; $d = $d->addDay()) {
                if (! $d->isWeekend()) {
                    $days[] = $d->toDateString();
                }
            }
        } else {
            $ranges = $this->quarters->ranges($sy->id);
            $days = DB::table('class_record_attendance_dates as cad')
                ->join('class_record_quarters as crq', 'crq.id', '=', 'cad.class_record_quarter_id')
                ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
                ->where('cr.section_id', $section->id)->where('cr.school_year_id', $sy->id)
                ->where('cad.date', '<=', $today)
                ->distinct()->pluck('cad.date')
                ->map(fn ($d) => Carbon::parse($d)->toDateString())
                ->filter(fn ($d) => $this->quarters->bucket($ranges, $d) === $quarter)
                ->sort()->values()->all();
        }

        $closed = $this->calendar->nonSchoolDays($days, $section->levelid);

        return array_values(array_diff($days, $closed));
    }

    /** @return array<string, array{subject_id:int, subject_name:string, teacher_id:int, teacher_name:string, weekdays:array<int,string>}> */
    private function expectedSubjects(Section $section, SchoolYear $sy): array
    {
        $schedules = ClassSchedule::classes()
            ->where('section_id', $section->id)
            ->where('school_year_id', $sy->id)
            ->where('status', 'active')
            ->where('session_type', 'regular')
            ->whereNotNull('subject_id')
            ->whereNotNull('user_id')
            ->with(['subject:id,name', 'faculty:id,name'])
            ->get();

        $out = [];
        foreach ($schedules as $s) {
            $key = $s->subject_id.'_'.$s->user_id;
            $out[$key] ??= [
                'subject_id'   => (int) $s->subject_id,
                'subject_name' => $s->subject?->name ?? 'Unknown Subject',
                'teacher_id'   => (int) $s->user_id,
                'teacher_name' => $s->faculty?->name ?? 'Unassigned',
                'weekdays'     => [],
                'slots'        => [],
            ];
            if (! in_array($s->day_of_week, $out[$key]['weekdays'], true)) {
                $out[$key]['weekdays'][] = $s->day_of_week;
            }
            $out[$key]['slots'][$s->day_of_week][] = [$s->start_time, $s->end_time];
        }

        uasort($out, fn ($a, $b) => strcmp($a['subject_name'], $b['subject_name']));

        return $out;
    }

    /**
     * Science Core / elective classes that have at least one active member
     * currently enrolled in this homeroom, as extra expected rows, plus those
     * that can't be checked because no schedule was found.
     *
     * @param  array<string, array>  $own  the homeroom's own expected rows (to avoid double counting)
     * @return array{rows: array<string, array>, unscheduled: array<int, array{subject_name:string, class_label:string, members:int}>}
     */
    private function sharedClasses(Section $section, SchoolYear $sy, array $own): array
    {
        $records = DB::table('class_record_students as crs')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->join('subjects as sub', 'sub.id', '=', 'cr.subject_id')
            ->join('student_enrollments as se', 'se.student_id', '=', 'crs.student_id')
            ->leftJoin('sections as cs', 'cs.id', '=', 'cr.section_id')
            ->where('cr.school_year_id', $sy->id)
            ->where('se.school_year_id', $sy->id)
            ->where('se.status', 'enrolled')
            ->where('se.section_id', $section->id)
            ->where('crs.is_active', true)
            ->where(function ($q) use ($section) {
                $q->whereNull('cr.section_id')->orWhere('cr.section_id', '<>', $section->id);
            })
            ->where(function ($q) {
                $q->whereIn('sub.subject_type', ['science_core', 'elective'])
                    ->orWhere('cs.sectionname', 'like', 'SCI-%')
                    ->orWhere('cs.sectionname', 'like', 'ELEC-%');
            })
            ->groupBy('cr.id', 'cr.section_id', 'cr.subject_id', 'sub.name', 'sub.code', 'sub.subject_type', 'cs.sectionname', 'cr.status')
            ->select(
                'cr.id as record_id', 'cr.status as record_status', 'cr.section_id', 'cr.subject_id', 'sub.name as subject_name', 'sub.code', 'sub.subject_type',
                'cs.sectionname', DB::raw('COUNT(DISTINCT crs.student_id) as members'),
            )
            ->get();

        if ($records->isEmpty()) {
            return ['rows' => [], 'unscheduled' => []];
        }

        // Schedule lives on the synthetic section; a sectionless elective's
        // record may not point at it, so fall back to the subject's ELEC- section.
        $scheduleSection = [];
        foreach ($records as $r) {
            $synthetic = str_starts_with((string) $r->sectionname, 'SCI-') || str_starts_with((string) $r->sectionname, 'ELEC-');
            $scheduleSection[$r->record_id] = $synthetic
                ? (int) $r->section_id
                : ($r->subject_type === 'elective'
                    ? $this->classRoster->electiveSectionId((new Subject)->forceFill(['id' => $r->subject_id, 'code' => $r->code, 'subject_type' => $r->subject_type]), $sy->id)
                    : null);
        }

        $schedules = ClassSchedule::classes()
            ->whereIn('section_id', array_filter(array_unique($scheduleSection)))
            ->where('school_year_id', $sy->id)
            ->where('status', 'active')
            ->where('session_type', 'regular')
            ->whereNotNull('subject_id')
            ->whereNotNull('user_id')
            ->with('faculty:id,name')
            ->get();

        $ownKeys = collect($own)->map(fn ($r) => $r['subject_id'].'_'.$r['teacher_id'])->all();
        $rows = [];
        $unscheduled = [];

        foreach ($records as $r) {
            $label = $r->subject_type === 'science_core' || str_starts_with((string) $r->sectionname, 'SCI-') ? 'Science Core' : 'Elective';
            $matching = $schedules->filter(fn ($s) => (int) $s->section_id === (int) $scheduleSection[$r->record_id] && (int) $s->subject_id === (int) $r->subject_id);

            if ($matching->isEmpty()) {
                $unscheduled[$r->subject_id.'_'.$label] ??= ['subject_name' => $r->subject_name, 'class_label' => $label, 'members' => (int) $r->members];
                continue;
            }

            foreach ($matching->groupBy('user_id') as $userId => $teacherRows) {
                if (in_array($r->subject_id.'_'.$userId, $ownKeys, true)) {
                    continue;
                }
                // One row per subject + teacher. A class can have several records
                // (an archived one left over from a re-created record, a draft, ...);
                // listing each would double the expected meetings and leave the
                // half with no attendance reading as "not logged".
                $key = 'x'.$r->subject_id.'_'.$userId;
                $isArchived = $r->record_status === 'archived';
                if (isset($rows[$key])) {
                    $rows[$key]['record_ids'][] = (int) $r->record_id;
                    if (! $isArchived && ! empty($rows[$key]['archived_primary'])) {
                        // Prefer the live record as the row's primary record and member count.
                        $rows[$key]['record_id'] = (int) $r->record_id;
                        $rows[$key]['members'] = (int) $r->members;
                        $rows[$key]['archived_primary'] = false;
                    }
                    continue;
                }
                $rows[$key] = [
                    'subject_id'   => (int) $r->subject_id,
                    'subject_name' => $r->subject_name,
                    'teacher_id'   => (int) $userId,
                    'teacher_name' => $teacherRows->first()->faculty?->name ?? 'Unassigned',
                    'weekdays'     => $teacherRows->pluck('day_of_week')->unique()->values()->all(),
                    'slots'        => $teacherRows->groupBy('day_of_week')->map(fn ($rows) => $rows->map(fn ($s) => [$s->start_time, $s->end_time])->values()->all())->all(),
                    'shared'       => $label === 'Science Core' ? 'science_core' : 'elective',
                    'class_label'  => $label,
                    'members'      => (int) $r->members,
                    'record_id'    => (int) $r->record_id,
                    'record_ids'   => [(int) $r->record_id],
                    'archived_primary' => $isArchived,
                ];
            }
        }

        foreach ($rows as &$row) {
            unset($row['archived_primary']);
        }
        unset($row);

        uasort($rows, fn ($a, $b) => strcmp($a['subject_name'], $b['subject_name']));

        return ['rows' => $rows, 'unscheduled' => array_values($unscheduled)];
    }

    /**
     * Shared-class attendance judged on THIS homeroom's own students: a
     * teacher-originated row for at least one of them on the date.
     *
     * @param  array<int, string>  $dates
     * @param  array<int, int>  $recordIds
     * @return array<string, true>  "Y-m-d|class_record_id" => true
     */
    private function sharedLoggedSet(Section $section, SchoolYear $sy, array $dates, array $recordIds): array
    {
        if ($dates === [] || $recordIds === []) {
            return [];
        }

        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('student_enrollments as se', 'se.student_id', '=', 'crs.student_id')
            ->where('se.school_year_id', $sy->id)
            ->where('se.status', 'enrolled')
            ->where('se.section_id', $section->id)
            ->whereIn('crq.class_record_id', $recordIds)
            ->where('car.synced_from_homeroom', false)
            ->whereBetween('cad.date', [min($dates), max($dates)])
            ->select('cad.date', 'crq.class_record_id as record_id')
            ->distinct()
            ->get();

        $set = [];
        foreach ($rows as $row) {
            $set[Carbon::parse($row->date)->toDateString().'|'.$row->record_id] = true;
        }

        return $set;
    }

    /**
     * Teacher-originated attendance only (see class docblock).
     *
     * @param  array<int, string>  $dates
     * @return array<string, true>  "Y-m-d|subject_id" => true
     */
    private function loggedSet(Section $section, SchoolYear $sy, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'cad.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $section->id)
            ->where('cr.school_year_id', $sy->id)
            ->where('car.synced_from_homeroom', false)
            ->whereBetween('cad.date', [min($dates), max($dates)])
            ->select('cad.date', DB::raw('COALESCE(cad.subject_id, cr.subject_id) as subject_id'))
            ->distinct()
            ->get();

        $set = [];
        foreach ($rows as $row) {
            $set[Carbon::parse($row->date)->toDateString().'|'.$row->subject_id] = true;
        }

        return $set;
    }

    // ── Overview across the sections a user may monitor ───────────────────────

    public function overview(User $user, SchoolYear $sy, AcademicTerm $term, int $quarter): array
    {
        $sections = $this->roster->accessibleSections($user, $term->id, $sy->id);

        $sectionRows = [];
        $teachers = [];
        $sharedByClass = []; // record_id|teacher_id => union across homerooms

        foreach ($sections as $section) {
            $matrix = $this->matrix($section, $sy, $quarter);
            $s = $matrix['summary'];

            $sectionRows[] = [
                'section_id'      => $section->id,
                'name'            => $section->sectionname,
                'level'           => $section->levelid,
                'expected'        => $s['expected'],
                'logged'          => $s['logged'],
                'missing'         => $s['missing'],
                'pending'         => $s['pending'],
                'rate'            => $s['rate'],
                'none_logged_days' => count($matrix['noneLoggedDays']),
                'unscheduled_shared' => count($matrix['unscheduledShared']),
            ];

            foreach ($matrix['subjects'] as $row) {
                $id = $row['teacher_id'];
                $teachers[$id] ??= [
                    'teacher_id' => $id, 'teacher_name' => $row['teacher_name'],
                    'expected' => 0, 'logged' => 0, 'missing' => 0, 'classes' => [], 'last_reminded' => null,
                ];

                $reminded = $matrix['lastReminded'][$id] ?? null;
                if ($reminded && ($teachers[$id]['last_reminded'] === null || $reminded > $teachers[$id]['last_reminded'])) {
                    $teachers[$id]['last_reminded'] = $reminded;
                }

                if (isset($row['record_id'])) {
                    // A shared class is one class however many homerooms its
                    // students come from — take the union of its expected and
                    // missing dates so the teacher is not counted once per homeroom.
                    $k = $row['record_id'].'|'.$id;
                    $sharedByClass[$k] ??= [
                        'teacher_id' => $id, 'subject' => $row['subject_name'], 'class_label' => $row['class_label'],
                        'expected' => [], 'missing' => [], 'pending' => [], 'homerooms' => [],
                    ];
                    $sharedByClass[$k]['homerooms'][] = "Grade {$section->levelid} - {$section->sectionname}";
                    foreach ($matrix['cells'][$row['key']] ?? [] as $date => $state) {
                        if ($state === 'waived') {
                            continue;   // waivers are per homeroom; they never spread to the class's other homerooms
                        }
                        $sharedByClass[$k]['expected'][$date] = true;
                        if ($state === 'missing') {
                            $sharedByClass[$k]['missing'][$date] = true;
                        } elseif ($state === 'pending') {
                            $sharedByClass[$k]['pending'][$date] = true;
                        }
                    }
                    continue;
                }

                $teachers[$id]['expected'] += $row['expected'];
                $teachers[$id]['logged'] += $row['logged'];
                $teachers[$id]['missing'] += $row['missing'];
                if ($row['missing'] > 0) {
                    $teachers[$id]['classes'][] = [
                        'section_id' => $section->id, 'section' => "Grade {$section->levelid} - {$section->sectionname}",
                        'subject' => $row['subject_name'], 'missing' => $row['missing'],
                    ];
                }
            }
        }

        foreach ($sharedByClass as $c) {
            $id = $c['teacher_id'];
            $missing = count($c['missing']);
            $teachers[$id]['expected'] += count($c['expected']);
            $teachers[$id]['missing'] += $missing;
            $teachers[$id]['logged'] += count($c['expected']) - $missing - count($c['pending']);
            if ($missing > 0) {
                $homerooms = array_values(array_unique($c['homerooms']));
                $teachers[$id]['classes'][] = [
                    'section_id' => null,
                    'section'    => $c['class_label'].' · shared by '.count($homerooms).' homeroom'.(count($homerooms) === 1 ? '' : 's').' ('.implode(', ', $homerooms).')',
                    'subject'    => $c['subject'], 'missing' => $missing,
                ];
            }
        }

        $teacherRows = collect($teachers)
            ->map(function ($t) {
                $judged = $t['logged'] + $t['missing'];
                $t['rate'] = $judged > 0 ? (int) round($t['logged'] / $judged * 100) : null;

                return $t;
            })
            ->filter(fn ($t) => $t['missing'] > 0)
            ->sortByDesc('missing')->values()->all();

        usort($sectionRows, fn ($a, $b) => $b['missing'] <=> $a['missing'] ?: $a['level'] <=> $b['level'] ?: strcmp($a['name'], $b['name']));

        return ['sections' => $sectionRows, 'teachers' => $teacherRows];
    }

    // ── Reminders ──────────────────────────────────────────────────────────────

    /**
     * Nudge one subject teacher about the days they haven't logged. With a
     * section, only that section; without, every section the sender can
     * monitor where the teacher has missing days. One reminder per teacher
     * per section per day.
     *
     * @return array{sent_sections:int, skipped_sections:int}
     */
    public function remind(User $sender, SchoolYear $sy, AcademicTerm $term, int $teacherId, ?Section $onlySection, int $quarter): array
    {
        $teacher = User::findOrFail($teacherId);
        $sections = $onlySection ? collect([$onlySection]) : $this->roster->accessibleSections($sender, $term->id, $sy->id);

        $lines = [];
        $sharedDates = []; // record_id => ['label' => ..., 'dates' => union]
        $toLog = [];
        $skipped = 0;

        foreach ($sections as $section) {
            $matrix = $this->matrix($section, $sy, $quarter);
            $missing = $matrix['teacherMissing'][$teacher->id] ?? null;
            if (! $missing) {
                continue;
            }

            $already = AttendanceReminder::where('section_id', $section->id)
                ->where('teacher_id', $teacher->id)
                ->where('sent_at', '>=', now()->startOfDay())
                ->exists();
            if ($already) {
                $skipped++;
                continue;
            }

            $parts = [];
            $logged = [];
            foreach ($missing as $entry) {
                $dates = $entry['dates'];
                sort($dates);
                $logged[] = ['subject' => $entry['label'], 'dates' => $dates];

                if ($entry['record_id']) {
                    // One line per shared class however many homerooms asked.
                    $sharedDates[$entry['record_id']]['label'] = $entry['label'];
                    $sharedDates[$entry['record_id']]['dates'] = array_values(array_unique(array_merge($sharedDates[$entry['record_id']]['dates'] ?? [], $dates)));
                    continue;
                }
                $parts[] = $entry['label'].' ('.$this->describeDates($dates).')';
            }
            if ($parts) {
                $lines[] = "Grade {$section->levelid} - {$section->sectionname}: ".implode('; ', $parts);
            }
            $toLog[$section->id] = $logged;
        }

        foreach ($sharedDates as $shared) {
            sort($shared['dates']);
            $lines[] = $shared['label'].': '.$this->describeDates($shared['dates']);
        }

        abort_if(
            $toLog === [] && $skipped > 0,
            422,
            "{$teacher->name} was already reminded today for this section.",
        );
        abort_if($toLog === [], 422, "{$teacher->name} has no missing class attendance in this period.");

        $this->notifier->deliver(
            $teacher,
            'Class Attendance Reminder',
            'Not yet logged — '.$sender->name,
            "{$sender->name} noticed class attendance that has not been logged yet. Please update it in your Class Record.",
            $lines,
            route('class-records.page.index'),
            'Open Class Record',
        );

        foreach ($toLog as $sectionId => $subjects) {
            AttendanceReminder::create([
                'section_id' => $sectionId, 'teacher_id' => $teacher->id, 'sent_by' => $sender->id,
                'source' => 'manual', 'channels' => 'bell,push,email',
                'subjects' => $subjects, 'sent_at' => now(),
            ]);
        }

        return ['sent_sections' => count($toLog), 'skipped_sections' => $skipped];
    }

    /** "Oct 6, Oct 7 and 3 more" — keeps the push body short. */
    private function describeDates(array $dates): string
    {
        $shown = array_map(fn ($d) => Carbon::parse($d)->format('M j'), array_slice($dates, 0, 4));
        $extra = count($dates) - count($shown);

        return implode(', ', $shown).($extra > 0 ? " and {$extra} more" : '');
    }
}
