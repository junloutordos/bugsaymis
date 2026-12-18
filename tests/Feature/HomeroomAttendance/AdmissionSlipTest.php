<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdmissionSlipTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;

    private AcademicTerm $term;

    private GradingOption $option;

    private Section $section;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->section = Section::create([
            'levelid' => 8, 'sectionname' => 'Section-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    private function makeSubject(string $name = 'Subject 1'): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => $name,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function makeClassRecord(User $teacher, string $subjectName = 'Subject 1'): ClassRecord
    {
        $subject = $this->makeSubject($subjectName);

        return ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $this->section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$this->section->levelid} {$this->section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);
    }

    private function makeStudent(): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ]);

        return Student::find($id);
    }

    /**
     * Enrolls the student in the section (once per student per section/year
     * — StudentEnrollment has a unique constraint on student+school_year)
     * and adds them to this one class record's quarter roster. A student
     * with multiple subjects needs one StudentEnrollment total but one
     * ClassRecordStudent row per subject's quarter — use addToRoster() for
     * the second and later quarters.
     */
    private function enroll(Student $student, ClassRecordQuarter $quarter): ClassRecordStudent
    {
        StudentEnrollment::firstOrCreate(
            ['student_id' => $student->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id],
            ['status' => 'enrolled', 'grade_level' => $this->section->levelid, 'enrollment_date' => '2025-08-01'],
        );

        return $this->addToRoster($student, $quarter);
    }

    private function addToRoster(Student $student, ClassRecordQuarter $quarter): ClassRecordStudent
    {
        return ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
            'family_name' => $student->lastname, 'given_name' => $student->firstname,
            'sequence_number' => 1, 'is_active' => true,
        ]);
    }

    private function quarterFor(ClassRecord $record): ClassRecordQuarter
    {
        return ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
    }

    private function makeHomeroomRecord(Student $student, string $date, string $status, ?User $adviser = null): AttendanceRecord
    {
        $adviser ??= User::factory()->create();

        $attendanceDate = AttendanceDate::firstOrCreate(
            ['section_id' => $this->section->id, 'date' => $date],
            ['school_year_id' => $this->sy->id, 'taken_by' => $adviser->id],
        );

        return AttendanceRecord::create([
            'homeroom_attendance_date_id' => $attendanceDate->id,
            'student_id' => $student->id,
            'status' => $status,
        ]);
    }

    private function assignAdviser(User $user, Section $section): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(
            ['code' => 'HR_ADV'],
            ['name' => 'HR_ADV', 'is_active' => true],
        );
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section->id,
            'code' => 'HRA-'.uniqid(), 'name' => 'HR Adviser', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section->id, 'load_units' => 3,
            'description' => 'HR Adviser', 'designation_id' => $designation->id,
        ]);
    }

    // ── Task 1/2 coverage ────────────────────────────────────────────────────

    public function test_new_form_fields_exist_on_class_admission_slips(): void
    {
        $this->assertTrue(Schema::hasColumns('class_admission_slips', [
            'offense_count', 'inclusive_start_date', 'inclusive_end_date', 'attachment_type',
            'subjects_snapshot', 'adviser_id', 'notified_user_ids',
        ]));
    }

    public function test_admission_slip_exposes_offense_unit_and_attachment_type_labels(): void
    {
        $slip = AdmissionSlip::create([
            'student_id' => 1, 'section_id' => 1, 'infraction_date' => '2026-08-06',
            'infraction_type' => 'tardy', 'excused_status' => 'excused',
            'attachment_type' => 'medical_certificate',
            'issued_by' => User::factory()->create()->id, 'issued_at' => now(),
        ]);

        $this->assertSame('min/s', $slip->offense_unit_label);
        $this->assertSame('Medical Certificate', $slip->attachment_type_label);
    }

    public function test_admission_slip_notified_user_ids_cast_to_array(): void
    {
        $slip = AdmissionSlip::create([
            'student_id' => 1, 'section_id' => 1, 'infraction_date' => '2026-08-06',
            'infraction_type' => 'absence', 'excused_status' => 'unexcused',
            'notified_user_ids' => [5, 9],
            'issued_by' => User::factory()->create()->id, 'issued_at' => now(),
        ]);

        $slip->refresh();

        $this->assertSame([5, 9], $slip->notified_user_ids);
    }

    // ── Task 3 coverage ──────────────────────────────────────────────────────

    public function test_issue_whole_day_absence_captures_subjects_adviser_and_notified_ids(): void
    {
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $mathTeacher = User::factory()->create();
        $mathRecord = $this->makeClassRecord($mathTeacher, 'Math');
        $mathQuarter = $this->quarterFor($mathRecord);

        $scienceTeacher = User::factory()->create();
        $scienceRecord = $this->makeClassRecord($scienceTeacher, 'Science');
        $scienceQuarter = $this->quarterFor($scienceRecord);

        $registrar = User::factory()->create();
        $student = $this->makeStudent();
        $mathStudent = $this->enroll($student, $mathQuarter);
        $scienceStudent = $this->addToRoster($student, $scienceQuarter);

        $mathDate = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $mathQuarter->id, 'date' => '2026-08-10', 'sort_order' => 1]);
        $scienceDate = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $scienceQuarter->id, 'date' => '2026-08-10', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create(['class_record_attendance_date_id' => $mathDate->id, 'class_record_student_id' => $mathStudent->id, 'status' => 'absent', 'excused_status' => 'n_a']);
        ClassRecordAttendanceRecord::create(['class_record_attendance_date_id' => $scienceDate->id, 'class_record_student_id' => $scienceStudent->id, 'status' => 'absent', 'excused_status' => 'n_a']);
        $this->makeHomeroomRecord($student, '2026-08-10', 'absent', $adviser);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-10',
            'infraction_type' => 'absence',
            'excused_status' => 'excused',
            'offense_count' => 1,
        ], $registrar->id, $this->term->id);

        $subjectNames = collect($slip->subjects_snapshot)->pluck('subject_name')->sort()->values()->all();
        $this->assertSame(['Math', 'Science'], $subjectNames);
        $this->assertSame($adviser->id, $slip->adviser_id);
        $this->assertEqualsCanonicalizing(
            [$adviser->id, $mathTeacher->id, $scienceTeacher->id],
            $slip->notified_user_ids
        );
    }

    public function test_issue_cut_class_captures_only_the_asserting_teacher(): void
    {
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $registrar = User::factory()->create();
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-11', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-11',
            'infraction_type' => 'cut_class',
            'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $this->assertSame([['subject_name' => 'PE', 'teacher_id' => $teacher->id]], $slip->subjects_snapshot);
        $this->assertEqualsCanonicalizing([$adviser->id, $teacher->id], $slip->notified_user_ids);
    }

    public function test_issue_notifies_adviser_and_subject_teacher_in_app(): void
    {
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $registrar = User::factory()->create();
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-12', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-12',
            'infraction_type' => 'cut_class',
            'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $this->assertSame(1, DatabaseNotification::where('notifiable_id', $adviser->id)->count());
        $this->assertSame(1, DatabaseNotification::where('notifiable_id', $teacher->id)->count());
        $notification = DatabaseNotification::where('notifiable_id', $teacher->id)->first();
        $this->assertSame('Class Admission Slip', $notification->data['request_type']);
        $this->assertStringContainsString((string) $slip->id, $notification->data['reference_no']);
    }

    public function test_pending_includes_subjects_preview_for_whole_day_infraction(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'Filipino');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-13', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'tardy', 'excused_status' => 'n_a',
        ]);
        $this->makeHomeroomRecord($student, '2026-08-13', 'tardy');

        $pending = app(AdmissionSlipService::class)->pending($this->section->id);
        $item = $pending->firstWhere('student_id', $student->id);

        $this->assertNotNull($item);
        $this->assertSame(['Filipino'], $item['subjects']);
    }

    // ── Task 4 coverage ──────────────────────────────────────────────────────

    private function grantIssuePermission(User $user): void
    {
        $permission = \App\Models\Permission::firstOrCreate(
            ['name' => 'homeroom-attendance.admission-slip.issue'],
            ['module' => 'HomeroomAttendance', 'description' => 'Issue Class Admission Slips'],
        );
        $role = \App\Models\Role::create(['name' => 'Registrar_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);
    }

    public function test_store_persists_offense_count_inclusive_dates_and_attachment_type(): void
    {
        $registrar = User::factory()->create();
        $this->grantIssuePermission($registrar);
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-14', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $response = $this->actingAs($registrar)->post(route('homeroom-attendance.admission-slips.store'), [
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-14',
            'infraction_type' => 'cut_class',
            'excused_status' => 'unexcused',
            'unexcused_reason' => 'late_filing',
            'offense_count' => 1,
            'inclusive_start_date' => '2026-08-14',
            'inclusive_end_date' => '2026-08-14',
            'attachment_type' => 'parent_letter',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('class_admission_slips', [
            'student_id' => $student->id,
            'offense_count' => 1,
            'attachment_type' => 'parent_letter',
        ]);
    }

    public function test_notified_subject_teacher_can_view_print_route(): void
    {
        $registrar = User::factory()->create();
        $this->grantIssuePermission($registrar);
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-15', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-15', 'infraction_type' => 'cut_class', 'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $response = $this->actingAs($teacher)->get(route('homeroom-attendance.admission-slips.print', $slip));

        $response->assertOk();
    }

    public function test_unrelated_faculty_gets_403_on_print_and_document(): void
    {
        $registrar = User::factory()->create();
        $this->grantIssuePermission($registrar);
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-16', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-16', 'infraction_type' => 'cut_class', 'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $unrelatedFaculty = User::factory()->create();

        $this->actingAs($unrelatedFaculty)->get(route('homeroom-attendance.admission-slips.print', $slip))->assertForbidden();
        $this->actingAs($unrelatedFaculty)->get(route('homeroom-attendance.admission-slips.document', $slip))->assertForbidden();
    }

    // ── Task 5 coverage ──────────────────────────────────────────────────────

    public function test_admission_slip_pdf_view_renders_offense_subjects_attachment_and_signatories(): void
    {
        $adviser = User::factory()->create(['name' => 'Adviser Person']);
        $teacher = User::factory()->create(['name' => 'Teacher Person']);
        $registrar = User::factory()->create();

        $slip = AdmissionSlip::create([
            'student_id' => 1, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-20', 'infraction_type' => 'absence',
            'excused_status' => 'excused', 'offense_count' => 2,
            'inclusive_start_date' => '2026-08-18', 'inclusive_end_date' => '2026-08-19',
            'attachment_type' => 'medical_certificate', 'reason' => 'Fever',
            'subjects_snapshot' => [['subject_name' => 'Math', 'teacher_id' => $teacher->id]],
            'adviser_id' => $adviser->id,
            'issued_by' => $registrar->id, 'issued_at' => now(),
        ]);
        $slip->setRelation('student', (object) [
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '',
        ]);

        $html = app(\App\Services\HomeroomAttendance\AdmissionSlipPdfService::class)->renderHtml($slip);

        $this->assertStringContainsString('2 day/s', $html);
        $this->assertStringContainsString('Math', $html);
        $this->assertStringContainsString('Teacher Person', $html);
        $this->assertStringContainsString('Adviser Person', $html);
        $this->assertStringContainsString('Medical Certificate', $html);
    }

    private function renderSlip(array $attrs = [], ?User $issuer = null, array $subjects = []): string
    {
        $slip = AdmissionSlip::create($attrs + [
            'student_id' => 1, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-20', 'infraction_type' => 'absence',
            'excused_status' => 'excused', 'offense_count' => 2,
            'subjects_snapshot' => $subjects,
            'issued_by' => ($issuer ?? User::factory()->create())->id, 'issued_at' => now(),
        ]);
        $slip->setRelation('student', (object) ['lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '']);

        return app(\App\Services\HomeroomAttendance\AdmissionSlipPdfService::class)->renderHtml($slip);
    }

    public function test_every_infraction_type_ticks_exactly_one_offense_box_with_its_count(): void
    {
        foreach (['absence', 'subject_absence', 'tardy', 'subject_tardy', 'cut_class', 'cutting_suspected', 'cutting'] as $type) {
            $html = $this->renderSlip(['infraction_type' => $type, 'offense_count' => 3]);
            $offense = substr($html, strpos($html, 'Offense:'), strpos($html, 'Inclusive') - strpos($html, 'Offense:'));

            $this->assertSame(1, substr_count($offense, '&#9746;'), "$type should tick one offense box");
            $this->assertSame(1, substr_count($offense, '<strong>3 '), "$type should print its count once");
        }
    }

    public function test_registrar_line_is_the_registrar_unit_head_whoever_issued_the_slip(): void
    {
        $head = User::factory()->create(['name' => 'Mallonga, Marife D.']);
        \App\Models\Office::create(['name' => 'Registrar Unit', 'unit_head' => $head->id]);
        $issuer = User::factory()->create(['name' => 'Otero, April Mae B.']);

        $html = $this->renderSlip([], $issuer);

        $this->assertSame(1, substr_count(strtoupper($html), 'MARIFE D. MALLONGA'));
        $this->assertStringNotContainsString('OTERO', strtoupper($html));
    }

    public function test_registrar_line_is_blank_when_the_unit_has_no_head(): void
    {
        $issuer = User::factory()->create(['name' => 'Otero, April Mae B.']);

        $this->assertStringNotContainsString('OTERO', strtoupper($this->renderSlip([], $issuer)));
    }

    public function test_the_sheet_holds_exactly_one_copy(): void
    {
        $html = $this->renderSlip();

        $this->assertSame(1, substr_count($html, 'Class Admission Slip</div>'));
        $this->assertStringNotContainsString('cut here', $html);
    }

    public function test_fix_advisers_command_replaces_the_coordinator_with_the_section_adviser(): void
    {
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);
        $coordinator = User::factory()->create();
        $slip = AdmissionSlip::create([
            'student_id' => 1, 'section_id' => $this->section->id, 'infraction_date' => '2025-09-10',
            'infraction_type' => 'absence', 'excused_status' => 'excused', 'adviser_id' => $coordinator->id,
            'notified_user_ids' => [$coordinator->id], 'issued_by' => $coordinator->id, 'issued_at' => now(),
        ]);

        $this->artisan('admission-slips:fix-advisers')->assertSuccessful();
        $this->assertSame($coordinator->id, $slip->fresh()->adviser_id, 'dry run must not write');

        \Illuminate\Support\Facades\Storage::fake('s3');
        $this->artisan('admission-slips:fix-advisers', ['--apply' => true])->assertSuccessful();

        $slip->refresh();
        $this->assertSame($adviser->id, $slip->adviser_id);
        $this->assertEqualsCanonicalizing([$coordinator->id, $adviser->id], $slip->notified_user_ids);
    }

    public function test_subject_teachers_flow_one_slot_per_teacher_without_a_nine_cap(): void
    {
        $subjects = [];
        foreach (range(1, 11) as $i) {
            $subjects[] = ['subject_name' => "Subj $i", 'teacher_id' => User::factory()->create(['name' => "Teacher $i"])->id];
        }

        $html = $this->renderSlip([], null, $subjects);

        foreach (range(1, 11) as $i) {
            $this->assertStringContainsString("Teacher $i<", $html);
            $this->assertStringContainsString("Subj $i", $html);
        }
    }

    public function test_issue_uses_section_adviser_not_grade_coordinator(): void
    {
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $coordinator = User::factory()->create();
        $category = DesignationCategory::firstOrCreate(['code' => 'COORD'], ['name' => 'COORD', 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => null,
            'code' => 'COORD-HRG8', 'name' => 'Homeroom Coordinator G8', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $load = FacultyLoad::create(['user_id' => $coordinator->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id]);
        LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $coordinator->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'load_units' => 3, 'description' => 'Coordinator', 'designation_id' => $designation->id,
        ]);

        $ids = app(\App\Services\FacultyLoading\AdvisoryScheduleScopeService::class)
            ->sectionAdviserUserIdsBySection($this->term->id, [$this->section->id]);

        $this->assertSame($adviser->id, $ids->get($this->section->id));
    }

    public function test_unexcused_requires_a_reason_and_others_requires_text(): void
    {
        $registrar = User::factory()->create();
        $this->grantIssuePermission($registrar);
        $payload = [
            'student_id' => $this->makeStudent()->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-14',
            'infraction_type' => 'absence',
            'excused_status' => 'unexcused',
        ];

        $this->actingAs($registrar)->postJson(route('homeroom-attendance.admission-slips.store'), $payload)
            ->assertJsonValidationErrors('unexcused_reason');
        $this->actingAs($registrar)->postJson(route('homeroom-attendance.admission-slips.store'), $payload + ['unexcused_reason' => 'others'])
            ->assertJsonValidationErrors('unexcused_reason_other');
        $this->actingAs($registrar)->postJson(route('homeroom-attendance.admission-slips.store'), $payload + ['unexcused_reason' => 'bogus'])
            ->assertJsonValidationErrors('unexcused_reason');
    }

    public function test_unexcused_reason_is_stored_labelled_and_cleared_when_excused(): void
    {
        $svc = app(AdmissionSlipService::class);
        $base = [
            'student_id' => $this->makeStudent()->id, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-14', 'infraction_type' => 'absence',
        ];
        $issuer = User::factory()->create()->id;
        $term = $this->term->id;

        $other = $svc->issue($base + ['excused_status' => 'unexcused', 'unexcused_reason' => 'others', 'unexcused_reason_other' => 'Lost the form'], $issuer, $term);
        $this->assertSame('Others: Lost the form', $other->unexcused_reason_label);

        $personal = $svc->issue(['infraction_date' => '2026-08-15'] + $base + ['excused_status' => 'unexcused', 'unexcused_reason' => 'personal_reason', 'unexcused_reason_other' => 'ignored'], $issuer, $term);
        $this->assertSame('Personal Reason', $personal->unexcused_reason_label);
        $this->assertNull($personal->fresh()->unexcused_reason_other);

        $excused = $svc->issue(['infraction_date' => '2026-08-16'] + $base + ['excused_status' => 'excused', 'unexcused_reason' => 'late_filing'], $issuer, $term);
        $this->assertNull($excused->fresh()->unexcused_reason);
        $this->assertNull($excused->unexcused_reason_label);
    }

    public function test_others_is_a_known_attachment_type_with_its_label(): void
    {
        $this->assertContains('other', AdmissionSlip::ATTACHMENT_TYPES);
        $this->assertSame('Others', AdmissionSlip::ATTACHMENT_TYPE_LABELS['other']);
        $this->assertSame(array_keys(AdmissionSlip::ATTACHMENT_TYPE_LABELS), AdmissionSlip::ATTACHMENT_TYPES);

        $slip = AdmissionSlip::create([
            'student_id' => 1, 'section_id' => 1, 'infraction_date' => '2026-08-06',
            'infraction_type' => 'absence', 'excused_status' => 'excused',
            'attachment_type' => 'other',
            'issued_by' => User::factory()->create()->id, 'issued_at' => now(),
        ]);
        $this->assertSame('Others', $slip->fresh()->attachment_type_label);
    }

    public function test_registrar_can_issue_a_slip_with_the_others_attachment_type(): void
    {
        $registrar = User::factory()->create();
        $this->grantIssuePermission($registrar);
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-14', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $payload = [
            'student_id' => $student->id, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-14', 'infraction_type' => 'cut_class',
            'excused_status' => 'excused', 'offense_count' => 1,
            'inclusive_start_date' => '2026-08-14', 'inclusive_end_date' => '2026-08-14',
        ];

        $this->actingAs($registrar)->post(route('homeroom-attendance.admission-slips.store'), $payload + ['attachment_type' => 'bogus'])
            ->assertSessionHasErrors('attachment_type');

        $this->actingAs($registrar)->post(route('homeroom-attendance.admission-slips.store'), $payload + ['attachment_type' => 'other'])
            ->assertSessionDoesntHaveErrors();
        $this->assertDatabaseHas('class_admission_slips', ['student_id' => $student->id, 'attachment_type' => 'other']);
    }
}
