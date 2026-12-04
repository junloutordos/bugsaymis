<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers the 3 approvals that used to verify a signing PIN without ever
 * recording a DigitalSignature (unlike AlpProgramCycle::transition(), which
 * has signed every step since the module's first commit), plus the new
 * public verification pages for all 4 ALP signable types.
 */
class AlpDigitalSignatureTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'AlpSignatureTester_'.uniqid()]);
        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name]);
            $role->permissions()->attach($permission->id);
        }
        $user = User::factory()->create();
        $user->forceFill(['signature_pin' => \Illuminate\Support\Facades\Hash::make('123456')])->save();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function schoolYear(): SchoolYear
    {
        return SchoolYear::firstOrCreate(
            ['name' => '2026-2027'],
            ['start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']
        );
    }

    private function cycle(SchoolYear $sy): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Robotics Club', 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'accredited']);
    }

    public function test_certifying_an_officer_records_a_digital_signature(): void
    {
        $registrar = $this->userWith(['alp.registrar-certify']);
        $sy = $this->schoolYear();
        $cycle = $this->cycle($sy);
        $membership = AlpMembership::create(['alp_program_cycle_id' => $cycle->id, 'school_year_id' => $sy->id, 'student_id' => 1]);
        $officer = AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $membership->id, 'position' => 'President', 'is_president' => true]);

        $this->actingAs($registrar)
            ->post(route('alp.officers.certify', [$cycle->id, $officer->id]), ['pin' => '123456', 'status' => 'certified'])
            ->assertRedirect();

        $signature = DigitalSignature::where('signable_type', AlpOfficer::class)->where('signable_id', $officer->id)->first();
        $this->assertNotNull($signature);
        $this->assertSame($registrar->id, $signature->signer_id);
        $this->assertSame('registrar_certification', $signature->metadata['stage']);
    }

    public function test_returning_an_officer_certification_does_not_record_a_digital_signature(): void
    {
        $registrar = $this->userWith(['alp.registrar-certify']);
        $sy = $this->schoolYear();
        $cycle = $this->cycle($sy);
        $membership = AlpMembership::create(['alp_program_cycle_id' => $cycle->id, 'school_year_id' => $sy->id, 'student_id' => 1]);
        $officer = AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $membership->id, 'position' => 'President']);

        $this->actingAs($registrar)
            ->post(route('alp.officers.certify', [$cycle->id, $officer->id]), ['pin' => '123456', 'status' => 'returned', 'remarks' => 'Incomplete standing'])
            ->assertRedirect();

        $this->assertNull(DigitalSignature::where('signable_type', AlpOfficer::class)->where('signable_id', $officer->id)->first());
    }

    public function test_approving_an_activity_records_a_digital_signature(): void
    {
        $approver = $this->userWith(['alp.approve']);
        $sy = $this->schoolYear();
        $cycle = $this->cycle($sy);
        $activity = $cycle->activities()->create([
            'title' => 'Robotics Showcase', 'activity_type' => 'regular', 'start_date' => '2026-10-01', 'end_date' => '2026-10-01',
            'learning_outcomes' => 'x', 'target_participants' => 'x', 'venue' => 'Gym', 'risk_level' => 'low',
            'risk_data' => ['hazards' => []], 'status' => 'submitted', 'prepared_by' => $approver->id,
        ]);

        $this->actingAs($approver)
            ->post(route('alp.activities.action', [$cycle->id, $activity->id]), ['pin' => '123456', 'action' => 'approve'])
            ->assertRedirect();

        $signature = DigitalSignature::where('signable_type', AlpActivity::class)->where('signable_id', $activity->id)->first();
        $this->assertNotNull($signature);
        $this->assertSame($approver->id, $signature->signer_id);
        $this->assertSame('activity_approval', $signature->metadata['stage']);
    }

    public function test_approving_a_report_records_a_digital_signature(): void
    {
        $sy = $this->schoolYear();
        $cycle = $this->cycle($sy);
        $coordinator = $this->userWith(['alp.view']);
        $cycle->update(['coordinator_id' => $coordinator->id]);
        $report = AlpReport::create([
            'alp_program_cycle_id' => $cycle->id, 'report_type' => 'adviser_evaluation', 'period' => 'Year-end',
            'data' => ['narrative' => 'x'], 'status' => 'submitted',
        ]);

        $this->actingAs($coordinator)
            ->post(route('alp.reports.approve', [$cycle->id, $report->id]), ['pin' => '123456'])
            ->assertRedirect();

        $signature = DigitalSignature::where('signable_type', AlpReport::class)->where('signable_id', $report->id)->first();
        $this->assertNotNull($signature);
        $this->assertSame($coordinator->id, $signature->signer_id);
        $this->assertSame('report_review', $signature->metadata['stage']);
    }

    public function test_alp_cycle_verify_page_lists_the_accreditation_signatures(): void
    {
        $sy = $this->schoolYear();
        $cycle = $this->cycle($sy);
        $actor = $this->userWith(['alp.manage']);
        app(\App\Services\DigitalSignatureService::class)->sign(
            $actor, AlpProgramCycle::class, $cycle->id, 'ALP Robotics Club - accredited',
            'content-hash', ['stage' => 'campus_director'],
        );

        $this->get(route('document.verify.doc', ['type' => 'alp-cycle', 'id' => $cycle->id]))
            ->assertOk()
            ->assertSee('Campus Director')
            ->assertSee($actor->name);
    }

    public function test_verify_page_for_a_nonexistent_alp_cycle_returns_404(): void
    {
        $this->get(route('document.verify.doc', ['type' => 'alp-cycle', 'id' => 999999]))->assertNotFound();
    }

    public function test_verify_page_rejects_an_unregistered_alp_type(): void
    {
        $this->get(route('document.verify.doc', ['type' => 'alp-not-a-real-type', 'id' => 1]))->assertNotFound();
    }
}
