<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\Division;
use App\Models\GatePass;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

/** A delegate decides a Division Chief's leave and gate pass cancellation requests. */
class CancellationDelegationTest extends TestCase
{
    use AssumesSignerPin, DelegationFixtures, RefreshDatabase;

    private User $chief;
    private User $delegate;
    private User $employee;
    private LeaveType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['leave_cancellations', 'gate_pass_cancellations']]);

        $this->chief = $this->approver();
        $this->chief->roles()->first()->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'hr.leave.approve'], ['module' => 'HR', 'description' => 'x'])->id]);
        $this->chief = $this->chief->fresh();
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->chief->update(['division_id' => $division->id]);
        $this->employee = $this->emp(['division_id' => $division->id, 'badge_id' => '63002']);
        $this->delegate = $this->emp(['badge_id' => '63003']);
        $this->type = LeaveType::create(['code' => 'FL', 'name' => 'Force Leave', 'days_per_year' => 5, 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => false, 'with_pay' => true, 'applicable_employment_types' => ['permanent'], 'is_active' => true]);

        $r = $this->acceptedRequest($this->chief, $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    private function leave(User $u): LeaveApplication
    {
        return LeaveApplication::create(['user_id' => $u->id, 'leave_type_id' => $this->type->id, 'date_from' => now()->addDays(10)->toDateString(),
            'date_to' => now()->addDays(10)->toDateString(), 'dates' => [now()->addDays(10)->toDateString()], 'days_applied' => 1, 'status' => 'approved',
            'cancellation_status' => 'pending', 'cancellation_requested_by' => $u->id, 'cancellation_requested_at' => now()]);
    }

    private function pass(User $u): GatePass
    {
        return GatePass::create(['controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $u->badge_id, 'gatepass_type' => 'Official Business', 'gatepass_timeout' => '08:00',
            'gatepass_timein' => '17:00', 'gatepass_date' => now()->addDay()->toDateString(), 'destination' => 'X', 'purpose' => 'Y', 'date_time_approved' => '',
            'actual_timeout' => '', 'actual_timein' => '', 'time_consumed' => '', 'status' => 'Approved', 'cancellation_status' => 'pending',
            'cancellation_requested_by' => $u->id, 'cancellation_requested_at' => now()]);
    }

    public function test_delegate_approves_and_declines_leave_cancellations(): void
    {
        $a = $this->leave($this->employee);
        $this->actingAs($this->delegate)->postJson("/inbox/leave_cancellations/{$a->id}/approve", ['remarks' => 'Approved after review']);
        $this->assertSame('cancelled', $a->fresh()->status);
        $this->assertSame($this->delegate->id, (int) $a->fresh()->cancellation_decided_by);

        $b = $this->leave($this->employee);
        $this->actingAs($this->delegate)->postJson("/inbox/leave_cancellations/{$b->id}/decline", ['reason' => 'Needed on that day']);
        $this->assertSame('rejected', $b->fresh()->cancellation_status);
        $this->assertSame(2, DelegationAction::where('delegate_id', $this->delegate->id)->count());
    }

    public function test_delegate_decides_gate_pass_cancellations(): void
    {
        $gp = $this->pass($this->employee);

        $this->actingAs($this->delegate)->postJson("/inbox/gate_pass_cancellations/{$gp->id}/approve", ['remarks' => 'Approved after review']);

        $this->assertNotSame('pending', $gp->fresh()->cancellation_status);
        $this->assertSame(1, DelegationAction::where('delegate_id', $this->delegate->id)->count());
    }

    public function test_uncovered_person_delegate_own_and_delegator_own_are_refused(): void
    {
        $a = $this->leave($this->employee);
        $this->actingAs($this->emp())->postJson("/inbox/leave_cancellations/{$a->id}/approve", ['remarks' => 'Approved after review'])->assertForbidden();

        $own = $this->leave($this->delegate);
        $this->actingAs($this->delegate)->postJson("/inbox/leave_cancellations/{$own->id}/approve", ['remarks' => 'Approved after review'])->assertForbidden();

        $chiefs = $this->leave($this->chief);
        $this->actingAs($this->delegate)->postJson("/inbox/leave_cancellations/{$chiefs->id}/approve", ['remarks' => 'Approved after review'])->assertForbidden();
        $this->assertSame('pending', $chiefs->fresh()->cancellation_status);
    }

    public function test_delegate_sees_the_chiefs_cancellations_tagged(): void
    {
        $a = $this->leave($this->employee);

        $tab = collect((new ApprovalInboxService($this->delegate))->getPendingItems())->firstWhere('type', 'leave_cancellations');

        $this->assertSame($a->id, $tab['items'][0]['id']);
        $this->assertSame($this->chief->id, $tab['items'][0]['delegated_for']['id']);
    }
}
