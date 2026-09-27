<?php

namespace Tests\Feature\Rewards;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseSurveyRosterControllerTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $role->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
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

    public function test_index_shows_suggested_roster_for_teaching_effectiveness(): void
    {
        $hr = $this->userWithPermission('rewards.evaluate');
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $teacher = User::factory()->create();
        $section = Section::create(['levelid' => 8, 'sectionname' => 'Emerald', 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);
        $subject = Subject::create(['school_year_id' => $sy->id, 'code' => 'SCI8', 'name' => 'Science 8', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true]);
        $fl = $this->facultyLoadFor($teacher, $sy);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section->id, 'load_units' => 3]);
        $studentId = $this->seedStudent();
        StudentEnrollment::create(['student_id' => $studentId, 'school_year_id' => $sy->id, 'section_id' => $section->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);

        $type = PraiseAwardType::create(['code' => 'OUTSTANDING-L2-TEACH', 'name' => 'Teaching']);
        $criterion = $type->criteria()->create(['label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1, 'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]]]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominee_id' => $teacher->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => '2025-2026', 'status' => PraiseNomination::STATUS_SCREENED_PASS]);

        $response = $this->actingAs($hr)->get(route('rewards.surveys.index', $nomination));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('criteria.0.criterion.id', $criterion->id)
            ->where('criteria.0.suggested_student_ids.0', $studentId)
        );
    }

    public function test_ethics_criterion_is_included_with_a_student_tagged_suggested_roster(): void
    {
        $hr = $this->userWithPermission('rewards.evaluate');
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $teacher = User::factory()->create();
        $section = Section::create(['levelid' => 8, 'sectionname' => 'Emerald', 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);
        $subject = Subject::create(['school_year_id' => $sy->id, 'code' => 'SCI8', 'name' => 'Science 8', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true]);
        $fl = $this->facultyLoadFor($teacher, $sy);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section->id, 'load_units' => 3]);
        $studentId = $this->seedStudent();
        StudentEnrollment::create(['student_id' => $studentId, 'school_year_id' => $sy->id, 'section_id' => $section->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);

        $type = PraiseAwardType::create(['code' => 'OUTSTANDING-L2-TEACH-2', 'name' => 'Teaching']);
        $ethics = $type->criteria()->create(['label' => 'Ethics and Integrity', 'weight' => 5, 'sort_order' => 1, 'sub_criteria' => ['scoring_method' => 'weighted_source_average', 'entry_mode' => 'manual_entry']]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominee_id' => $teacher->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => '2025-2026', 'status' => PraiseNomination::STATUS_SCREENED_PASS]);

        $response = $this->actingAs($hr)->get(route('rewards.surveys.index', $nomination));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('criteria.0.criterion.id', $ethics->id)
            ->where('criteria.0.suggested_student_ids.0', $studentId)
            ->where('criteria.0.suggested_rater_source', 'student')
        );
    }

    public function test_can_add_a_named_respondent(): void
    {
        $hr = $this->userWithPermission('rewards.evaluate');
        $type = PraiseAwardType::create(['code' => 'KAGADLINGAN', 'name' => 'KaGADlingan']);
        $criterion = $type->criteria()->create(['label' => 'Relevance to GAD Mandate', 'weight' => 100, 'sort_order' => 1, 'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']]]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS]);
        $respondent = User::factory()->create();

        $response = $this->actingAs($hr)->post(route('rewards.surveys.respondents.store', [$nomination, $criterion]), [
            'respondent_type' => 'user', 'user_id' => $respondent->id,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_survey_rosters', ['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'user_id' => $respondent->id, 'added_by' => $hr->id]);
    }

    public function test_can_remove_a_respondent(): void
    {
        $hr = $this->userWithPermission('rewards.evaluate');
        $type = PraiseAwardType::create(['code' => 'KAGADLINGAN2', 'name' => 'KaGADlingan']);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => User::factory()->create()->id]);

        $response = $this->actingAs($hr)->delete(route('rewards.survey-rosters.destroy', $roster));

        $response->assertRedirect();
        $this->assertDatabaseMissing('praise_survey_rosters', ['id' => $roster->id]);
    }

    public function test_user_without_permission_is_forbidden(): void
    {
        $staff = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'KAGADLINGAN3', 'name' => 'KaGADlingan']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $response = $this->actingAs($staff)->get(route('rewards.surveys.index', $nomination));

        $response->assertForbidden();
    }
}
