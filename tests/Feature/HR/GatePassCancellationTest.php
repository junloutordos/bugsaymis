<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GatePassCancellationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: User, 2: Division} [chief, employee, division] */
    private function divisionWithChief(): array
    {
        $chief = User::factory()->create(['badge_id' => (string) random_int(10000, 99999)]);
        $this->grantPermissions($chief, ['hr.gatepass.view', 'hr.gatepass.approve']);

        $division = Division::create([
            'division_name'     => 'Test Division '.uniqid(),
            'acronym'           => 'TD',
            'division_chief_id' => $chief->id,
            'status'            => 'active',
        ]);
        $employee = User::factory()->create([
            'division_id' => $division->id,
            'badge_id'    => (string) random_int(10000, 99999),
        ]);
        $this->grantPermissions($employee, ['hr.gatepass.view']);

        return [$chief, $employee, $division];
    }

    private function grantPermissions(User $user, array $permissionNames): void
    {
        $role = Role::create(['name' => 'GP Test '.uniqid()]);
        foreach ($permissionNames as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name]);
            $role->permissions()->attach($permission);
        }
        $user->roles()->attach($role);
    }

    private function makeGatePass(User $employee, array $overrides = []): GatePass
    {
        return GatePass::create(array_merge([
            'controlno'           => 'GP-'.uniqid(),
            'badgeNumber'         => (int) $employee->badge_id,
            'gatepass_type'       => 'Official Business',
            'gatepass_timeout'    => '08:00',
            'gatepass_timein'     => '17:00',
            'gatepass_date'       => now()->addDay()->toDateString(),
            'destination'         => 'DepEd Caraga',
            'purpose'             => 'Submit report',
            'date_time_approved'  => '',
            'actual_timeout'      => '',
            'actual_timein'       => '',
            'time_consumed'       => '',
            'status'              => 'OCD Approved',
        ], $overrides));
    }

    private function grantForce(User $user): void
    {
        $this->grantPermissions($user, ['hr.gatepass.view', 'hr.gatepass.cancel.force']);
    }

    public function test_owner_can_request_cancellation_creates_pending_state(): void
    {
        [, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee);

        $this->actingAs($employee)
            ->post(route('gatepass.cancel.request', $gatepass->id), ['reason' => 'No longer needed today'])
            ->assertOk();

        $gatepass->refresh();
        $this->assertSame('OCD Approved', $gatepass->status);
        $this->assertSame('pending', $gatepass->cancellation_status);
        $this->assertSame($employee->id, $gatepass->cancellation_requested_by);
    }

    public function test_non_owner_without_force_permission_cannot_request_cancellation(): void
    {
        [, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee);
        $stranger = User::factory()->create(['badge_id' => (string) random_int(10000, 99999)]);
        $this->grantPermissions($stranger, ['hr.gatepass.view']);

        $this->actingAs($stranger)
            ->post(route('gatepass.cancel.request', $gatepass->id), ['reason' => 'Plans have changed'])
            ->assertStatus(403);

        $this->assertNull($gatepass->fresh()->cancellation_status);
    }

    public function test_requesting_cancellation_without_a_proper_reason_is_rejected(): void
    {
        [, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee);

        foreach ([[], ['reason' => ''], ['reason' => 'too short']] as $payload) {
            $this->actingAs($employee)
                ->postJson(route('gatepass.cancel.request', $gatepass->id), $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors('reason');
        }

        $this->assertNull($gatepass->fresh()->cancellation_status);
    }

    public function test_approving_cancellation_without_remarks_is_rejected(): void
    {
        [$chief, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($chief)
            ->postJson(route('gatepass.cancel.decide', $gatepass->id), ['action' => 'approve'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('remarks');

        $this->assertSame('pending', $gatepass->fresh()->cancellation_status);
    }

    public function test_signed_email_approval_requires_remarks(): void
    {
        [$chief, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);
        $url = \Illuminate\Support\Facades\URL::signedRoute('gatepass.cancel.approve.submit', ['id' => $gatepass->id, 'chief' => $chief->id]);

        $this->actingAs($chief)->get(\Illuminate\Support\Facades\URL::signedRoute('gatepass.cancel.approve', ['id' => $gatepass->id, 'chief' => $chief->id]))
            ->assertOk()->assertSee('remarks');
        $this->assertSame('pending', $gatepass->fresh()->cancellation_status);

        $this->actingAs($chief)->post($url, ['remarks' => 'short'])->assertSessionHasErrors('remarks');
        $this->assertSame('pending', $gatepass->fresh()->cancellation_status);

        $this->actingAs($chief)->post($url, ['remarks' => 'Approved after review'])->assertOk();
        $this->assertSame('Cancelled', $gatepass->fresh()->status);
    }

    public function test_owner_can_withdraw_pending_cancellation(): void
    {
        [, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($employee)
            ->post(route('gatepass.cancel.withdraw', $gatepass->id))
            ->assertOk();

        $gatepass->refresh();
        $this->assertNull($gatepass->cancellation_status);
        $this->assertSame('OCD Approved', $gatepass->status);
    }

    public function test_division_chief_can_approve_cancellation_and_status_becomes_cancelled(): void
    {
        [$chief, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($chief)
            ->post(route('gatepass.cancel.decide', $gatepass->id), ['action' => 'approve', 'remarks' => 'Approved after review'])
            ->assertOk();

        $gatepass->refresh();
        $this->assertSame('Cancelled', $gatepass->status);
        $this->assertSame('approved', $gatepass->cancellation_status);
        $this->assertSame($chief->id, $gatepass->cancellation_decided_by);
    }

    public function test_division_chief_can_reject_cancellation_leaving_gatepass_in_effect(): void
    {
        [$chief, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($chief)
            ->post(route('gatepass.cancel.decide', $gatepass->id), ['action' => 'reject', 'remarks' => 'Still on duty today'])
            ->assertOk();

        $gatepass->refresh();
        $this->assertSame('OCD Approved', $gatepass->status);
        $this->assertSame('rejected', $gatepass->cancellation_status);
    }

    public function test_division_chief_of_a_different_division_cannot_decide(): void
    {
        [, $employee] = $this->divisionWithChief();
        [$otherChief] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($otherChief)
            ->post(route('gatepass.cancel.decide', $gatepass->id), ['action' => 'approve', 'remarks' => 'Approved after review'])
            ->assertStatus(403);

        $this->assertSame('pending', $gatepass->fresh()->cancellation_status);
    }

    public function test_requester_cannot_decide_their_own_cancellation_via_signed_link(): void
    {
        $chief = User::factory()->create(['badge_id' => (string) random_int(10000, 99999)]);
        $division = Division::create([
            'division_name'     => 'Self Division '.uniqid(),
            'acronym'           => 'SD',
            'division_chief_id' => $chief->id,
            'status'            => 'active',
        ]);
        $chief->update(['division_id' => $division->id]);
        $gatepass = $this->makeGatePass($chief, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $chief->id,
            'cancellation_requested_at' => now(),
        ]);

        // The whole gatepass route group requires auth — a Division Chief
        // clicking the emailed signed link is expected to already be logged in.
        $url = \Illuminate\Support\Facades\URL::signedRoute('gatepass.cancel.approve.submit', ['id' => $gatepass->id, 'chief' => $chief->id]);

        $this->actingAs($chief)->post($url, ['remarks' => 'Approved after review'])->assertStatus(403);
        $this->assertSame('pending', $gatepass->fresh()->cancellation_status);
    }

    public function test_administrator_or_hr_force_cancel_bypasses_approval(): void
    {
        [, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee);
        $hrOfficer = User::factory()->create(['badge_id' => (string) random_int(10000, 99999)]);
        $this->grantForce($hrOfficer);

        $this->actingAs($hrOfficer)
            ->post(route('gatepass.cancel.request', $gatepass->id), ['reason' => 'Duplicate filing of pass'])
            ->assertOk();

        $gatepass->refresh();
        $this->assertSame('Cancelled', $gatepass->status);
        $this->assertSame('approved', $gatepass->cancellation_status);
        $this->assertSame($hrOfficer->id, $gatepass->cancellation_decided_by);
    }

    public function test_pending_gatepass_cannot_be_hard_deleted_by_non_administrator(): void
    {
        [, $employee] = $this->divisionWithChief();
        $gatepass = $this->makeGatePass($employee, ['status' => 'Pending']);

        $this->actingAs($employee)
            ->delete(route('gatepass.destroy', $gatepass->id))
            ->assertStatus(403);

        $this->assertNotNull($gatepass->fresh());
    }
}
