<?php

namespace Tests\Feature\HR;

use App\Models\DigitalSignature;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The OCD is the Head of Agency, so nobody approves her leave. HR still certifies
 * her leave credits first; that certification approves the leave automatically.
 * Her cancellation requests are decided by HR instead of a Division Chief.
 */
class LeaveHeadOfAgencyAutoApprovalTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private User $ocd;
    private User $hr;
    private LeaveType $leaveType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ocd = User::factory()->create(['name' => 'Head Of Agency']);
        $this->ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD']));
        $this->ocd->roles()->attach($this->roleWith(['hr.leave.file']));

        $this->hr = User::factory()->create(['name' => 'HR Officer']);
        $this->hr->roles()->attach($this->roleWith(['hr.leave.approve', 'hr.leave.cancel.force', 'hr.employees.manage']));

        $this->leaveType = LeaveType::create([
            'code'                        => 'FL',
            'name'                        => 'Force Leave',
            'days_per_year'               => 5,
            'is_creditable'               => true,
            'is_deductible'               => true,
            'requires_approval'           => false,
            'with_pay'                    => true,
            'applicable_employment_types' => ['permanent'],
            'is_active'                   => true,
        ]);
    }

    public function test_ocd_filing_stays_pending_and_notifies_hr(): void
    {
        $date = now()->addDays(10)->toDateString();

        $this->actingAs($this->ocd)
            ->post(route('hr.leave.store'), [
                'leave_type_id' => $this->leaveType->id,
                'dates'         => [$date],
                'reason'        => 'Personal matter to attend to',
            ])
            ->assertRedirect(route('hr.leave.index'));

        $application = LeaveApplication::where('user_id', $this->ocd->id)->firstOrFail();
        $this->assertSame('pending', $application->status);
        $this->assertNull($application->approved_by);
        $this->assertFalse($application->is_auto_approved);

        $this->assertSame(1, $this->hr->notifications()->count(), 'HR must be notified that the leave awaits certification.');
        $this->assertSame(0, $this->ocd->notifications()->count());
    }

    public function test_hr_certification_automatically_approves_the_ocd_leave(): void
    {
        $application = $this->makeApplication($this->ocd->id);

        $this->actingAs($this->hr)
            ->post(route('hr.leave.approve', $application), [
                'stage'   => 'hr_officer',
                'action'  => 'certified',
                'remarks' => '',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $application->refresh();
        $this->assertSame('approved', $application->status);
        $this->assertSame($this->hr->id, $application->hr_officer_id);
        $this->assertSame('certified', $application->hr_officer_action);
        $this->assertSame($this->ocd->id, $application->approved_by);
        $this->assertSame('approved', $application->approval_action);
        $this->assertNotNull($application->approved_at);
        $this->assertTrue($application->is_auto_approved);
        $this->assertNull($application->division_chief_id);

        // HR's signature plus the automatic Campus Director signature; nothing left to "Re-sign".
        $stages = DigitalSignature::where('signable_type', LeaveApplication::class)
            ->where('signable_id', $application->id)
            ->get()
            ->map(fn ($s) => $s->metadata['stage'] ?? null)
            ->all();
        $this->assertContains('hr_officer', $stages);
        $this->assertContains('campus_director', $stages);

        $this->assertSame(1, $this->ocd->notifications()->count(), 'The applicant is told her leave was approved.');
        $this->assertTrue((float) $application->days_deducted >= 0);
    }

    public function test_hr_certification_of_a_regular_employee_still_waits_for_the_next_stage(): void
    {
        $employee = User::factory()->create();
        $application = $this->makeApplication($employee->id);

        $this->actingAs($this->hr)
            ->post(route('hr.leave.approve', $application), [
                'stage'   => 'hr_officer',
                'action'  => 'certified',
                'remarks' => '',
            ])
            ->assertRedirect();

        $application->refresh();
        $this->assertSame('hr_verified', $application->status);
        $this->assertNull($application->approved_by);
        $this->assertFalse($application->is_auto_approved);
    }

    public function test_hr_can_still_reject_the_ocd_leave(): void
    {
        $application = $this->makeApplication($this->ocd->id);

        $this->actingAs($this->hr)
            ->post(route('hr.leave.approve', $application), [
                'stage'   => 'hr_officer',
                'action'  => 'rejected',
                'remarks' => 'Insufficient credits',
            ])
            ->assertRedirect();

        $application->refresh();
        $this->assertSame('rejected', $application->status);
        $this->assertNull($application->approved_by);
    }

    public function test_ocd_cannot_approve_her_own_leave_by_hand(): void
    {
        $this->ocd->roles()->attach($this->roleWith(['hr.leave.approve']));
        $application = $this->makeApplication($this->ocd->id);

        $this->actingAs($this->ocd)
            ->post(route('hr.leave.approve', $application), [
                'stage'   => 'hr_officer',
                'action'  => 'certified',
                'remarks' => '',
            ])
            ->assertStatus(403);

        $this->assertSame('pending', $application->fresh()->status);
    }

    public function test_hr_decides_the_ocd_cancellation_request(): void
    {
        $application = $this->makeApplication($this->ocd->id, ['status' => 'approved', 'approved_by' => $this->ocd->id]);

        $this->actingAs($this->ocd)
            ->post(route('hr.leave.cancel.request', $application), ['reason' => 'Change of plans for the trip'])
            ->assertRedirect();
        $this->assertSame('pending', $application->fresh()->cancellation_status);

        $this->actingAs($this->hr)
            ->post(route('hr.leave.cancel.decide', $application), ['action' => 'approve', 'remarks' => 'Approved by HR'])
            ->assertRedirect();

        $application->refresh();
        $this->assertSame('cancelled', $application->status);
        $this->assertSame('approved', $application->cancellation_status);
        $this->assertSame($this->hr->id, $application->cancellation_decided_by);
    }

    public function test_someone_without_hr_cancel_rights_cannot_decide_the_ocd_cancellation(): void
    {
        $application = $this->makeApplication($this->ocd->id, [
            'status'                    => 'approved',
            'cancellation_status'       => 'pending',
            'cancellation_requested_by' => $this->ocd->id,
            'cancellation_requested_at' => now(),
        ]);
        $other = User::factory()->create();
        $other->roles()->attach($this->roleWith(['hr.leave.approve']));

        $this->actingAs($other)
            ->post(route('hr.leave.cancel.decide', $application), ['action' => 'approve', 'remarks' => 'Trying anyway here'])
            ->assertStatus(403);

        $this->assertSame('approved', $application->fresh()->status);
    }

    public function test_backfill_command_approves_certified_stuck_leaves_and_skips_pending(): void
    {
        $stuck = $this->makeApplication($this->ocd->id, [
            'status'            => 'forwarded',
            'hr_officer_id'     => $this->hr->id,
            'hr_officer_action' => 'certified',
            'hr_officer_at'     => now(),
        ]);
        $pending = $this->makeApplication($this->ocd->id);
        $employee = $this->makeApplication(User::factory()->create()->id, ['status' => 'forwarded']);

        $this->artisan('leave:approve-head-of-agency', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('forwarded', $stuck->fresh()->status, 'Dry run must not change anything.');

        $this->artisan('leave:approve-head-of-agency')->assertSuccessful();

        $stuck->refresh();
        $this->assertSame('approved', $stuck->status);
        $this->assertTrue($stuck->is_auto_approved);
        $this->assertDatabaseHas('digital_signatures', [
            'signable_type' => LeaveApplication::class,
            'signable_id'   => $stuck->id,
            'signer_id'     => $this->ocd->id,
        ]);
        $this->assertSame('pending', $pending->fresh()->status, 'Pending leaves wait for HR certification.');
        $this->assertSame('forwarded', $employee->fresh()->status, 'Other employees are untouched.');

        // Running it again is a no-op.
        $this->artisan('leave:approve-head-of-agency')->assertSuccessful();
        $this->assertSame(1, DigitalSignature::where('signable_id', $stuck->id)->count());
    }

    private function makeApplication(int $userId, array $overrides = []): LeaveApplication
    {
        $date = now()->addDays(10)->toDateString();

        return LeaveApplication::create(array_merge([
            'user_id'       => $userId,
            'leave_type_id' => $this->leaveType->id,
            'date_from'     => $date,
            'date_to'       => $date,
            'dates'         => [$date],
            'days_applied'  => 1,
            'status'        => 'pending',
        ], $overrides));
    }

    /** @param string[] $permissions */
    private function roleWith(array $permissions): Role
    {
        $role = Role::create(['name' => 'Leave Test '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(
                ['name' => $name],
                ['module' => 'HR', 'description' => $name],
            ));
        }

        return $role;
    }
}
