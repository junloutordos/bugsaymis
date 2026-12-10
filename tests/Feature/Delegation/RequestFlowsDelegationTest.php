<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\Division;
use App\Models\FacilityRequest;
use App\Models\Permission;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\WorkRequest;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

/** Facility, Work and Service requests: a delegate approves or declines a Division Chief's items as themselves. */
class RequestFlowsDelegationTest extends TestCase
{
    use AssumesSignerPin, DelegationFixtures, RefreshDatabase;

    private User $chief;
    private User $delegate;
    private User $requester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['facility_requests', 'work_requests', 'service_requests']]);

        $this->chief = $this->approver();
        $this->chief->roles()->first()->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'facilities.dc-approve'], ['module' => 'facilities'])->id]);
        $this->chief = $this->chief->fresh();
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->requester = $this->emp(['division_id' => $division->id]);
        $this->delegate = $this->emp();

        $r = $this->acceptedRequest($this->chief, $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    /** @return array<string,array{0:string,1:\Closure}> */
    private function items(): array
    {
        return [
            'facility_requests' => ['facility_requests', fn () => FacilityRequest::create(['requestor_id' => $this->requester->id, 'activity' => 'Meeting', 'status' => 'Pending', 'date_filed' => now()])],
            'work_requests' => ['work_requests', fn () => WorkRequest::create(['issue' => 'Aircon', 'description' => 'Warm', 'status' => 'Pending', 'requester_id' => $this->requester->id, 'division_chief_id' => $this->chief->id, 'requires_pre_repair_inspection' => false])],
            'service_requests' => ['service_requests', fn () => ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'Test', 'status' => 'Pending', 'requestor_id' => $this->requester->id])],
        ];
    }

    public function test_delegate_approves_each_flow_as_themselves_and_it_is_ledgered(): void
    {
        foreach ($this->items() as [$type, $make]) {
            $item = $make();

            $this->actingAs($this->delegate)->postJson("/inbox/{$type}/{$item->id}/approve");

            $this->assertNotSame('Pending', $item->fresh()->status, "$type was not approved");
            $this->assertDatabaseMissing('digital_signatures', ['signer_id' => $this->chief->id]);
        }
        $this->assertSame(3, DelegationAction::where('delegate_id', $this->delegate->id)->where('action', 'approved')->count());
        $this->assertDatabaseHas('digital_signatures', ['signer_id' => $this->delegate->id]);
    }

    public function test_delegate_declines_each_flow(): void
    {
        foreach ($this->items() as [$type, $make]) {
            $item = $make();

            $this->actingAs($this->delegate)->postJson("/inbox/{$type}/{$item->id}/decline", ['reason' => 'Not now']);

            $this->assertNotSame('Pending', $item->fresh()->status, "$type was not declined");
        }
        $this->assertSame(3, DelegationAction::where('action', 'declined')->count());
    }

    public function test_an_uncovered_person_is_refused_on_each_flow(): void
    {
        foreach ($this->items() as [$type, $make]) {
            $item = $make();

            $this->actingAs($this->emp())->postJson("/inbox/{$type}/{$item->id}/approve")->assertForbidden();
            $this->assertSame('Pending', $item->fresh()->status);
        }
    }
}
