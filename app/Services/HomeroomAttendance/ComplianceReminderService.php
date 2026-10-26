<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AttendanceReminder;
use App\Models\HomeroomAttendance\AttendanceSetting;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\SchoolCalendarService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * The 5 PM job behind "Subject Attendance Monitor": one consolidated reminder
 * per subject teacher across every homeroom, plus an escalation digest to the
 * adviser and coordinator when a class has been skipped for several meetings
 * in a row. Manual reminders sent earlier the same day are respected.
 */
class ComplianceReminderService
{
    /** Don't re-escalate the same teacher/section more often than this many days. */
    private const ESCALATION_COOLDOWN_DAYS = 3;

    /** Most teacher lines one escalation digest lists. */
    private const DIGEST_LIMIT = 12;

    public function __construct(
        private SubjectComplianceService $compliance,
        private ComplianceNotifier $notifier,
        private QuarterService $quarters,
        private SchoolCalendarService $calendar,
        private AdvisoryScheduleScopeService $advisoryScope,
    ) {
    }

    /**
     * @return array{skipped:?string, teachers:array<int,array<string,mixed>>, escalations:array<int,array<string,mixed>>}
     */
    public function run(SchoolYear $sy, AcademicTerm $term, bool $dry = false, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $result = ['skipped' => null, 'teachers' => [], 'escalations' => []];

        $settings = AttendanceSetting::complianceReminders();
        if (! $settings['enabled']) {
            return ['skipped' => 'Automatic reminders are turned off in Settings.'] + $result;
        }
        if ($now->isWeekend() || ! $this->calendar->isSchoolDay($now->toDateString())) {
            return ['skipped' => 'Not a school day.'] + $result;
        }

        $ranges = $this->quarters->ranges($sy->id);
        $quarter = $this->quarters->bucket($ranges, $now->toDateString());
        if ($quarter === QuarterService::UNASSIGNED && $ranges->isNotEmpty()) {
            return ['skipped' => 'Today is outside every configured quarter.'] + $result;
        }

        $sections = Section::where('school_year_id', $sy->id)->where('is_active', true)
            ->where('sectionname', 'not like', 'SCI-%')->where('sectionname', 'not like', 'ELEC-%')
            ->orderBy('levelid')->orderBy('sectionname')->get(['id', 'sectionname', 'levelid']);

        $perTeacher = [];   // teacher_id => ['lines'=>[], 'toLog'=>[sectionId=>subjects], 'shared'=>[], 'dates'=>[]]
        $escalate = [];     // sectionId => [ [teacher, subject, streak, dates] ]

        foreach ($sections as $section) {
            $matrix = $this->compliance->matrix($section, $sy, $quarter);

            foreach ($matrix['teacherMissing'] as $teacherId => $entries) {
                $alreadyToday = AttendanceReminder::where('section_id', $section->id)
                    ->where('teacher_id', $teacherId)
                    ->where('sent_at', '>=', $now->startOfDay())->exists();

                $bucket = &$perTeacher[$teacherId];
                $bucket ??= ['lines' => [], 'toLog' => [], 'shared' => [], 'missing' => []];

                if (! $alreadyToday) {
                    $parts = [];
                    $logged = [];
                    foreach ($entries as $entry) {
                        $dates = $entry['dates'];
                        sort($dates);
                        $logged[] = ['subject' => $entry['label'], 'dates' => $dates];
                        foreach ($dates as $d) {
                            $bucket['missing'][($entry['record_id'] ?? $section->id.'-'.$entry['label']).'|'.$d] = true;
                        }
                        if ($entry['record_id']) {
                            $bucket['shared'][$entry['record_id']]['label'] = $entry['label'];
                            $bucket['shared'][$entry['record_id']]['dates'] = array_values(array_unique(array_merge($bucket['shared'][$entry['record_id']]['dates'] ?? [], $dates)));
                            continue;
                        }
                        $parts[] = $entry['label'].' ('.$this->describeDates($dates).')';
                    }
                    if ($parts) {
                        $bucket['lines'][] = "Grade {$section->levelid} - {$section->sectionname}: ".implode('; ', $parts);
                    }
                    $bucket['toLog'][$section->id] = $logged;
                }
                unset($bucket);
            }

            foreach ($this->streaks($matrix) as $s) {
                if ($s['streak'] >= $settings['escalation_days']) {
                    $escalate[$section->id][] = $s;
                }
            }
        }

        // ── Teacher reminders ──────────────────────────────────────────────────
        foreach ($perTeacher as $teacherId => $b) {
            if ($b['toLog'] === [] || count($b['missing']) < $settings['min_missing']) {
                continue;
            }
            $teacher = User::find($teacherId);
            if (! $teacher || $teacher->status === 'inactive') {
                continue;
            }

            $lines = $b['lines'];
            foreach ($b['shared'] as $shared) {
                sort($shared['dates']);
                $lines[] = $shared['label'].': '.$this->describeDates($shared['dates']);
            }

            $result['teachers'][] = ['teacher' => $teacher->name, 'missing' => count($b['missing']), 'sections' => count($b['toLog']), 'lines' => $lines];
            if ($dry) {
                continue;
            }

            $this->notifier->deliver(
                $teacher,
                'Class Attendance Reminder',
                'Not yet logged — daily reminder',
                'This is your daily reminder: some class attendance is still not logged in your Class Record. Please update it so the Homeroom Adviser’s records stay complete.',
                $lines,
                route('class-records.page.index'),
                'Open Class Record',
            );
            foreach ($b['toLog'] as $sectionId => $subjects) {
                AttendanceReminder::create([
                    'section_id' => $sectionId, 'teacher_id' => $teacher->id, 'sent_by' => null,
                    'source' => 'auto', 'channels' => 'bell,push,email', 'subjects' => $subjects, 'sent_at' => $now,
                ]);
            }
        }

        // ── Escalation digests ─────────────────────────────────────────────────
        $result['escalations'] = $this->escalate($escalate, $sections->keyBy('id'), $term, $now, $dry);

        return $result;
    }

