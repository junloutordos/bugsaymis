<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpActivityLog;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AlpOfficerManagementTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpOfficerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function member(AlpProgramCycle $cycle, string $first, string $status = 'active'): AlpMembership
    {
        $studentId = (int) DB::table('students')->insertGetId(['lastname' => 'Santos', 'firstname' => $first, 'sex' => 'Female']);
        $enrollment = StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $cycle->school_year_id, 'section_id' => null,
            'grade_level' => 8, 'enrollment_type' => 'returning', 'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        return AlpMembership::create([
            'alp_program_cycle_id' => $cycle->id, 'school_year_id' => $cycle->school_year_id, 'student_id' => $studentId,
            'student_enrollment_id' => $enrollment->id, 'status' => $status, 'joined_at' => '2026-07-20',
        ]);
    }

    /** @return array{0: AlpProgramCycle, 1: AlpOfficer} */
    private function cycleWithPresident(string $status = 'draft'): array
    {
        $sy = SchoolYear::firstOrCreate(['name' => '2026-2027'], ['start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Reading Recovery Program', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => $status]);
        $officer = AlpOfficer::create([
            'alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $this->member($cycle, 'Ana')->id,
            'position' => 'President', 'is_president' => true, 'sort_order' => 1,
            'registrar_status' => 'certified', 'certified_at' => now(), 'certification_remarks' => 'ok',
        ]);

        return [$cycle, $officer];
    }

    public function test_officer_can_be_removed_and_the_removal_is_logged(): void
    {
        [$cycle, $officer] = $this->cycleWithPresident();

        $this->actingAs($this->manager())->delete(route('alp.officers.destroy', [$cycle, $officer]))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('alp_officers', ['id' => $officer->id]);
        $this->assertTrue(AlpActivityLog::where('alp_program_cycle_id', $cycle->id)->where('action', 'officer_removed')->exists());
    }

    public function test_replacing_an_officer_keeps_the_position_and_resets_certification(): void
    {
        [$cycle, $officer] = $this->cycleWithPresident();
        $newcomer = $this->member($cycle, 'Bea');

        $this->actingAs($this->manager())
            ->put(route('alp.officers.replace', [$cycle, $officer]), ['membership_id' => $newcomer->id])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('alp_officers', ['id' => $officer->id]);
        $replacement = AlpOfficer::where('alp_program_cycle_id', $cycle->id)->sole();
        $this->assertSame($newcomer->id, $replacement->alp_membership_id);
        $this->assertSame('President', $replacement->position);
        $this->assertTrue($replacement->is_president);
        $this->assertSame(1, (int) $replacement->sort_order);
        $this->assertSame('pending', $replacement->registrar_status);
        $this->assertNull($replacement->certified_at);
        $this->assertNull($replacement->certification_remarks);
        $this->assertTrue(AlpActivityLog::where('action', 'officer_replaced')->exists());
    }

    public function test_cannot_replace_with_a_member_who_is_already_an_officer_or_inactive_or_from_another_cycle(): void
    {
        [$cycle, $officer] = $this->cycleWithPresident();
        $second = AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $this->member($cycle, 'Cara')->id, 'position' => 'Treasurer', 'sort_order' => 2]);
        $inactive = $this->member($cycle, 'Dina', 'inactive');
        [$otherCycle] = $this->cycleWithPresident();
        $outsider = $this->member($otherCycle, 'Eva');
        $user = $this->manager();

        foreach ([$second->alp_membership_id, $inactive->id, $outsider->id, $officer->alp_membership_id] as $membershipId) {
            $this->actingAs($user)
                ->put(route('alp.officers.replace', [$cycle, $officer]), ['membership_id' => $membershipId])
                ->assertSessionHasErrors('membership_id');
        }
        $this->assertDatabaseHas('alp_officers', ['id' => $officer->id, 'registrar_status' => 'certified']);
    }

    public function test_officers_are_locked_once_the_cycle_is_submitted(): void
    {
        [$cycle, $officer] = $this->cycleWithPresident('submitted');
        $newcomer = $this->member($cycle, 'Bea');
        $user = $this->manager();

        $this->actingAs($user)->put(route('alp.officers.replace', [$cycle, $officer]), ['membership_id' => $newcomer->id])->assertStatus(422);
        $this->actingAs($user)->delete(route('alp.officers.destroy', [$cycle, $officer]))->assertStatus(422);
        $this->assertDatabaseHas('alp_officers', ['id' => $officer->id]);
    }

    public function test_formatted_text_is_sanitized_on_save_and_markup_does_not_count_toward_the_cap(): void
    {
        [$cycle] = $this->cycleWithPresident();
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $document = $cycle->documents()->where('document_type', 'application')->firstOrFail();
        $user = $this->manager();
        $url = route('alp.documents.update', [$cycle, $document]);

        $html = '<p><strong>'.str_repeat('a', 395).'</strong></p><script>alert(1)</script><img src="/etc/passwd">';
        $this->actingAs($user)->put($url, ['content' => ['background' => $html], 'status' => 'draft'])->assertSessionHasNoErrors();
        $stored = $document->fresh()->content['background'];
        $this->assertStringNotContainsString('script', $stored);
        $this->assertStringNotContainsString('img', $stored);
        $this->assertStringContainsString('<strong>', $stored);

        $this->actingAs($user)->put($url, ['content' => ['background' => '<p><em>'.str_repeat('b', 401).'</em></p>'], 'status' => 'draft'])
            ->assertSessionHasErrors('content.background');
    }
}
