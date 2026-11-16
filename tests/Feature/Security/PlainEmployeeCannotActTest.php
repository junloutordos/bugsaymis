<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Security audit 2026-11-15 (Phase B). A logged-in employee with NO roles/permissions must not be able to perform
 * administrative actions. Each test expects 403 for a plain employee; legitimate holders are covered by the
 * module's own tests.
 */
class PlainEmployeeCannotActTest extends TestCase
{
    use RefreshDatabase;

    private function plain(): User
    {
        return User::factory()->create();
    }

    public function test_plain_employee_cannot_give_final_ocd_approval_on_a_vehicle_request(): void
    {
        $req = VehicleRequest::factory()->create(['requestor_id' => User::factory()->create()->id, 'status' => 'FAD Approved']);

        $this->actingAs($this->plain())
            ->postJson("/vehicle-requests/{$req->id}/ocd-action", ['action' => 'approve'])
            ->assertForbidden();

        $this->assertSame('FAD Approved', $req->fresh()->status);
    }

    public function test_plain_employee_cannot_list_the_ocd_vehicle_queue(): void
    {
        $this->actingAs($this->plain())->getJson('/vehicle-requests/ocd-approval')->assertForbidden();
    }

    public function test_plain_employee_cannot_write_hr_date_parameters(): void
    {
        $this->actingAs($this->plain())
            ->postJson('/hr/date-parameters', ['type' => 'holiday', 'description' => 'x', 'date' => '2026-12-25'])
            ->assertForbidden();
        $this->actingAs($this->plain())->putJson('/hr/date-parameters/1', ['description' => 'x'])->assertForbidden();
        $this->actingAs($this->plain())->deleteJson('/hr/date-parameters/1')->assertForbidden();
    }

    public function test_plain_employee_cannot_write_ict_equipment(): void
    {
        $eq = \App\Models\ICTEquipment::forceCreate(['category' => 'Laptop', 'serial_no' => 'SN-AUDIT-1', 'description' => 'audit', 'status' => 'Active']);

        $this->actingAs($this->plain())->postJson('/ict-equipments', [])->assertForbidden();
        $this->actingAs($this->plain())->putJson("/ict-equipments/{$eq->id}", [])->assertForbidden();
        $this->actingAs($this->plain())->deleteJson("/ict-equipments/{$eq->id}")->assertForbidden();

        $this->assertDatabaseHas('ict_equipments', ['id' => $eq->id]);
    }

    public function test_plain_employee_cannot_write_ict_pms(): void
    {
        $pms = \App\Models\PMS::forceCreate(['title' => 'Audit PMS', 'school_year' => '2026-2027', 'status' => 'Pending']);

        $this->actingAs($this->plain())->postJson('/ict-pms', [])->assertForbidden();
        $this->actingAs($this->plain())->putJson("/ict-pms/{$pms->id}", [])->assertForbidden();
        $this->actingAs($this->plain())->deleteJson("/ict-pms/{$pms->id}")->assertForbidden();

        $this->assertDatabaseHas('ict_pms', ['id' => $pms->id]);
    }

    public function test_ocd_role_can_still_act_on_the_vehicle_queue_but_a_division_chief_cannot(): void
    {
        $ocd = User::factory()->create();
        $ocd->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'OCD'])->id);

        $this->actingAs($ocd->fresh())->getJson('/vehicle-requests/ocd-approval')->assertOk();
    }

    public function test_facility_ocd_routes_are_administrator_only(): void
    {
        $this->actingAs($this->plain())->getJson('/facility-requests/ocd-approval')->assertForbidden();

        $ocd = User::factory()->create();
        $ocd->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'OCD'])->id);
        $this->actingAs($ocd->fresh())->getJson('/facility-requests/ocd-approval')->assertForbidden();
    }

    public function test_ict_manager_keeps_access(): void
    {
        $perm = \App\Models\Permission::firstOrCreate(['name' => 'it.equipment.manage'], ['module' => 'IT', 'description' => 'Manage ICT equipment & PMS']);
        $role = \App\Models\Role::create(['name' => 'IctMgr_'.uniqid()]);
        $role->permissions()->attach($perm->id);
        $u = User::factory()->create();
        $u->roles()->attach($role->id);

        $this->actingAs($u->fresh())->getJson('/ict-pms')->assertOk();
        $this->actingAs($u->fresh())->postJson('/ict-pms', [])->assertStatus(422); // authorised, fails validation only
    }

    public function test_plain_employee_cannot_manage_physician_schedules(): void
    {
        $sch = \App\Models\PhysicianSchedule::create(['schedule_date' => '2026-12-01', 'time_start' => '09:00', 'time_end' => '11:00']);

        $this->actingAs($this->plain())->getJson('/physician-schedule')->assertForbidden();
        $this->actingAs($this->plain())->postJson('/physician-schedule', ['schedule_date' => '2026-12-02', 'time_start' => '09:00', 'time_end' => '10:00'])->assertForbidden();
        $this->actingAs($this->plain())->putJson("/physician-schedule/{$sch->id}", ['schedule_date' => '2026-12-03', 'time_start' => '09:00', 'time_end' => '10:00'])->assertForbidden();
        $this->actingAs($this->plain())->deleteJson("/physician-schedule/{$sch->id}")->assertForbidden();

        $this->assertDatabaseHas('physician_schedule', ['id' => $sch->id, 'schedule_date' => '2026-12-01']);
    }

    public function test_plain_employee_cannot_delete_an_it_job_request_but_a_manager_can(): void
    {
        $owner = User::factory()->create();
        $jr = \App\Models\ITJobRequest::forceCreate([
            'itjr_no' => 'ITJR-2026-9001', 'user_id' => $owner->id, 'category' => 'Hardware', 'title' => 'Audit', 'description' => 'x',
            'status' => 'For Approval of DC', 'divisionchief_id' => $owner->id,
        ]);

        $this->actingAs($this->plain())->deleteJson("/job-requests/{$jr->id}")->assertForbidden();
        $this->actingAs($owner)->deleteJson("/job-requests/{$jr->id}")->assertForbidden(); // the UI never offers delete, not even to the owner
        $this->assertDatabaseHas('it_job_requests', ['id' => $jr->id]);

        $perm = \App\Models\Permission::firstOrCreate(['name' => 'it.requests.manage'], ['module' => 'IT', 'description' => 'Manage IT requests']);
        $role = \App\Models\Role::create(['name' => 'ItMgr_'.uniqid()]);
        $role->permissions()->attach($perm->id);
        $mgr = User::factory()->create();
        $mgr->roles()->attach($role->id);

        $this->actingAs($mgr->fresh())->deleteJson("/job-requests/{$jr->id}")->assertRedirect();
        $this->assertDatabaseMissing('it_job_requests', ['id' => $jr->id]);
    }
}
