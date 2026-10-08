<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\MonthlyReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Covers CIM 3.6/3.6.2: cut class can only be witnessed and asserted by the
 * subject teacher (status = 'cut_class' on Class Record Attendance). The
 * pre-existing mismatch-derived signal (subject Absent + homeroom
 * Present/Tardy) is kept as a secondary safety net — both must be surfaced
 * to the Registrar's admission-slip queue and both must feed the Monthly
 * Report's cutting_count without double-counting.
 */
class CutClassIntegrationTest extends TestCase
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

    private function makeSubject(): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Subject '.uniqid(),
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function makeClassRecord(User $teacher): ClassRecord
    {
        $subject = $this->makeSubject();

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
        // Student is deliberately read-only ($guarded = ['*']) — the app
        // never writes to this legacy table via Eloquent, so tests insert
        // directly the same way real enrollment data already exists.
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ]);

        return Student::find($id);
    }

    /** Wires a global Student into a class record's quarter roster AND the section's homeroom/enrollment roster. */
    private function enroll(Student $student, ClassRecordQuarter $quarter): ClassRecordStudent
    {
        StudentEnrollment::firstOrCreate(
            ['student_id' => $student->id, 'school_year_id' => $this->sy->id],
            [
                'section_id' => $this->section->id, 'status' => 'enrolled',
                'grade_level' => $this->section->levelid, 'enrollment_date' => '2025-08-01',
            ],
        );

        return ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
            'family_name' => $student->lastname, 'given_name' => $student->firstname,
            'sequence_number' => 1, 'is_active' => true,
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

    // ── AdmissionSlipService::pending() ─────────────────────────────────────

    public function test_pending_surfaces_teacher_asserted_cut_class(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class',
            'excused_status' => 'n_a',
        ]);

        $pending = app(AdmissionSlipService::class)->pending($this->section->id);

        $this->assertTrue($pending->contains(fn ($item) => $item['infraction_type'] === 'cut_class' && $item['student_id'] === $student->id));
    }

    public function test_pending_still_surfaces_suspected_mismatch_as_secondary_signal(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-04', 'sort_order' => 1]);

        // Teacher marked Absent (not Cut Class) while homeroom says Present.
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'absent',
            'excused_status' => 'n_a',
        ]);
        $this->makeHomeroomRecord($student, '2026-08-04', 'present');

        $pending = app(AdmissionSlipService::class)->pending($this->section->id);

        $this->assertTrue($pending->contains(fn ($item) => $item['infraction_type'] === 'cutting_suspected' && $item['student_id'] === $student->id));
    }

    public function test_subject_absence_without_homeroom_record_is_pending_and_resolvable(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-06', 'sort_order' => 1]);
        $car = ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'absent',
            'excused_status' => 'n_a',
        ]);

        $service = app(AdmissionSlipService::class);
        $pending = $service->pending($this->section->id);
        $item = $pending->first(fn ($i) => $i['student_id'] === $student->id);

        $this->assertSame('subject_absence', $item['infraction_type']);
        $this->assertCount(1, $pending->where('student_id', $student->id));

        $slip = $service->issue([
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-06',
            'infraction_type' => 'subject_absence',
            'excused_status' => 'excused',
        ], $teacher->id, 1);

        $this->assertSame($slip->id, $car->fresh()->admission_slip_id);
        $this->assertTrue($service->pending($this->section->id)->where('student_id', $student->id)->isEmpty());
    }

    public function test_subject_tardy_without_homeroom_record_is_pending(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-07', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'tardy',
            'excused_status' => 'n_a',
        ]);

        $pending = app(AdmissionSlipService::class)->pending($this->section->id);

        $this->assertTrue($pending->contains(fn ($i) => $i['infraction_type'] === 'subject_tardy' && $i['student_id'] === $student->id));
    }

    public function test_subject_absence_with_homeroom_record_is_not_duplicated_as_subject_only(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-10', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'absent',
            'excused_status' => 'n_a',
        ]);
        $this->makeHomeroomRecord($student, '2026-08-10', 'absent');

        $pending = app(AdmissionSlipService::class)->pending($this->section->id)->where('student_id', $student->id);

        $this->assertCount(1, $pending);
        $this->assertSame('absence', $pending->first()['infraction_type']);
    }

    /** @return array{0: Student, 1: list<ClassRecordAttendanceRecord>} one student marked in several subjects on one date */
    private function markInSubjects(string $date, array $statuses, ?string $homeroom = null): array
    {
        $student = $this->makeStudent();
        $records = [];
        foreach ($statuses as $status) {
            $record = $this->makeClassRecord(User::factory()->create());
            $quarter = ClassRecordQuarter::create([
                'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
            ]);
            $crStudent = $this->enroll($student, $quarter);
            $cad = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => $date, 'sort_order' => 1]);
            $records[] = ClassRecordAttendanceRecord::create([
                'class_record_attendance_date_id' => $cad->id,
                'class_record_student_id' => $crStudent->id,
                'status' => $status,
                'excused_status' => 'n_a',
            ]);
        }
        if ($homeroom) {
            $this->makeHomeroomRecord($student, $date, $homeroom);
        }

        return [$student, $records];
    }

    public function test_absent_in_several_subjects_with_no_homeroom_is_one_row_and_one_slip(): void
    {
        [$student, $records] = $this->markInSubjects('2026-08-11', ['absent', 'absent', 'absent']);
        $service = app(AdmissionSlipService::class);

        $rows = $service->pending($this->section->id)->where('student_id', $student->id);
        $this->assertCount(1, $rows);
        $this->assertCount(3, $rows->first()['subjects']);

        $slip = $service->issue([
            'student_id' => $student->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-11',
            'infraction_type' => 'subject_absence', 'excused_status' => 'unexcused',
        ], User::factory()->create()->id, 1);

        $this->assertSame(3, $slip->offense_count);
        $this->assertCount(3, $slip->subjects_snapshot);
        foreach ($records as $r) {
            $this->assertSame($slip->id, $r->fresh()->admission_slip_id);
        }
        $this->assertTrue($service->pending($this->section->id)->where('student_id', $student->id)->isEmpty());
    }

    public function test_subject_absence_and_tardy_on_one_day_merge_into_one_slip(): void
    {
        [$student, $records] = $this->markInSubjects('2026-08-12', ['absent', 'tardy']);
        $service = app(AdmissionSlipService::class);

        $rows = $service->pending($this->section->id)->where('student_id', $student->id);
        $this->assertCount(1, $rows);
        $this->assertSame('subject_absence', $rows->first()['infraction_type']);

        $slip = $service->issue([
            'student_id' => $student->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'subject_absence', 'excused_status' => 'excused',
        ], User::factory()->create()->id, 1);

        foreach ($records as $r) {
            $this->assertSame($slip->id, $r->fresh()->admission_slip_id);
        }
    }

    public function test_suspected_cutting_in_several_subjects_is_one_row_and_one_slip(): void
    {
        [$student, $records] = $this->markInSubjects('2026-08-13', ['absent', 'absent', 'absent', 'absent'], 'present');
        $service = app(AdmissionSlipService::class);

        $rows = $service->pending($this->section->id)->where('student_id', $student->id);
        $this->assertCount(1, $rows);
        $this->assertSame('cutting_suspected', $rows->first()['infraction_type']);
        $this->assertCount(4, $rows->first()['subjects']);

        $slip = $service->issue([
            'student_id' => $student->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-13',
            'infraction_type' => 'cutting_suspected', 'excused_status' => 'unexcused',
        ], User::factory()->create()->id, 1);

        $this->assertSame(4, $slip->offense_count);
        foreach ($records as $r) {
            $this->assertSame($slip->id, $r->fresh()->admission_slip_id);
        }
    }

    public function test_asserted_cut_class_does_not_also_appear_as_suspected(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-05', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class',
            'excused_status' => 'n_a',
        ]);
        $this->makeHomeroomRecord($student, '2026-08-05', 'present');

        $pending = app(AdmissionSlipService::class)->pending($this->section->id);
        $cuttingEntries = $pending->filter(fn ($item) => $item['student_id'] === $student->id);

        $this->assertCount(1, $cuttingEntries);
        $this->assertSame('cut_class', $cuttingEntries->first()['infraction_type']);
    }

    // ── AdmissionSlipService::issue() ───────────────────────────────────────

    public function test_issue_resolves_teacher_asserted_cut_class(): void
    {
        $teacher = User::factory()->create();
        $registrar = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-06', 'sort_order' => 1]);

        $carRow = ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class',
            'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-06',
            'infraction_type' => 'cut_class',
            'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $this->assertSame('cut_class', $slip->infraction_type);
        $this->assertSame('Cut Class', $slip->infraction_type_label);

        $carRow->refresh();
        $this->assertSame('unexcused', $carRow->excused_status);
        $this->assertSame($slip->id, $carRow->admission_slip_id);
    }

    public function test_clinic_excused_cut_class_skips_registrar_queue_and_monthly_cutting_deduction(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id,
            'grading_option_id' => $this->option->id,
            'quarter' => 1,
            'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create([
            'class_record_quarter_id' => $quarter->id,
            'date' => '2026-06-03',
            'sort_order' => 1,
        ]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class',
            'excused_status' => 'excused',
            'excused_by' => $teacher->id,
            'excused_at' => now(),
        ]);
        $this->makeHomeroomRecord($student, '2026-06-03', 'present');

        $pending = app(AdmissionSlipService::class)->pending($this->section->id);
        $this->assertFalse($pending->contains(fn ($item) => $item['student_id'] === $student->id));

        $report = app(MonthlyReportService::class)->generate(
            $this->section->id,
            $this->sy->id,
            2026,
            6,
        );
        $line = $report->lines->firstWhere('student_id', $student->id);

        $this->assertNotNull($line);
        $this->assertSame(0, $line->cutting_count);
        $this->assertSame(0.0, (float) $line->deduction_points);
    }

    public function test_registrar_cannot_issue_a_stale_slip_after_cut_class_was_excused(): void
    {
        $teacher = User::factory()->create();
        $registrar = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id,
            'grading_option_id' => $this->option->id,
            'quarter' => 1,
            'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create([
            'class_record_quarter_id' => $quarter->id,
            'date' => '2026-06-03',
            'sort_order' => 1,
        ]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class',
            'excused_status' => 'excused',
            'excused_by' => $teacher->id,
            'excused_at' => now(),
        ]);

        try {
            app(AdmissionSlipService::class)->issue([
                'student_id' => $student->id,
                'section_id' => $this->section->id,
                'infraction_date' => '2026-06-03',
                'infraction_type' => 'cut_class',
                'excused_status' => 'unexcused',
            ], $registrar->id, $this->term->id);

            $this->fail('Expected the stale Registrar action to be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertDatabaseCount('class_admission_slips', 0);
    }

    // ── MonthlyReportService::cuttingCountsForMonth() (via generate()) ──────

    public function test_monthly_report_counts_asserted_and_suspected_cutting_without_double_counting(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);

        // Day 1: teacher-asserted cut class (homeroom marks the student present that day).
        $date1 = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date1->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class',
            'excused_status' => 'n_a',
        ]);
        $this->makeHomeroomRecord($student, '2026-08-03', 'present');

        // Day 2: suspected mismatch (teacher marked Absent, homeroom says Tardy).
        $date2 = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-04', 'sort_order' => 2]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date2->id,
            'class_record_student_id' => $crStudent->id,
            'status' => 'absent',
            'excused_status' => 'n_a',
        ]);
        $this->makeHomeroomRecord($student, '2026-08-04', 'tardy');

        // Homeroom attendance dates for BOTH days must exist for school_days_count.
        $report = app(MonthlyReportService::class)->generate($this->section->id, $this->sy->id, 2026, 8);
        $line = $report->lines->firstWhere('student_id', $student->id);

        $this->assertNotNull($line);
        $this->assertSame(2, $line->cutting_count, 'Expected one asserted + one suspected cutting instance = 2 total, not double-counted.');
    }
}
