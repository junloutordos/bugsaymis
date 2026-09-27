<?php

namespace Tests\Unit\Rewards;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Subject;
use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;
use App\Services\Rewards\PraiseSurveyRosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseSurveyRosterServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraiseSurveyRosterService
    {
        return app(PraiseSurveyRosterService::class);
    }

    private function seedStudent(): int
    {
        $studentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);

        return $studentId;
    }

    private function facultyLoadFor(User $teacher, SchoolYear $sy): array
    {
        $term = AcademicTerm::create([
            'school_year_id' => $sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => $sy->start_date, 'end_date' => $sy->end_date, 'is_current' => true,
        ]);

        $facultyLoad = FacultyLoad::create([
            'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'academic_term_id' => $term->id,
        ]);

        return ['faculty_load_id' => $facultyLoad->id, 'academic_term_id' => $term->id];
    }

    public function test_resolve_school_year_matches_nomination_period_by_exact_name(): void
    {
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $type = PraiseAwardType::create(['code' => 'SY-RESOLVE-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => '2025-2026']);

        $resolved = $this->service()->resolveSchoolYear($nomination);

        $this->assertTrue($resolved->is($sy));
    }

    public function test_resolve_school_year_returns_null_when_no_exact_match(): void
    {
        SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $type = PraiseAwardType::create(['code' => 'SY-RESOLVE-TEST2', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY 2026']);

        $this->assertNull($this->service()->resolveSchoolYear($nomination));
    }

    public function test_suggest_student_roster_unions_students_across_all_teaching_sections(): void
    {
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $teacher = User::factory()->create();
        $sectionA = Section::create(['levelid' => 8, 'sectionname' => 'Emerald', 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);
        $sectionB = Section::create(['levelid' => 8, 'sectionname' => 'Ruby', 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);
        $subjectA = Subject::create(['school_year_id' => $sy->id, 'code' => 'SCI8', 'name' => 'Science 8', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true]);
        $subjectB = Subject::create(['school_year_id' => $sy->id, 'code' => 'SCI8B', 'name' => 'Science 8 (Ruby)', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true]);

        $fl = $this->facultyLoadFor($teacher, $sy);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $subjectA->id, 'section_id' => $sectionA->id, 'load_units' => 3]);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $subjectB->id, 'section_id' => $sectionB->id, 'load_units' => 3]);

        $studentA = $this->seedStudent();
        $studentB = $this->seedStudent();
        $droppedStudent = $this->seedStudent();
        StudentEnrollment::create(['student_id' => $studentA, 'school_year_id' => $sy->id, 'section_id' => $sectionA->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);
        StudentEnrollment::create(['student_id' => $studentB, 'school_year_id' => $sy->id, 'section_id' => $sectionB->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);
        StudentEnrollment::create(['student_id' => $droppedStudent, 'school_year_id' => $sy->id, 'section_id' => $sectionA->id, 'grade_level' => 8, 'status' => 'dropped', 'enrollment_date' => now()->toDateString()]);

        $roster = $this->service()->suggestStudentRoster($teacher, $sy);

        $this->assertEqualsCanonicalizing([$studentA, $studentB], $roster);
    }

    public function test_suggest_student_roster_handles_cross_section_elective_by_grade_level(): void
    {
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $teacher = User::factory()->create();
        $elective = Subject::create(['school_year_id' => $sy->id, 'code' => 'ELEC1', 'name' => 'Robotics Elective', 'credit_units' => 2, 'lecture_hours' => 2, 'load_units' => 2, 'subject_type' => 'elective', 'grade_level' => 11, 'sessions_per_week' => 2, 'minutes_per_session' => 60, 'is_active' => true]);

        $fl = $this->facultyLoadFor($teacher, $sy);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $elective->id, 'section_id' => null, 'load_units' => 2]);

        $grade11Student = $this->seedStudent();
        $grade12Student = $this->seedStudent();
        StudentEnrollment::create(['student_id' => $grade11Student, 'school_year_id' => $sy->id, 'section_id' => null, 'grade_level' => 11, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);
        StudentEnrollment::create(['student_id' => $grade12Student, 'school_year_id' => $sy->id, 'section_id' => null, 'grade_level' => 12, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);

        $roster = $this->service()->suggestStudentRoster($teacher, $sy);

        $this->assertSame([$grade11Student], $roster);
    }

    public function test_add_and_remove_respondent(): void
    {
        $type = PraiseAwardType::create(['code' => 'ROSTER-ADD-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $admin = User::factory()->create();
        $studentId = $this->seedStudent();

        $roster = $this->service()->addRespondent($nomination, $criterion, ['respondent_type' => 'student', 'student_id' => $studentId], $admin);

        $this->assertDatabaseHas('praise_survey_rosters', ['id' => $roster->id, 'student_id' => $studentId, 'added_by' => $admin->id]);

        $this->service()->removeRespondent($roster);

        $this->assertDatabaseMissing('praise_survey_rosters', ['id' => $roster->id]);
    }
}
