<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\MessengerialRequest;
use App\Models\Permission;
use App\Services\ApprovalInboxService;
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
            ->get(route('approvals.print', ['scope' => 'all']))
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
            ->get(route('approvals.print', ['scope' => 'all']))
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
            ->get(route('approvals.print', ['type' => 'vehicle_requests', 'scope' => 'all']))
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
            ->get(route('approvals.print', ['type' => 'gate_passes', 'scope' => 'all']))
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

    private function userWithRoles(array $roles, array $permissions = []): User
    {
        $user = User::factory()->create();
        foreach ($roles as $name) {
            $role = Role::firstOrCreate(['name' => $name]);
            $user->roles()->attach($role->id);
            foreach ($permissions as $perm) {
                $role->permissions()->syncWithoutDetaching(
                    Permission::firstOrCreate(['name' => $perm], ['module' => 'HR', 'description' => $perm])
                );
            }
        }

        return $user->fresh();
    }

    private function pendingLeave(User $applicant, string $status): LeaveApplication
    {
        $type = LeaveType::firstOrCreate(['code' => 'VL'], [
            'name' => 'Vacation Leave', 'days_per_year' => 15, 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => false, 'with_pay' => true, 'applicable_employment_types' => ['permanent'], 'is_active' => true,
        ]);
        $day = now()->addDays(5)->toDateString();

        return LeaveApplication::create([
            'user_id' => $applicant->id, 'leave_type_id' => $type->id, 'date_from' => $day, 'date_to' => $day,
            'dates' => [$day], 'days_applied' => 1, 'status' => $status,
        ]);
    }

    public function test_ocd_print_lists_only_the_ocd_stage(): void
    {
        $ocd = $this->userWithRoles(['OCD']);
        $requester = User::factory()->create();
        $atOcd = VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'FAD Approved']);
        VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Pending FAD Approval']);
        VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Pending']);

        $this->actingAs($ocd)->get(route('approvals.print'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('allStages', false)
                ->where('stageLabel', 'Campus Director')
                ->where('totalCount', 1)
                ->where('tabs.0.items.0.id', $atOcd->id));
    }

    public function test_division_chief_permission_does_not_turn_the_ocd_into_an_hr_officer_on_the_print(): void
    {
        $ocd = $this->userWithRoles(['OCD', 'DivisionChief'], ['hr.leave.approve']);
        Division::create(['division_name' => 'Office of the Campus Director', 'acronym' => 'OCD', 'division_chief_id' => $ocd->id, 'status' => 'active']);
        $this->pendingLeave(User::factory()->create(), 'pending');   // still waiting for HR verification

        $inbox = collect((new ApprovalInboxService($ocd))->getPendingItems())->firstWhere('type', 'leave_applications');
        $this->assertNull($inbox, 'A Division Chief is not offered leave still waiting for HR, on screen or on the print (ERR-2026-0198).');

        $this->actingAs($ocd)->get(route('approvals.print'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('totalCount', 0)->has('tabs', 0));
    }

    public function test_hr_officer_print_still_lists_hr_stage_leave(): void
    {
        $hr = $this->userWithRoles(['HR'], ['hr.leave.approve', 'hr.employees.manage']);
        $leave = $this->pendingLeave(User::factory()->create(), 'pending');

        $this->actingAs($hr)->get(route('approvals.print'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tabs.0.type', 'leave_applications')
                ->where('tabs.0.items.0.id', $leave->id));
    }

    public function test_administrator_print_defaults_to_own_level_and_all_stages_on_request(): void
    {
        $admin = $this->makeAdmin();
        $this->pendingVehicleRequest(User::factory()->create());

        $this->actingAs($admin)->get(route('approvals.print'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('allStages', false)->where('totalCount', 0)->has('tabs', 0));

        $this->actingAs($admin)->get(route('approvals.print', ['scope' => 'all']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('allStages', true)->where('totalCount', 1));
    }

    public function test_all_stages_scope_is_ignored_for_non_administrators(): void
    {
        $ocd = $this->userWithRoles(['OCD']);
        VehicleRequest::factory()->create(['requestor_id' => User::factory()->create()->id, 'status' => 'Pending FAD Approval']);

        $this->actingAs($ocd)->get(route('approvals.print', ['scope' => 'all']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('allStages', false)->where('totalCount', 0));
    }

    public function test_the_inbox_screen_flags_who_may_print_all_stages(): void
    {
        $this->pendingVehicleRequest(User::factory()->create());

        $this->actingAs($this->makeAdmin())->get(route('approvals.inbox'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canPrintAllStages', true));
        $this->actingAs($this->userWithRoles(['OCD']))->get(route('approvals.inbox'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canPrintAllStages', false));
    }
}
