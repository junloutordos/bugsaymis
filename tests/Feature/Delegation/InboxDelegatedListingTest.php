<?php

namespace Tests\Feature\Delegation;

use App\Models\Permission;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Services\ApprovalInboxService;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class InboxDelegatedListingTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    private User $chief;
    private User $delegate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['vehicle_requests']]);
        $this->chief = $this->approver();
        $this->chief->roles()->first()->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'vehicles.dc-approve'], ['module' => 'vehicles'])->id]);
        $this->chief = $this->chief->fresh();
        $this->delegate = $this->emp();
    }

    private function vehicle(?User $requester = null): VehicleRequest
    {
        return VehicleRequest::factory()->create(['requestor_id' => ($requester ?? $this->emp())->id, 'division_chief_id' => $this->chief->id, 'status' => 'Pending']);
    }

    private function delegate(?User $delegator = null, ?User $to = null)
    {
        $r = $this->acceptedRequest($delegator ?? $this->chief, $to ?? $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);

        return $r->fresh();
    }

    private function items(User $u): array
    {
        $tab = collect((new ApprovalInboxService($u))->getPendingItems())->firstWhere('type', 'vehicle_requests');

        return $tab['items'] ?? [];
    }

    public function test_delegate_sees_the_delegators_items_tagged_with_the_special_order(): void
    {
        $v = $this->vehicle();
        $r = $this->delegate();

        $items = $this->items($this->delegate);

        $this->assertCount(1, $items);
        $this->assertSame($v->id, $items[0]['id']);
        $this->assertSame($this->chief->id, $items[0]['delegated_for']['id']);
        $this->assertSame($r->so_number, $items[0]['delegated_for']['so_number']);
    }

    public function test_nothing_listed_without_a_delegation_or_after_revoke(): void
    {
        $this->vehicle();
        $this->assertSame([], $this->items($this->delegate));

        $r = $this->delegate();
        app(DelegationRequestService::class)->revoke($this->admin(), $r, 'Back');
        $this->assertSame([], $this->items($this->delegate));
    }

    public function test_the_delegates_own_request_is_not_listed(): void
    {
        $this->vehicle($this->delegate);
        $this->delegate();

        $this->assertSame([], $this->items($this->delegate));
    }

    public function test_a_type_not_honoured_is_not_listed(): void
    {
        $this->vehicle();
        $this->delegate();
        config(['delegation.honoured_types' => []]);

        $this->assertSame([], $this->items($this->delegate));
    }

    public function test_the_chiefs_own_listing_is_untagged(): void
    {
        $this->vehicle();
        $this->delegate();

        $items = $this->items($this->chief);

        $this->assertCount(1, $items);
        $this->assertArrayNotHasKey('delegated_for', $items[0]);
    }
}
