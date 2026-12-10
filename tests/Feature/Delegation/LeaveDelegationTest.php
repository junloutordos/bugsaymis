<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

class LeaveDelegationTest extends TestCase
{
    use AssumesSignerPin, DelegationFixtures, RefreshDatabase;

    private User $chief;
    private User $delegate;
    private User $applicant;
    private LeaveType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['leave_applications']]);

        $this->chief = $this->approver();
        $this->chief->roles()->first()->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'hr.leave.approve'], ['module' => 'HR', 'description' => 'x'])->id]);
        $this->chief = $this->chief->fresh();
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->chief->update(['division_id' => $division->id]);
        $this->applicant = $this->emp(['division_id' => $division->id]);
        $this->delegate = $this->emp();
        $this->type = LeaveType::create(['code' => 'FL', 'name' => 'Force Leave', 'days_per_year' => 5, 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => false, 'with_pay' => true, 'applicable_employment_types' => ['permanent'], 'is_active' => true]);

        $r = $this->acceptedRequest($this->chief, $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    private function leave(User $applicant, string $status = 'hr_verified'): LeaveApplication
    {
        return LeaveApplication::create([
            'user_id' => $applicant->id, 'leave_type_id' => $this->type->id, 'date_from' => now()->addDays(10)->toDateString(),
            'date_to' => now()->addDays(10)->toDateString(), 'dates' => [now()->addDays(10)->toDateString()], 'days_applied' => 1, 'status' => $status,
        ]);
    }

    public function test_delegate_forwards_the_chiefs_leave_as_themselves(): void
    {
        $leave = $this->leave($this->applicant);

        $this->actingAs($this->delegate)->postJson("/inbox/leave_applications/{$leave->id}/approve");

        $this->assertSame('forwarded', $leave->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', ['signer_id' => $this->delegate->id]);
        $this->assertDatabaseMissing('digital_signatures', ['signer_id' => $this->chief->id]);
        $this->assertSame(1, DelegationAction::where('delegate_id', $this->delegate->id)->where('action', 'approved')->count());
    }

    public function test_delegate_declines_it(): void
    {
        $leave = $this->leave($this->applicant);

        $this->actingAs($this->delegate)->postJson("/inbox/leave_applications/{$leave->id}/decline", ['reason' => 'Short staffed']);

        $this->assertSame('rejected', $leave->fresh()->status);
        $this->assertSame(1, DelegationAction::where('action', 'declined')->count());
    }

    public function test_delegate_cannot_act_on_their_own_leave_or_the_delegators(): void
    {
        $own = $this->leave($this->delegate);
        $this->actingAs($this->delegate)->postJson("/inbox/leave_applications/{$own->id}/approve")->assertForbidden();

        $chiefs = $this->leave($this->chief);
        $this->actingAs($this->delegate)->postJson("/inbox/leave_applications/{$chiefs->id}/approve")->assertForbidden();
        $this->assertSame('hr_verified', $chiefs->fresh()->status);
    }

    public function test_an_uncovered_person_is_refused(): void
    {
        $leave = $this->leave($this->applicant);

        $this->actingAs($this->emp())->postJson("/inbox/leave_applications/{$leave->id}/approve")->assertForbidden();
    }
}