    /**
     * Trailing run of missed meetings per subject (waived and pending meetings
     * are neutral).
     *
     * @return array<int, array{teacher_id:int, teacher:string, subject:string, streak:int, dates:array<int,string>}>
     */
    public function streaks(array $matrix): array
    {
        $out = [];
        foreach ($matrix['subjects'] as $row) {
            $cells = $matrix['cells'][$row['key']] ?? [];
            ksort($cells);
            $run = [];
            foreach ($cells as $date => $state) {
                if ($state === 'missing') {
                    $run[] = $date;
                } elseif ($state === 'logged') {
                    $run = [];
                }
            }
            if ($run) {
                $out[] = [
                    'teacher_id' => $row['teacher_id'], 'teacher' => $row['teacher_name'],
                    'subject' => $row['subject_name'].(isset($row['shared']) ? ' ('.$row['class_label'].')' : ''),
                    'streak' => count($run), 'dates' => $run,
                ];
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function escalate(array $bySection, $sections, AcademicTerm $term, CarbonImmutable $now, bool $dry): array
    {
        if ($bySection === []) {
            return [];
        }

        $sectionIds = array_keys($bySection);
        $advisers = $this->advisoryScope->sectionAdviserUserIdsBySection($term->id, $sectionIds);
        $coordinators = $this->advisoryScope->coordinatorUserIdsBySection($term->id, $sectionIds);

        $digests = []; // recipient user id => lines
        $log = [];     // [sectionId, teacherId, subjects]
        $report = [];

        foreach ($bySection as $sectionId => $items) {
            $section = $sections[$sectionId];
            $recipients = array_values(array_unique(array_filter([$advisers[$sectionId] ?? null, $coordinators[$sectionId] ?? null])));

            foreach (collect($items)->groupBy('teacher_id') as $teacherId => $teacherItems) {
                $recent = AttendanceReminder::where('section_id', $sectionId)->where('teacher_id', $teacherId)
                    ->where('source', 'escalation')->where('sent_at', '>=', $now->subDays(self::ESCALATION_COOLDOWN_DAYS))->exists();
                if ($recent || $recipients === []) {
                    continue;
                }

                $parts = $teacherItems->map(fn ($i) => "{$i['subject']} — {$i['streak']} meetings in a row")->implode('; ');
                $line = "Grade {$section->levelid} - {$section->sectionname}: {$teacherItems->first()['teacher']} · {$parts}";
                $worst = (int) $teacherItems->max('streak');
                foreach ($recipients as $uid) {
                    $digests[$uid][] = [$worst, $line];
                }
                $log[] = [$sectionId, $teacherId, $teacherItems->map(fn ($i) => ['subject' => $i['subject'], 'dates' => $i['dates']])->values()->all()];
                $report[] = ['section' => "Grade {$section->levelid} - {$section->sectionname}", 'teacher' => $teacherItems->first()['teacher'], 'line' => $line, 'recipients' => $recipients];
            }
        }

        if (! $dry) {
            foreach ($digests as $uid => $entries) {
                // Longest streaks first; a coordinator can cover dozens of sections, so cap the digest.
                usort($entries, fn ($a, $b) => $b[0] <=> $a[0]);
                $lines = array_column(array_slice($entries, 0, self::DIGEST_LIMIT), 1);
                if (count($entries) > self::DIGEST_LIMIT) {
                    $lines[] = 'And '.(count($entries) - self::DIGEST_LIMIT).' more — open the Attendance Monitor for the full list.';
                }
                if ($user = User::find($uid)) {
                    $this->notifier->deliver(
                        $user,
                        'Subject Attendance Alert',
                        'Needs your attention',
                        'Some subject teachers have not logged class attendance for several meetings in a row.',
                        $lines,
                        route('homeroom-attendance.monitor'),
                        'Open Attendance Monitor',
                    );
                }
            }
            foreach ($log as [$sectionId, $teacherId, $subjects]) {
                AttendanceReminder::create([
                    'section_id' => $sectionId, 'teacher_id' => $teacherId, 'sent_by' => null,
                    'source' => 'escalation', 'channels' => 'bell,push,email', 'subjects' => $subjects, 'sent_at' => $now,
                ]);
            }
        }

        return $report;
    }

    private function describeDates(array $dates): string
    {
        $shown = array_map(fn ($d) => Carbon::parse($d)->format('M j'), array_slice($dates, 0, 4));
        $extra = count($dates) - count($shown);

        return implode(', ', $shown).($extra > 0 ? " and {$extra} more" : '');
    }
}
