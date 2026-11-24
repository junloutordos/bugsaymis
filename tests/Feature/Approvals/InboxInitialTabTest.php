<?php

namespace Tests\Feature\Approvals;

use App\Models\MessengerialRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The reminder modal links each row to /inbox?tab=<type>. */
class InboxInitialTabTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $requester = User::factory()->create();
        VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Pending']);
        MessengerialRequest::create([
            'user_id' => $requester->id, 'requestor' => $requester->name, 'purpose' => 'Deliver documents',
            'destination' => 'Butuan City', 'reference_no' => 'MSG-TEST-0001', 'status' => 'Pending Division Chief Approval',
        ]);
    }

    private function inbox(array $query = [])
    {
        return $this->actingAs($this->admin)->get(route('approvals.inbox', $query));
    }

    public function test_a_valid_tab_query_is_passed_through(): void
    {
        $this->inbox(['tab' => 'vehicle_requests'])->assertInertia(fn (Assert $p) => $p->where('initialTab', 'vehicle_requests'));
    }

    public function test_an_unknown_tab_query_is_null(): void
    {
        $this->inbox(['tab' => 'nonsense'])->assertInertia(fn (Assert $p) => $p->where('initialTab', null));
    }

    public function test_a_valid_type_with_no_pending_tab_is_null(): void
    {
        $this->inbox(['tab' => 'coa_requests'])->assertInertia(fn (Assert $p) => $p->where('initialTab', null));
    }

    public function test_no_tab_query_is_null(): void
    {
        $this->inbox()->assertInertia(fn (Assert $p) => $p->where('initialTab', null));
    }
}
