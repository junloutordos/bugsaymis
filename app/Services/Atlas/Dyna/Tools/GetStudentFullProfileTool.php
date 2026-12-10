<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\AMS\ActivityStudentAttendance;
use App\Models\CID\CompetitionParticipant;
use App\Models\Consultation;
use App\Models\Discipline\DisciplineCase;
use App\Models\GuidanceConsultation;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Registrar\StudentAcademicStanding;
use App\Models\Registrar\StudentEnrollment;
use App\Models\ResidenceHall\RhIntern;
use App\Models\StudentAttendance\StudentAttendanceLog;
use App\Models\User;
use App\Services\Registrar\StudentTranscriptService;
use App\Services\StudentSectionResolver;

class GetStudentFullProfileTool implements DynaTool
{
    public function __construct(private readonly StudentTranscriptService $transcripts) {}

    public function name(): string { return 'get_student_full_profile'; }

    public function description(): string
    {
        return 'Returns a comprehensive profile for one student: personal/contact details (birthday, sex, '
             . 'blood type, contact number, address, LRN), academic record/GWA, homeroom and gate '
             . 'attendance, library activity, competitions, full enrollment history, '
             . 'current section, guardian contact, activity (AMS) participation, and residence hall/dormer assignment — each '
             . 'section only included if the requesting user has access to it. Use for open-ended "tell me '
             . 'about student X" questions (including birthdate, contact number, address, or other personal '
             . 'details); use get_student_info instead for a quick single-fact lookup. Health, guidance and discipline '
             . 'records are normally not available here: when the result says they are withheld, tell the user to open that module.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['identifier'],
            'properties' => [
                'identifier' => ['type' => 'string', 'description' => 'Student name or system ID.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        if (! app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'students.enrollment.view')) {
            throw new \RuntimeException('This account does not have student enrollment access.');
        }

        $found = app(\App\Services\Atlas\Dyna\StudentFinder::class)->find((string) $input['identifier']);
        if ($found['status'] === 'ambiguous') {
            return ['clarify' => 'More than one student matches. Ask which one is meant.', 'candidates' => $found['candidates']];
        }
        if ($found['status'] === 'none') {
            return ['note' => "No student found matching \"{$input['identifier']}\"."];
        }
        $student = $found['student'];

        $currentSchoolYearId = \App\Models\FacultyLoading\SchoolYear::where('is_current', true)->value('id');

        $profile = [
            'enrollment_history' => StudentEnrollment::where('student_id', $student->id)->orderByDesc('school_year_id')->get()
                ->map(fn (StudentEnrollment $e) => ['school_year_id' => $e->school_year_id, 'grade_level' => $e->grade_level, 'status' => $e->status])->values()->toArray(),
            'personal_info' => ['name' => trim("{$student->firstname} {$student->middlename} {$student->lastname}")],
        ];

        // Birthdate/address/contact/LRN are direct identifiers for a minor — reuse
        // students.records.export (already trusted with the same PII via COE/Good
        // Moral/Clearance PDFs) rather than gating on the base students.enrollment.view
        // required just to run this tool at all.
        if (app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'students.records.export')) {
            $profile['personal_info'] += [
                'birthday' => $student->birthday,
                'sex' => $student->sex,
                'blood_type' => $student->bloodtype,
                'contact_no' => $student->contactno1,
                'lrn' => $student->lrn,
                'dormer' => $student->dormer,
                'address' => implode(', ', array_filter([$student->houseno, $student->barangay, $student->municipal, $student->province])),
            ];
        }

        $section = (new StudentSectionResolver())->latestForStudent($student->id);
        if ($section) {
            $profile['current_section'] = ['grade_level' => $section->levelid, 'section_id' => $section->sectionid];
        }

        $guardians = \DB::table('student_parent_contact')
            ->join('parent_contacts', 'parent_contacts.id', '=', 'student_parent_contact.parent_contact_id')
            ->where('student_parent_contact.student_id', $student->id)
            ->get(['parent_contacts.name', 'parent_contacts.email', 'parent_contacts.mobile_phone', 'student_parent_contact.relationship']);
        if ($guardians->isNotEmpty()) {
            $profile['guardian_contact'] = $guardians->toArray();
        }

        if ($currentSchoolYearId && app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'class-records.view')) {
            $profile['academic_record'] = $this->transcripts->getTranscript($student->id, $currentSchoolYearId);

            $standing = StudentAcademicStanding::where('student_id', $student->id)->where('school_year_id', $currentSchoolYearId)->first();
            if ($standing) {
                $profile['gwa'] = $standing->gwa;
            }
        }

