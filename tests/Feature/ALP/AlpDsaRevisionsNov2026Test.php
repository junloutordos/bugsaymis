<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlpDsaRevisionsNov2026Test extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private function userWith(array $perms): User
    {
        $role = Role::create(['name' => 'AlpT_'.uniqid()]);
        foreach ($perms as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name])->id);
        }
        $user = User::factory()->create();
        $user->forceFill(['signature_pin' => \Illuminate\Support\Facades\Hash::make('123456')])->save();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function cycle(string $status = 'draft', ?User $adviser = null): AlpProgramCycle
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Robotics Club', 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => $status, 'adviser_id' => $adviser?->id]);
    }

    private function payload(array $o = []): array
    {
        return array_merge([
            'title' => 'Orientation', 'activity_type' => 'regular', 'semester' => '1st', 'start_date' => '2026-09-25', 'end_date' => '2026-09-25',
            'learning_outcomes' => 'Leadership', 'target_participants' => 'Members', 'venue' => 'Gym', 'is_off_campus' => false,
            'risk_level' => 'low', 'risk_data' => ['emergency_plan' => 'Evacuate', 'responsible_person' => 'Adviser'], 'consent_required' => true,
        ], $o);
    }

    public function test_adviser_can_plan_activities_before_accreditation_and_one_after_another(): void
    {
        $adviser = $this->userWith(['alp.view', 'alp.advise']);
        foreach (['draft', 'pending_coordinator', 'returned'] as $status) {
            $cycle = $this->cycle($status, $adviser);
            $this->actingAs($adviser)->post(route('alp.activities.store', $cycle), $this->payload(['title' => 'One']))->assertSessionHasNoErrors();
            $this->actingAs($adviser)->post(route('alp.activities.store', $cycle), $this->payload(['title' => 'Two', 'semester' => '2nd']))->assertSessionHasNoErrors();
            $this->assertSame(2, $cycle->activities()->count());
            \DB::table('alp_program_cycles')->where('id', $cycle->id)->delete();
            \DB::table('school_years')->delete();
        }
    }

    public function test_unassigned_faculty_cannot_plan_and_submit_all_requires_accreditation(): void
    {
        $adviser = $this->userWith(['alp.view', 'alp.advise']);
        $other = $this->userWith(['alp.view', 'alp.advise']);
        $cycle = $this->cycle('draft', $adviser);
        $this->actingAs($other)->post(route('alp.activities.store', $cycle), $this->payload())->assertForbidden();
        $this->actingAs($adviser)->post(route('alp.activities.submit-all', $cycle))->assertStatus(422);
    }

    public function test_submit_all_drafts_and_delete_for_accredited_cycle(): void
    {
        $adviser = $this->userWith(['alp.view', 'alp.advise']);
        $cycle = $this->cycle('accredited', $adviser);
        $a = $cycle->activities()->create($this->payload(['consent_required' => false, 'start_date' => '2026-09-25', 'end_date' => '2026-09-25']));
        $b = $cycle->activities()->create($this->payload(['title' => 'Bad', 'risk_data' => [], 'consent_required' => false]));
        $this->actingAs($adviser)->post(route('alp.activities.submit-all', $cycle))->assertRedirect();
        $this->assertSame('submitted', $a->fresh()->status);
        $this->assertSame('draft', $b->fresh()->status);
        $this->actingAs($adviser)->delete(route('alp.activities.destroy', [$cycle, $a]))->assertStatus(422);
        $this->actingAs($adviser)->delete(route('alp.activities.destroy', [$cycle, $b]))->assertRedirect();
        $this->assertNull(AlpActivity::find($b->id));
    }

    public function test_calendar_summary_pdf_collates_all_programs(): void
    {
        $user = $this->userWith(['alp.view', 'alp.coordinate']);
        $cycle = $this->cycle('draft');
        $cycle->activities()->create($this->payload());
        $this->actingAs($user)->get(route('alp.calendar.summary.pdf', ['school_year_id' => $cycle->school_year_id, 'semester' => '1st']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_registrar_remark_options_drive_certification(): void
    {
        $registrar = $this->userWith(['alp.view', 'alp.registrar-certify']);
        $cycle = $this->cycle('pending_coordinator');
        $student = \App\Models\User::factory()->create();
        $officers = [];
        foreach (['verified_eligible' => 'certified', 'verified_ineligible' => 'returned', 'pending_verification' => 'pending'] as $remark => $status) {
            $member = AlpMembership::forceCreate(['alp_program_cycle_id' => $cycle->id, 'school_year_id' => $cycle->school_year_id, 'student_id' => $student->id + count($officers), 'status' => 'active']);
            $officer = AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $member->id, 'position' => 'Officer '.$remark, 'registrar_status' => 'pending']);
            $this->actingAs($registrar)->post(route('alp.officers.certify', [$cycle, $officer]), ['pin' => '123456', 'remark' => $remark])->assertSessionHasNoErrors();
            $officer->refresh();
            $this->assertSame($status, $officer->registrar_status, $remark);
            $this->assertSame($remark, $officer->registrar_remark);
            $officers[] = $officer;
        }
        $this->actingAs($registrar)->post(route('alp.officers.certify', [$cycle, $officers[0]]), ['remark' => 'bogus'])->assertSessionHasErrors('remark');
    }

    public function test_editor_config_gives_official_order_labels_and_risk_radios(): void
    {
        $svc = app(AlpComplianceService::class);
        $this->assertSame(['date', 'background', 'purpose', 'membership_information', 'commitment', 'closing'], $svc->fieldOrder('application'));
        $this->assertSame(['date', 'introduction', 'purpose', 'closing'], $svc->fieldOrder('adviser_acceptance'));
        $this->assertSame(['low', 'medium', 'high'], array_column(AlpComplianceService::RADIO_FIELDS['risk_plan']['risk_level'], 'value'));
        $this->assertSame('Closing statement', AlpComplianceService::FIELD_META['adviser_acceptance']['closing']['label']);
    }
}
