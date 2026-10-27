<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveCancellationTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $leaveType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leaveType = LeaveType::create([
            'code'                        => 'VL',
            'name'                        => 'Vacation Leave',
            'days_per_year'               => 15,
            'is_creditable'               => true,
            'is_deductible'               => true,
            'requires_approval'           => false,
            'with_pay'                    => true,
            'applicable_employment_types' => ['permanent'],
            'is_active'                   => true,
        ]);
    }

    /** @return array{0: User, 1: User, 2: Division} [chief, employee, division] */
    private function divisionWithChief(): array
    {
        $chief = User::factory()->create();
        $division = Division::create([
            'division_name'     => 'Test Division '.uniqid(),
            'acronym'           => 'TD',
            'division_chief_id' => $chief->id,
            'status'            => 'active',
        ]);
        $employee = User::factory()->create(['division_id' => $division->id]);

        return [$chief, $employee, $division];
    }

    private function makeApplication(int $userId, array $overrides = []): LeaveApplication
    {
        return LeaveApplication::create(array_merge([
            'user_id'       => $userId,
            'leave_type_id' => $this->leaveType->id,
            'date_from'     => now()->addDays(10)->toDateString(),
            'date_to'       => now()->addDays(10)->toDateString(),
            'dates'         => [now()->addDays(10)->toDateString()],
            'days_applied'  => 1,
            'status'        => 'forwarded',
        ], $overrides));
    }

    private function grantForce(User $user): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.leave.cancel.force'],
            ['module' => 'HR', 'description' => 'force cancel'],
        );
        $role = Role::create(['name' => 'Force Canceller '.uniqid()]);
        $role->permissions()->attach($permission);
        $user->roles()->attach($role);
    }

    public function test_owner_can_request_cancellation_creates_pending_state(): void
    {
        [, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id);

        $this->actingAs($employee)
            ->post(route('hr.leave.cancel.request', $application), ['reason' => 'Change of plans again'])
            ->assertRedirect();

        $application->refresh();
        $this->assertSame('forwarded', $application->status);
        $this->assertSame('pending', $application->cancellation_status);
        $this->assertSame($employee->id, $application->cancellation_requested_by);
        $this->assertSame('Change of plans again', $application->cancellation_reason);
    }

    public function test_non_owner_without_force_permission_cannot_request_cancellation(): void
    {
        [, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->post(route('hr.leave.cancel.request', $application), ['reason' => 'Plans have changed'])
            ->assertStatus(403);

        $this->assertNull($application->fresh()->cancellation_status);
    }

    public function test_requesting_cancellation_without_a_proper_reason_is_rejected(): void
    {
        [, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id);

        foreach ([[], ['reason' => ''], ['reason' => 'too short']] as $payload) {
            $this->actingAs($employee)
                ->post(route('hr.leave.cancel.request', $application), $payload)
                ->assertSessionHasErrors('reason');
        }

        $this->assertNull($application->fresh()->cancellation_status);
    }

    public function test_approving_cancellation_without_remarks_is_rejected(): void
    {
        [$chief, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($chief)
            ->post(route('hr.leave.cancel.decide', $application), ['action' => 'approve'])
            ->assertSessionHasErrors('remarks');

        $this->assertSame('pending', $application->fresh()->cancellation_status);
    }

    public function test_owner_can_withdraw_pending_cancellation(): void
    {
        [, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($employee)
            ->post(route('hr.leave.cancel.withdraw', $application))
            ->assertRedirect();

        $application->refresh();
        $this->assertNull($application->cancellation_status);
        $this->assertNull($application->cancellation_requested_by);
        $this->assertSame('forwarded', $application->status);
    }

    public function test_division_chief_can_approve_cancellation(): void
    {
        [$chief, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($chief)
            ->post(route('hr.leave.cancel.decide', $application), ['action' => 'approve', 'remarks' => 'Approved after review'])
            ->assertRedirect();

        $application->refresh();
        $this->assertSame('cancelled', $application->status);
        $this->assertSame('approved', $application->cancellation_status);
        $this->assertSame($chief->id, $application->cancellation_decided_by);
    }

    public function test_division_chief_can_reject_cancellation_leaving_application_active(): void
    {
        [$chief, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($chief)
            ->post(route('hr.leave.cancel.decide', $application), ['action' => 'reject', 'remarks' => 'Still needed on campus'])
            ->assertRedirect();

        $application->refresh();
        $this->assertSame('forwarded', $application->status);
        $this->assertSame('rejected', $application->cancellation_status);
        $this->assertSame('Still needed on campus', $application->cancellation_decision_remarks);
    }

    public function test_division_chief_of_a_different_division_cannot_decide(): void
    {
        [, $employee] = $this->divisionWithChief();
        [$otherChief] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($otherChief)
            ->post(route('hr.leave.cancel.decide', $application), ['action' => 'approve', 'remarks' => 'Approved after review'])
            ->assertStatus(403);

        $this->assertSame('pending', $application->fresh()->cancellation_status);
    }

    public function test_applicant_cannot_decide_their_own_cancellation_even_as_division_chief(): void
    {
        $chief = User::factory()->create();
        $division = Division::create([
            'division_name'     => 'Self Division '.uniqid(),
            'acronym'           => 'SD',
            'division_chief_id' => $chief->id,
            'status'            => 'active',
        ]);
        $chief->update(['division_id' => $division->id]);
        $application = $this->makeApplication($chief->id, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $chief->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($chief)
            ->post(route('hr.leave.cancel.decide', $application), ['action' => 'approve', 'remarks' => 'Approved after review'])
            ->assertStatus(403);

        $this->assertSame('pending', $application->fresh()->cancellation_status);
    }

    public function test_administrator_or_hr_force_cancel_bypasses_approval_and_skips_pending_state(): void
    {
        [, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id);
        $hrOfficer = User::factory()->create();
        $this->grantForce($hrOfficer);

        $this->actingAs($hrOfficer)
            ->post(route('hr.leave.cancel.request', $application), ['reason' => 'Duplicate filing of leave'])
            ->assertRedirect();

        $application->refresh();
        $this->assertSame('cancelled', $application->status);
        $this->assertSame('approved', $application->cancellation_status);
        $this->assertSame($hrOfficer->id, $application->cancellation_decided_by);
    }

    public function test_cannot_request_cancellation_twice_while_one_is_pending(): void
    {
        [, $employee] = $this->divisionWithChief();
        $application = $this->makeApplication($employee->id, [
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $employee->id,
            'cancellation_requested_at' => now(),
        ]);

        $this->actingAs($employee)
            ->post(route('hr.leave.cancel.request', $application), ['reason' => 'Plans have changed'])
            ->assertRedirect();

        // Still pending, not duplicated/overwritten with a fresh timestamp reset.
        $this->assertSame('pending', $application->fresh()->cancellation_status);
    }
}
