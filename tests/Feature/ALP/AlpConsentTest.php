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
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AlpConsentTest extends TestCase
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

    private function makeCycle(SchoolYear $sy, string $programName): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => $programName, 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
    }

    private function addMember(AlpProgramCycle $cycle, SchoolYear $sy, string $lastname, string $firstname, int $gradeLevel): AlpMembership
    {
        $studentId = (int) DB::table('students')->insertGetId(['lastname' => $lastname, 'firstname' => $firstname]);
        $enrollment = StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $sy->id, 'section_id' => null,
            'grade_level' => $gradeLevel, 'enrollment_type' => 'returning', 'status' => 'enrolled',
            'enrollment_date' => '2026-07-20',
        ]);

        return AlpMembership::create([
            'alp_program_cycle_id' => $cycle->id, 'school_year_id' => $sy->id, 'student_id' => $studentId,
            'student_enrollment_id' => $enrollment->id, 'status' => 'active', 'joined_at' => '2026-07-20',
        ]);
    }

    // The adviser feedback: uploading a consent form per student used to trigger
    // a full Inertia page visit (all tabs' props re-fetched/re-rendered) for every
    // single upload. The fix is a plain JSON PUT — assert the JSON contract the
    // frontend now relies on to patch just the affected row in place.
    public function test_update_consent_status_returns_json_with_the_updated_membership(): void
    {
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');
        $membership = $this->addMember($cycle, $sy, 'Cruz', 'Ana', 8);

        $response = $this->actingAs($user)->putJson(route('alp.members.consent', [$cycle, $membership]), [
            'consent_status' => 'received',
        ]);

        $response->assertOk();
        $response->assertJsonPath('membership.id', $membership->id);
        $response->assertJsonPath('membership.consent_status', 'received');
        $this->assertSame('received', $membership->fresh()->consent_status);
    }

    public function test_update_consent_with_a_file_uploads_it_and_returns_the_file_id_as_json(): void
    {
        Storage::fake('s3');
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');
        $membership = $this->addMember($cycle, $sy, 'Cruz', 'Ana', 8);

        $tinyPngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

        $response = $this->actingAs($user)->putJson(route('alp.members.consent', [$cycle, $membership]), [
            'consent_status' => 'received',
            'file_base64' => $tinyPngBase64,
        ]);

        $response->assertOk();
        $response->assertJsonPath('membership.consent_status', 'received');
        $this->assertNotNull($response->json('membership.consent_file_id'));
        $this->assertSame($response->json('membership.consent_file_id'), $membership->fresh()->consent_file_id);
    }
}
