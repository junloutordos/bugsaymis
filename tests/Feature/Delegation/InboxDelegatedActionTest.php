<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

/** A delegate approves a Division Chief's vehicle request in the Approvals Inbox, as themselves. */
class InboxDelegatedActionTest extends TestCase
{
    use AssumesSignerPin, DelegationFixtures, RefreshDatabase;

    private User $chief;
    private User $delegate;
    private VehicleRequest $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['vehicle_requests']]);

        $this->chief = $this->approver();
        $this->chief->roles()->first()->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'vehicles.dc-approve'], ['module' => 'vehicles'])->id]);
        $this->chief = $this->chief->fresh();
        $this->delegate = $this->emp();
        $this->vehicle = VehicleRequest::factory()->create(['requestor_id' => $this->emp()->id, 'division_chief_id' => $this->chief->id, 'status' => 'Pending']);
    }

    private function inForce(?User $delegator = null, ?User $delegate = null)
    {
        $r = $this->acceptedRequest($delegator ?? $this->chief, $delegate ?? $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);

        return $r->fresh();
    }

    private function approve(User $as, ?VehicleRequest $v = null)
    {
        $v ??= $this->vehicle;

        return $this->actingAs($as)->postJson("/inbox/vehicle_requests/{$v->id}/approve");
    }

    public function test_delegate_approves_as_themselves_and_it_is_ledgered(): void
    {
        $r = $this->inForce();

        $this->approve($this->delegate);

        $this->assertSame('Pending FAD Approval', $this->vehicle->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', ['signer_id' => $this->delegate->id]);
        $this->assertDatabaseMissing('digital_signatures', ['signer_id' => $this->chief->id]);
        $row = DelegationAction::where('delegation_id', $r->delegation_id)->first();
        $this->assertSame($this->delegate->id, $row->delegate_id);
        $this->assertSame($this->chief->id, $row->delegator_id);
        $this->assertSame('approved', $row->action);
    }

    public function test_the_chief_still_approves_as_themselves_unrecorded(): void
    {
        $r = $this->inForce();

        $this->approve($this->chief);

        $this->assertSame('Pending FAD Approval', $this->vehicle->fresh()->status);
        $this->assertSame(0, DelegationAction::where('delegation_id', $r->delegation_id)->count());
    }

    public function test_someone_not_covered_is_refused(): void
    {
        $this->inForce();

        $this->approve($this->emp())->assertForbidden();
        $this->assertSame('Pending', $this->vehicle->fresh()->status);
    }

    public function test_a_type_not_honoured_yet_is_refused(): void
    {
        $this->inForce();
        config(['delegation.honoured_types' => []]);

        $this->approve($this->delegate)->assertForbidden();
    }

    public function test_the_delegate_cannot_decide_their_own_request(): void
    {
        $this->inForce();
        $own = VehicleRequest::factory()->create(['requestor_id' => $this->delegate->id, 'division_chief_id' => $this->chief->id, 'status' => 'Pending']);

        $this->approve($this->delegate, $own)->assertForbidden();
    }

    public function test_a_revoked_delegation_stops_working(): void
    {
        $r = $this->inForce();
        app(DelegationRequestService::class)->revoke($this->admin(), $r, 'Back early');

        $this->approve($this->delegate)->assertForbidden();
    }

    public function test_decline_is_gated_the_same_way(): void
    {
        $this->inForce();

        $this->actingAs($this->emp())->postJson("/inbox/vehicle_requests/{$this->vehicle->id}/decline", ['reason' => 'No'])->assertForbidden();
        $this->actingAs($this->delegate)->postJson("/inbox/vehicle_requests/{$this->vehicle->id}/decline", ['reason' => 'No']);
        $this->assertSame('Declined', $this->vehicle->fresh()->status);
        $this->assertSame(1, DelegationAction::count());
    }
}
