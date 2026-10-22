<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AttendanceReminder;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\PersonNameFormatter;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Dataset behind the Subject Teacher Attendance Compliance report (PDF/Excel):
 * per section, how each subject teacher did over a quarter or date range,
 * what is still missing, what was waived, and which reminders went out.
 */
class ComplianceReportService
{
    public function __construct(
        private SubjectComplianceService $compliance,
        private QuarterService $quarters,
        private AdvisoryScheduleScopeService $advisoryScope,
        private PersonNameFormatter $names,
    ) {
    }

    /**
     * @param  Collection<int, Section>  $sections
     * @param  array{0:string,1:string}|null  $range
     */
    public function build(User $by, SchoolYear $sy, AcademicTerm $term, Collection $sections, int $quarter, ?array $range = null): array
    {
        $advisers = $this->advisoryScope->sectionAdviserUserIdsBySection($term->id, $sections->pluck('id'));
        $adviserUsers = User::whereIn('id', $advisers->values())->get()->keyBy('id');

        $out = [];
        foreach ($sections as $section) {
            $m = $this->compliance->matrix($section, $sy, $quarter, $range);
            $dates = $m['dates'];

            $subjects = collect($m['subjects'])->map(fn ($r) => [
                'subject'  => $r['subject_name'].(isset($r['shared']) ? ' ('.$r['class_label'].')' : ''),
                'teacher'  => $r['teacher_name'],
                'expected' => $r['expected'], 'logged' => $r['logged'], 'missing' => $r['missing'],
                'pending'  => $r['pending'], 'waived' => $r['waived'], 'rate' => $r['rate'],
            ])->sortBy([['missing', 'desc'], ['subject', 'asc']])->values()->all();

            $missingByTeacher = [];
            foreach ($m['teacherMissing'] as $teacherId => $entries) {
                $name = collect($m['subjects'])->firstWhere('teacher_id', $teacherId)['teacher_name'] ?? "Teacher #{$teacherId}";
                foreach ($entries as $e) {
                    $d = $e['dates'];
                    sort($d);
                    $missingByTeacher[$name][] = ['subject' => $e['label'], 'dates' => $d];
                }
            }
            ksort($missingByTeacher);

            $adviser = $adviserUsers->get($advisers->get($section->id));

            $reminders = [];
            if ($dates) {
                $reminders = AttendanceReminder::where('section_id', $section->id)
                    ->whereBetween('sent_at', [Carbon::parse(reset($dates))->startOfDay(), Carbon::parse(end($dates))->endOfDay()->addDays(2)])
                    ->with(['teacher:id,name', 'sender:id,name'])->orderBy('sent_at')->get()
                    ->map(fn ($r) => [
                        'when' => $r->sent_at->format('M j, Y g:i A'), 'teacher' => $r->teacher?->name,
                        'by' => $r->sent_by ? $r->sender?->name : 'Automatic',
                        'kind' => $r->source === 'escalation' ? 'Escalation' : ($r->source === 'auto' ? 'Daily' : 'Manual'),
                    ])->all();
            }

            $out[] = [
                'section_id'  => $section->id,
                'name'        => "Grade {$section->levelid} - {$section->sectionname}",
                'adviser'     => $adviser ? $this->names->formal($adviser) : null,
                'from'        => $dates ? reset($dates) : null,
                'to'          => $dates ? end($dates) : null,
                'school_days' => count($dates),
                'summary'     => $m['summary'],
                'none_logged_days' => $m['noneLoggedDays'],
                'subjects'    => $subjects,
                'missing'     => $missingByTeacher,
                'waivers'     => $m['waivers'],
                'reminders'   => $reminders,
            ];
        }

        return [
            'school_year'  => $sy->name,
            'quarter'      => $quarter,
            'quarter_label' => $range ? 'Custom range' : $this->quarters->label($quarter),
            'generated_by' => $by->name,
            'generated_at' => now()->format('F j, Y g:i A'),
            'sections'     => $out,
        ];
    }
}
