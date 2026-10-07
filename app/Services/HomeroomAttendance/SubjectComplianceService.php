<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AttendanceReminder;
use App\Models\User;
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
 * Known limit: only subjects scheduled against the homeroom section itself
 * are covered; Science Core/Elective classes run under their own synthetic
 * sections and are not part of this section's expected list.
 */
class SubjectComplianceService
{
    public function __construct(
        private QuarterService $quarters,
        private SchoolCalendarService $calendar,
        private RosterService $roster,
    ) {
    }

    // ── Matrix for one section ─────────────────────────────────────────────────

    public function matrix(Section $section, SchoolYear $sy, int $quarter): array
    {
        $today = CarbonImmutable::today()->toDateString();
        $dates = $this->schoolDays($section, $sy, $quarter, $today);

        $subjects = $this->expectedSubjects($section, $sy);
        $logged = $this->loggedSet($section, $sy, $dates);

        $cells = [];
        $byDate = [];
        $rows = [];
        $teacherSubjectMissing = [];

        foreach ($subjects as $key => $subject) {
            $row = $subject + ['expected' => 0, 'logged' => 0, 'missing' => 0, 'pending' => 0];

            foreach ($dates as $date) {
                if (! in_array(CarbonImmutable::parse($date)->format('l'), $subject['weekdays'], true)) {
                    continue;
                }

                $isLogged = isset($logged[$date.'|'.$subject['subject_id']]);
                $state = $isLogged ? 'logged' : ($date < $today ? 'missing' : 'pending');

                $cells[$key][$date] = $state;
                $row['expected']++;
                $row[$state]++;

                $byDate[$date] ??= ['expected' => 0, 'logged' => 0, 'pending' => 0, 'missing' => []];
                $byDate[$date]['expected']++;
                if ($state === 'logged') {
                    $byDate[$date]['logged']++;
                } elseif ($state === 'pending') {
                    $byDate[$date]['pending']++;
                } else {
                    $byDate[$date]['missing'][] = [
                        'subject' => $subject['subject_name'], 'teacher' => $subject['teacher_name'], 'teacher_id' => $subject['teacher_id'],
                    ];
                    $teacherSubjectMissing[$subject['teacher_id']][$subject['subject_name']][] = $date;
                }
            }

            $row['rate'] = ($row['logged'] + $row['missing']) > 0
                ? (int) round($row['logged'] / ($row['logged'] + $row['missing']) * 100)
                : null;
            $rows[] = $row + ['key' => $key];
        }

        $summary = [
            'expected' => array_sum(array_column($rows, 'expected')),
            'logged'   => array_sum(array_column($rows, 'logged')),
            'missing'  => array_sum(array_column($rows, 'missing')),
            'pending'  => array_sum(array_column($rows, 'pending')),
        ];
        $summary['rate'] = ($summary['logged'] + $summary['missing']) > 0
            ? (int) round($summary['logged'] / ($summary['logged'] + $summary['missing']) * 100)
            : null;

        return [
            'quarter'        => $quarter,
            'dates'          => $dates,
            'subjects'       => $rows,
            'cells'          => $cells,
            'byDate'         => $byDate,
            'summary'        => $summary,
            // School days where a class met and NO teacher logged anything — the
            // gap that never shows up as a column on the Daily grid.
            'noneLoggedDays' => collect($byDate)
                ->filter(fn ($d, $date) => $date < $today && $d['logged'] === 0 && $d['expected'] > 0)
                ->keys()->values()->all(),
            'teacherMissing' => $teacherSubjectMissing,
            'lastReminded'   => $this->lastReminded($section->id),
        ];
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
            ];
            if (! in_array($s->day_of_week, $out[$key]['weekdays'], true)) {
                $out[$key]['weekdays'][] = $s->day_of_week;
            }
        }

        uasort($out, fn ($a, $b) => strcmp($a['subject_name'], $b['subject_name']));

        return $out;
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
            ];

            foreach ($matrix['subjects'] as $row) {
                $id = $row['teacher_id'];
                $teachers[$id] ??= [
                    'teacher_id' => $id, 'teacher_name' => $row['teacher_name'],
                    'expected' => 0, 'logged' => 0, 'missing' => 0, 'classes' => [], 'last_reminded' => null,
                ];
                $teachers[$id]['expected'] += $row['expected'];
                $teachers[$id]['logged'] += $row['logged'];
                $teachers[$id]['missing'] += $row['missing'];
                if ($row['missing'] > 0) {
                    $teachers[$id]['classes'][] = [
                        'section_id' => $section->id, 'section' => "Grade {$section->levelid} - {$section->sectionname}",
                        'subject' => $row['subject_name'], 'missing' => $row['missing'],
                    ];
                }
                $reminded = $matrix['lastReminded'][$id] ?? null;
                if ($reminded && ($teachers[$id]['last_reminded'] === null || $reminded > $teachers[$id]['last_reminded'])) {
                    $teachers[$id]['last_reminded'] = $reminded;
                }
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
            foreach ($missing as $subject => $dates) {
                sort($dates);
                $parts[] = $subject.' ('.$this->describeDates($dates).')';
                $logged[] = ['subject' => $subject, 'dates' => $dates];
            }
            $lines[] = "Grade {$section->levelid} - {$section->sectionname}: ".implode('; ', $parts);
            $toLog[$section->id] = $logged;
        }

        abort_if(
            $toLog === [] && $skipped > 0,
            422,
            "{$teacher->name} was already reminded today for this section.",
        );
        abort_if($toLog === [], 422, "{$teacher->name} has no missing class attendance in this period.");

        NotificationService::notifyUser(
            $teacher,
            'Class Attendance Reminder',
            'Class Record Attendance',
            'Not yet logged — '.$sender->name,
            route('class-records.index'),
            mb_strimwidth(implode(' | ', $lines), 0, 480, '…'),
        );

        foreach ($toLog as $sectionId => $subjects) {
            AttendanceReminder::create([
                'section_id' => $sectionId, 'teacher_id' => $teacher->id, 'sent_by' => $sender->id,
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
