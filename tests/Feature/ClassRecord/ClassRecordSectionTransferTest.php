<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClassRecordSectionTransferTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private Section $daffodil;
    private Section $sunflower;
    private int $studentId;
    private StudentEnrollment $enrollment;
    private User $teacher;
    private GradingOption $option;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-08-01', 'end_date' => '2027-05-31', 'is_current' => true, 'status' => 'active']);
        $this->daffodil = $this->section('Daffodil');
        $this->sunflower = $this->section('Sunflower');
        $this->teacher = User::factory()->create(['email_verified_at' => now()]);
        $this->option = GradingOption::create(['name' => 'Standard', 'is_active' => true]);

        $this->studentId = DB::table('students')->insertGetId(['lastname' => 'BANTILAN', 'firstname' => 'RICHARD MAR', 'sex' => 'Male', 'status' => 'active']);
        $this->enrollment = StudentEnrollment::create([
            'student_id' => $this->studentId, 'school_year_id' => $this->sy->id, 'section_id' => $this->daffodil->id,
            'grade_level' => 8, 'enrollment_type' => 'returning', 'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);
    }

    public function test_transferring_a_student_retires_their_rows_in_the_old_sections_records(): void
    {
        $old = $this->rosterRow($this->record($this->daffodil, 'SS2'), 1);
        $oldLocked = $this->rosterRow($this->record($this->daffodil, 'MATH2B'), 1, locked: true);
        $elective = $this->rosterRow($this->record($this->section('ELEC-EL-X', 8), 'EL-X', 'elective'), 1);
        $newSection = $this->rosterRow($this->record($this->sunflower, 'SS2'), 1);

        $this->actingAs($this->registrar())
            ->put(route('registrar.enrollment.transfer-section', $this->enrollment), ['section_id' => $this->sunflower->id])
            ->assertSessionHasNoErrors();

        $this->assertFalse($old->fresh()->is_active, 'old-section row is retired');
        $this->assertTrue($oldLocked->fresh()->is_active, 'a locked (signed) quarter is left alone');
        $this->assertTrue($elective->fresh()->is_active, 'cross-section electives are not tied to the homeroom section');
        $this->assertTrue($newSection->fresh()->is_active);
    }

    public function test_retiring_a_row_keeps_its_scores(): void
    {
        $row = $this->rosterRow($this->record($this->daffodil, 'SS2'), 1);
        $this->scoreFor($row, 8);

        $this->actingAs($this->registrar())
            ->put(route('registrar.enrollment.transfer-section', $this->enrollment), ['section_id' => $this->sunflower->id]);

        $this->assertFalse($row->fresh()->is_active);
        $this->assertDatabaseHas('class_record_scores', ['class_record_student_id' => $row->id, 'score' => 8]);
    }

    public function test_reconcile_command_dry_run_changes_nothing_and_apply_skips_scored_and_locked_rows(): void
    {
        Storage::fake('s3');
        $this->enrollment->update(['section_id' => $this->sunflower->id]); // moved without the fix, as in prod

        $plain = $this->rosterRow($this->record($this->daffodil, 'SS2'), 1);
        $scored = $this->rosterRow($this->record($this->daffodil, 'CHEM1'), 1);
        $this->scoreFor($scored, 5);
        $locked = $this->rosterRow($this->record($this->daffodil, 'MATH2B'), 1, locked: true);

        $this->artisan('class-records:reconcile-transfers')->assertSuccessful();
        $this->assertTrue($plain->fresh()->is_active, 'dry run writes nothing');

        $this->artisan('class-records:reconcile-transfers', ['--apply' => true])->assertSuccessful();
        $this->assertFalse($plain->fresh()->is_active);
        $this->assertTrue($scored->fresh()->is_active);
        $this->assertTrue($locked->fresh()->is_active);
        $this->assertNotEmpty(Storage::disk('s3')->allFiles('backups'), 'a backup is written before applying');

        $this->artisan('class-records:reconcile-transfers', ['--apply' => true, '--include-locked' => (string) $locked->id, '--include-scored' => true])->assertSuccessful();
        $this->assertFalse($scored->fresh()->is_active);
        $this->assertFalse($locked->fresh()->is_active);
        $this->assertDatabaseHas('class_record_scores', ['class_record_student_id' => $scored->id, 'score' => 5]);
    }

    public function test_move_student_scores_gives_every_score_to_the_other_student_including_locked_quarters(): void
    {
        Storage::fake('s3');
        $princess = $this->makeStudent('PRINCESS JANERICH');
        $daffodilRecord = $this->record($this->daffodil, 'SS2');
        $q1 = $this->rosterRow($daffodilRecord, 1, locked: true);
        $q2 = $this->rosterRow($daffodilRecord, 2);
        $this->scoreFor($q1, 8);
        $this->scoreFor($q2, 6);
        $sunflowerRow = $this->rosterRow($this->record($this->sunflower, 'SS2'), 1);
        $this->scoreFor($sunflowerRow, 9);
        StudentEnrollment::create(['student_id' => $princess, 'school_year_id' => $this->sy->id, 'section_id' => $this->daffodil->id, 'grade_level' => 8, 'enrollment_type' => 'new', 'status' => 'enrolled', 'enrollment_date' => '2026-08-06']);
        $args = ['--from' => $this->studentId, '--to' => $princess, '--records' => (string) $daffodilRecord->id];

        $this->artisan('class-records:move-student-scores', $args)->assertSuccessful();
        $this->assertTrue($q1->fresh()->is_active, 'dry run writes nothing');

        $this->artisan('class-records:move-student-scores', $args + ['--apply' => true])->assertSuccessful();

        foreach ([$q1, $q2] as $row) {
            $theirs = ClassRecordStudent::where('class_record_quarter_id', $row->class_record_quarter_id)->where('student_id', $princess)->firstOrFail();
            $this->assertTrue($theirs->is_active);
            $this->assertSame((int) $row->sequence_number, (int) $theirs->sequence_number);
            $this->assertSame(1, ClassRecordScore::where('class_record_student_id', $theirs->id)->count());
            $this->assertSame(0, ClassRecordScore::where('class_record_student_id', $row->id)->count());
            $this->assertFalse($row->fresh()->is_active);
        }
        $this->assertSame(1, ClassRecordScore::where('class_record_student_id', $sunflowerRow->id)->count(), 'the other section is untouched');
        $this->assertNotEmpty(Storage::disk('s3')->allFiles('backups'));
    }

    public function test_move_student_scores_aborts_when_the_target_already_has_a_score_on_the_same_assessment(): void
    {
        Storage::fake('s3');
        $princess = $this->makeStudent('PRINCESS JANERICH');
        StudentEnrollment::create(['student_id' => $princess, 'school_year_id' => $this->sy->id, 'section_id' => $this->daffodil->id, 'grade_level' => 8, 'enrollment_type' => 'new', 'status' => 'enrolled', 'enrollment_date' => '2026-08-06']);
        $record = $this->record($this->daffodil, 'SS2');
        $from = $this->rosterRow($record, 1);
        $quarterId = $from->class_record_quarter_id;
        $this->scoreFor($from, 8);
        $assessmentId = ClassRecordScore::where('class_record_student_id', $from->id)->value('class_record_assessment_id');
        $to = ClassRecordStudent::create(['class_record_quarter_id' => $quarterId, 'student_id' => $princess, 'family_name' => 'BANTILAN', 'given_name' => 'PRINCESS JANERICH', 'sex' => 'F', 'is_active' => true, 'sequence_number' => 2]);
        ClassRecordScore::create(['class_record_student_id' => $to->id, 'class_record_assessment_id' => $assessmentId, 'score' => 3]);

        $this->artisan('class-records:move-student-scores', ['--from' => $this->studentId, '--to' => $princess, '--records' => (string) $record->id, '--apply' => true])->assertFailed();

        $this->assertTrue($from->fresh()->is_active);
        $this->assertSame(1, ClassRecordScore::where('class_record_student_id', $from->id)->count());
    }

    private function makeStudent(string $firstName): int
    {
        return DB::table('students')->insertGetId(['lastname' => 'BANTILAN', 'firstname' => $firstName, 'sex' => 'Female', 'status' => 'active']);
    }

    private function section(string $name, int $grade = 8): Section
    {
        return Section::create(['levelid' => $grade, 'sectionname' => $name, 'syid' => $this->sy->id, 'school_year_id' => $this->sy->id, 'capacity' => 30, 'is_active' => true]);
    }

    private function record(Section $section, string $code, string $type = 'lecture'): ClassRecord
    {
        $subject = Subject::create(['school_year_id' => $this->sy->id, 'code' => $code.$section->id, 'name' => $code, 'subject_type' => $type, 'grade_level' => 8, 'is_active' => true]);

        return ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id, 'teacher_id' => $this->teacher->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id, 'school_year' => $this->sy->name,
            'subject_name' => $code, 'year_level_section' => "G-8 {$section->sectionname}", 'status' => 'draft',
        ]);
    }

    private function rosterRow(ClassRecord $record, int $quarter, bool $locked = false): ClassRecordStudent
    {
        $q = ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => $quarter, 'is_locked' => $locked]);

        return ClassRecordStudent::create([
            'class_record_quarter_id' => $q->id, 'student_id' => $this->studentId, 'family_name' => 'BANTILAN',
            'given_name' => 'RICHARD MAR', 'sex' => 'M', 'is_active' => true, 'sequence_number' => 1,
        ]);
    }

    private function scoreFor(ClassRecordStudent $row, float $score): void
    {
        $category = GradingCategory::create(['grading_option_id' => $this->option->id, 'name' => 'Assessments', 'code' => 'AA', 'weight' => 1, 'max_assessments' => 1, 'sort_order' => 1]);
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $row->class_record_quarter_id, 'grading_category_id' => $category->id,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false, 'assessment_number' => 1,
            'title' => 'A1', 'max_score' => 10, 'sort_order' => 1,
        ]);
        ClassRecordScore::create(['class_record_student_id' => $row->id, 'class_record_assessment_id' => $assessment->id, 'score' => $score]);
    }

    private function registrar(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'students.enrollment.manage'], ['module' => 'Registrar', 'description' => 'manage']);
        $role = Role::create(['name' => 'Registrar Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}
