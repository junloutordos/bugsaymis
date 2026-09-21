<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\MessengerialRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ApprovalInboxPrintTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $admin;
    }

    private function makeDivisionChief(): array
    {
        $chief = User::factory()->create();
        $chief->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief'])->id);

        $division = Division::create([
            'division_name'     => 'Finance and Administrative Division',
            'acronym'           => 'FAD',
            'division_chief_id' => $chief->id,
            'status'            => 'active',
        ]);

        return [$chief, $division];
    }

    private function pendingVehicleRequest(User $requester): VehicleRequest
    {
        return VehicleRequest::factory()->create([
            'requestor_id' => $requester->id,
            'status'       => 'Pending',
        ]);
    }

    private function pendingMessengerialRequest(User $requester): MessengerialRequest
    {
        return MessengerialRequest::create([
            'user_id'      => $requester->id,
            'requestor'    => $requester->name,
            'purpose'      => 'Deliver documents',
            'destination'  => 'Butuan City',
            'reference_no' => 'MSG-TEST-0001',
            'status'       => 'Pending Division Chief Approval',
        ]);
    }

    public function test_approver_gets_print_page_with_all_pending_tabs(): void
    {
        $admin = $this->makeAdmin();
        $requester = User::factory()->create();
        $this->pendingVehicleRequest($requester);
        $this->pendingMessengerialRequest($requester);

        $this->actingAs($admin)
            ->get(route('approvals.print'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Approvals/InboxPrint')
                ->where('activeType', null)
                ->has('tabs', 2)
                ->where('totalCount', 2)
                ->has('printedBy.name')
            );
    }

    public function test_print_page_does_not_send_detail_sections(): void
    {
        $admin = $this->makeAdmin();
        $this->pendingVehicleRequest(User::factory()->create());

        $this->actingAs($admin)
            ->get(route('approvals.print'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('tabs.0.items.0.reference_no')
                ->missing('tabs.0.items.0.sections')
            );
    }

    public function test_type_query_limits_print_to_one_tab(): void
    {
        $admin = $this->makeAdmin();
        $requester = User::factory()->create();
        $this->pendingVehicleRequest($requester);
        $this->pendingMessengerialRequest($requester);

        $this->actingAs($admin)
            ->get(route('approvals.print', ['type' => 'vehicle_requests']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activeType', 'vehicle_requests')
                ->has('tabs', 1)
                ->where('tabs.0.type', 'vehicle_requests')
                ->where('totalCount', 1)
            );
    }

    public function test_invalid_type_query_returns_404(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('approvals.print', ['type' => 'not_a_real_type']))
            ->assertNotFound();
    }

    public function test_type_with_no_pending_items_prints_empty(): void
    {
        $admin = $this->makeAdmin();
        $this->pendingVehicleRequest(User::factory()->create());

        $this->actingAs($admin)
            ->get(route('approvals.print', ['type' => 'gate_passes']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activeType', 'gate_passes')
                ->has('tabs', 0)
                ->where('totalCount', 0)
            );
    }

    public function test_non_approver_gets_403(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->get(route('approvals.print'))->assertForbidden();
        $this->actingAs($teacher)
            ->get(route('approvals.print', ['type' => 'vehicle_requests']))
            ->assertForbidden();
    }

    public function test_division_chief_print_contains_only_own_division_items(): void
    {
        [$chief, $division] = $this->makeDivisionChief();
        $otherDivision = Division::create([
            'division_name' => 'Curriculum Implementation Division',
            'acronym'       => 'CID',
            'status'        => 'active',
        ]);

        $ownStaff = User::factory()->create(['division_id' => $division->id]);
        $otherStaff = User::factory()->create(['division_id' => $otherDivision->id]);
        $own = $this->pendingVehicleRequest($ownStaff);
        $this->pendingVehicleRequest($otherStaff);

        $this->actingAs($chief)
            ->get(route('approvals.print'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('totalCount', 1)
                ->where('tabs.0.items.0.id', $own->id)
            );
    }
}
