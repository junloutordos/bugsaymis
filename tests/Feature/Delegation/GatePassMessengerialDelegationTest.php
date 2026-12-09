<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\Division;
use App\Models\GatePass;
use App\Models\MessengerialRequest;
use App\Models\Permission;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

class GatePassMessengerialDelegationTest extends TestCase
{
    use AssumesSignerPin, DelegationFixtures, RefreshDatabase;

    private User $chief;
    private User $delegate;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['gate_passes', 'messengerial_requests']]);

        $this->chief = $this->approver();
        $role = $this->chief->roles()->first();
        foreach (['hr.gatepass.view', 'hr.gatepass.approve', 'messengerial.dc-approve'] as $name) {
            $role->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id);
        }
        $this->chief = $this->chief->fresh();
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->employee = $this->emp(['division_id' => $division->id, 'badge_id' => '52002']);
        $this->delegate = $this->emp(['badge_id' => '52003']);

        $r = $this->acceptedRequest($this->chief, $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    private function pass(User $owner): GatePass
    {
        return GatePass::create([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $owner->badge_id, 'gatepass_type' => 'Official Business',
            'gatepass_timeout' => '08:00', 'gatepass_timein' => '17:00', 'gatepass_date' => now()->addDay()->toDateString(),
            'destination' => 'DepEd', 'purpose' => 'Report', 'date_time_approved' => '', 'actual_timeout' => '', 'actual_timein' => '',
            'time_consumed' => '', 'status' => 'Pending',
        ]);
    }

    private function messenger(): MessengerialRequest
    {
        return MessengerialRequest::create(['user_id' => $this->employee->id, 'requestor' => 'X', 'unit' => 'TD', 'purpose' => 'Docs', 'destination' => 'Butuan', 'status' => 'Pending Division Chief Approval', 'division_chief_id' => $this->chief->id, 'reference_no' => 'MSG-T-'.uniqid()]);
    }

    public function test_delegate_approves_the_chiefs_gate_pass_as_themselves(): void
    {
        $gp = $this->pass($this->employee);

        $this->actingAs($this->delegate)->postJson("/inbox/gate_passes/{$gp->id}/approve");

        $this->assertSame('Approved', $gp->fresh()->status);
        $this->assertSame(1, DelegationAction::where('delegate_id', $this->delegate->id)->where('action', 'approved')->count());
    }

    public function test_delegate_cannot_approve_their_own_gate_pass(): void
    {
        $gp = $this->pass($this->delegate);

        $this->actingAs($this->delegate)->postJson("/inbox/gate_passes/{$gp->id}/approve")->assertForbidden();
        $this->assertSame('Pending', $gp->fresh()->status);
    }

    public function test_an_uncovered_person_cannot_approve_a_gate_pass(): void
    {
        $gp = $this->pass($this->employee);

        $this->actingAs($this->emp())->postJson("/inbox/gate_passes/{$gp->id}/approve")->assertForbidden();
    }

    public function test_delegate_approves_and_declines_messengerial_requests(): void
    {
        $a = $this->messenger();
        $this->actingAs($this->delegate)->postJson("/inbox/messengerial_requests/{$a->id}/approve");
        $this->assertSame('Approved', $a->fresh()->status);

        $b = $this->messenger();
        $this->actingAs($this->delegate)->postJson("/inbox/messengerial_requests/{$b->id}/decline", ['reason' => 'No']);
        $this->assertNotSame('Pending', $b->fresh()->status);
        $this->assertSame(2, DelegationAction::where('delegate_id', $this->delegate->id)->count());
    }

    public function test_a_delegate_cannot_approve_the_delegators_own_gate_pass(): void
    {
        $this->chief->update(['badge_id' => '52001', 'division_id' => Division::where('division_chief_id', $this->chief->id)->value('id')]);
        $gp = $this->pass($this->chief);

        $this->actingAs($this->delegate)->postJson("/inbox/gate_passes/{$gp->id}/approve")->assertForbidden();
        $this->assertSame('Pending', $gp->fresh()->status);
    }

    public function test_delegated_ocd_authority_cannot_edit_other_gate_pass_fields_through_the_inbox(): void
    {
        $ocd = $this->emp();
        $ocd->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'OCD']));
        $second = $this->emp(['badge_id' => '52004']);
        $r = $this->acceptedRequest($ocd->fresh(), $second, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
        $gp = $this->pass($this->employee);

        $this->actingAs($second)->postJson("/inbox/gate_passes/{$gp->id}/approve", ['destination' => 'Elsewhere', 'actual_timeout' => '09:00']);

        $fresh = $gp->fresh();
        $this->assertSame('DepEd', $fresh->destination);
        $this->assertSame('', (string) $fresh->actual_timeout);
    }
}
