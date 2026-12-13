<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// ALP (Alternative Learning Program) is a Grades 7-10 program only. Grade 11/12
// students belong to different SHS-track programs and must never be
// searchable/addable as ALP members — see AlpController::searchStudents() and
// ::storeMembers().
class AlpMembersAddTest extends TestCase
{
    use RefreshDatabase;

    private function alpUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpManagerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function currentSchoolYear(): SchoolYear
    {
        return SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
    }

    private function makeStudent(string $lastname, string $firstname): int
    {
        return (int) DB::table('students')->insertGetId(['lastname' => $lastname, 'firstname' => $firstname]);
    }

    private function enroll(int $studentId, SchoolYear $sy, int $gradeLevel): StudentEnrollment
    {
        return StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $sy->id, 'section_id' => null,
            'grade_level' => $gradeLevel, 'enrollment_type' => 'returning', 'status' => 'enrolled',
            'enrollment_date' => '2026-07-20',
        ]);
    }

    private function makeCycle(SchoolYear $sy, string $programName): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => $programName, 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
    }

    public function test_search_students_excludes_grade_11_and_12(): void
    {
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');

        $eligible = $this->makeStudent('Dela Cruz Alpha', 'Ana');
        $this->enroll($eligible, $sy, 9);

        $grade11 = $this->makeStudent('Dela Cruz Bravo', 'Ben');
        $this->enroll($grade11, $sy, 11);

        $grade12 = $this->makeStudent('Dela Cruz Charlie', 'Cara');
        $this->enroll($grade12, $sy, 12);

        $response = $this->actingAs($user)->getJson(route('alp.students.search', $cycle).'?search=Dela+Cruz');

        $response->assertOk();
        $names = collect($response->json())->pluck('name');
        $this->assertTrue($names->contains('DELA CRUZ ALPHA, ANA'));
        $this->assertFalse($names->contains('DELA CRUZ BRAVO, BEN'));
        $this->assertFalse($names->contains('DELA CRUZ CHARLIE, CARA'));
    }

    public function test_store_members_rejects_grade_11_student(): void
    {
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');

        $studentId = $this->makeStudent('Reyes', 'Ben');
        $this->enroll($studentId, $sy, 11);

        $response = $this->actingAs($user)->postJson(route('alp.members.store', $cycle), [
            'student_ids' => [$studentId],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('student_ids');
        $this->assertDatabaseMissing('alp_memberships', ['student_id' => $studentId]);
    }

    public function test_store_members_rejects_grade_12_student(): void
    {
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');

        $studentId = $this->makeStudent('Santos', 'Cara');
        $this->enroll($studentId, $sy, 12);

        $response = $this->actingAs($user)->postJson(route('alp.members.store', $cycle), [
            'student_ids' => [$studentId],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('student_ids');
        $this->assertDatabaseMissing('alp_memberships', ['student_id' => $studentId]);
    }

    public function test_store_members_rejects_whole_batch_if_any_student_is_out_of_grade_range(): void
    {
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');

        $eligible = $this->makeStudent('Cruz', 'Ana');
        $this->enroll($eligible, $sy, 8);

        $ineligible = $this->makeStudent('Reyes', 'Ben');
        $this->enroll($ineligible, $sy, 11);

        $response = $this->actingAs($user)->postJson(route('alp.members.store', $cycle), [
            'student_ids' => [$eligible, $ineligible],
        ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('alp_memberships', ['student_id' => $eligible]);
        $this->assertDatabaseMissing('alp_memberships', ['student_id' => $ineligible]);
    }

    public function test_store_members_still_accepts_grades_7_through_10(): void
    {
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');

        $studentIds = [];
        foreach ([7, 8, 9, 10] as $grade) {
            $studentId = $this->makeStudent('Student'.$grade, 'Test');
            $this->enroll($studentId, $sy, $grade);
            $studentIds[] = $studentId;
        }

        $response = $this->actingAs($user)->postJson(route('alp.members.store', $cycle), [
            'student_ids' => $studentIds,
        ]);

        $response->assertRedirect();
        foreach ($studentIds as $studentId) {
            $this->assertDatabaseHas('alp_memberships', ['student_id' => $studentId, 'alp_program_cycle_id' => $cycle->id]);
        }
        $this->assertSame(4, AlpMembership::where('alp_program_cycle_id', $cycle->id)->count());
    }
}