        if (app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'homeroom-attendance.admin')) {
            $profile['attendance_homeroom'] = AttendanceRecord::with('attendanceDate')->where('student_id', $student->id)
                ->latest('id')->limit(10)->get()
                ->map(fn (AttendanceRecord $r) => ['date' => $r->attendanceDate?->date?->format('Y-m-d'), 'status' => $r->status])->values()->toArray();
        }

        if (app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'students.attendance.view')) {
            $profile['attendance_gate'] = StudentAttendanceLog::where('student_id', $student->id)
                ->latest('scan_time')->limit(10)->get(['scan_time', 'type', 'gate_location'])->toArray();
        }

        $sensitive = app(\App\Services\Atlas\Dyna\DynaSensitiveRecords::class);
        $withheld = [];
        // True only when the user may read the section AND it may be given to the model.
        $include = function (string $permission, string $module) use ($user, $sensitive, &$withheld): bool {
            if (! app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, $permission)) {
                return false;
            }
            if (! $sensitive->shared()) {
                $withheld[] = $module;

                return false;
            }

            return true;
        };

        if ($include('discipline.view', 'discipline')) {
            $profile['discipline'] = DisciplineCase::where('student_id', $student->id)
                ->get(['case_no', 'status', 'threat_level', 'nature_of_offense'])->toArray();
        }

        // borrower_type stores the literal lowercase string 'student' (confirmed via
        // LibraryBorrowingsController), not a class-name morph map.
        $profile['library'] = \App\Models\Borrowing::where('borrower_type', 'student')->where('borrower_id', $student->id)
            ->get(['status', 'due_date'])->toArray();

        if (app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'cid.competitions.manage')) {
            $profile['competitions'] = CompetitionParticipant::with('competition')->where('student_id', $student->id)
                ->get()->map(fn (CompetitionParticipant $c) => ['competition' => $c->competition?->name, 'role' => $c->role, 'award' => $c->award])->values()->toArray();
        }

        if ($include('health.manage', 'health')) {
            $profile['health_records'] = Consultation::where('student_id', $student->id)
                ->latest('id')->limit(10)
                ->get(['reason', 'status', 'scheduled_at', 'date_attended', 'notes'])->toArray();
        }

        if ($include('guidance.view', 'guidance')) {
            // requestor_id is a legacy ambiguous FK (can point to students or users) — matches
            // the same students-table-first resolution GuidanceConsultationController uses.
            $profile['guidance_records'] = GuidanceConsultation::where('requestor_id', $student->id)
                ->latest('id')->limit(10)
                ->get(['concern', 'status', 'consultation_type', 'date_time_preferred', 'intervention'])->toArray();
        }

        if ($user->hasAnyPermission(['activities.manage', 'activities.view_all', 'activities.monitor', 'activities.evaluation_committee'])) {
            $profile['ams_participation'] = ActivityStudentAttendance::with('activity')->where('participant_id', $student->id)
                ->latest('id')->limit(10)->get()
                ->map(fn (ActivityStudentAttendance $a) => ['activity_title' => $a->activity?->title, 'attended' => $a->attended, 'hours_attended' => $a->hours_attended])
                ->values()->toArray();
        }

        if ($user->hasAnyPermission(['rh.interns.view', 'rh.interns.manage'])) {
            $intern = RhIntern::with('room')->where('student_id', $student->id)->latest('id')->first();
            if ($intern) {
                $profile['residence_hall'] = [
                    'residence_hall' => $intern->room?->residence_hall,
                    'room_number' => $intern->room?->room_number,
                    'bed_number' => $intern->bed_number,
                    'status' => $intern->status,
                    'check_in_date' => $intern->check_in_date?->format('Y-m-d'),
                    'check_out_date' => $intern->check_out_date?->format('Y-m-d'),
                ];
            }
        }

        if ($withheld !== []) {
            $profile['withheld'] = $sensitive->notice($withheld);
        }

        return $profile;
    }
}
