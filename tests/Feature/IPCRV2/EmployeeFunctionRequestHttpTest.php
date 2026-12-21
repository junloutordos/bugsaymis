<?php

namespace Tests\Feature\IPCRV2;

use App\Models\AgencyOutcome;
use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionRequest as Req;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmployeeFunctionRequestHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $chief;
    private User $employee;
    private IpcrV2Record $ipcr;

    protected function setUp(): void
    {
        parent::setUp();
        $perm = fn (string $n) => Permission::firstOrCreate(['name' => $n], ['module' => 'IPCR V2', 'description' => 'x'])->id;

        $empRole = Role::firstOrCreate(['name' => 'Employee']);
        $empRole->permissions()->syncWithoutDetaching([$perm('ipcr.v2.view'), $perm('ipcr.v2.create')]);
        $chiefRole = Role::firstOrCreate(['name' => 'DivisionChief']);
        $chiefRole->permissions()->syncWithoutDetaching([$perm('ipcr.v2.view'), $perm('ipcr.v2.approve'), $perm('ipcr.v2.monitor')]);

        $this->chief = User::factory()->create();
        $this->chief->roles()->attach($chiefRole->id);
        $division = Division::create(['division_name' => 'CID ' . uniqid(), 'acronym' => 'C' . random_int(10, 99), 'division_chief_id' => $this->chief->id]);
        $this->employee = User::factory()->create(['division_id' => $division->id]);
        $this->employee->roles()->attach($empRole->id);

        $period = IPCRRatingPeriod::firstOrCreate(['label' => 'x'], ['year' => (int) now()->format('Y'), 'semester' => 1, 'status' => 'open']);
        $this->ipcr = IpcrV2Record::create(['user_id' => $this->employee->id, 'rating_period_id' => $period->id, 'status' => 'New Target']);
    }

    private function plan(string $text = 'Inventory reports on time'): WorkDistributionPlan
    {
        $outcome = AgencyOutcome::firstOrCreate(['outcome' => 'Core Functions']);
        $indicator = PerformanceIndicator::firstOrCreate(['agency_outcome_id' => $outcome->id, 'description' => 'x']);

        return WorkDistributionPlan::create(['performance_indicator_id' => $indicator->id, 'success_indicator' => $text, 'fiscal_year' => (int) now()->format('Y')]);
    }

    private function payload(array $over = []): array
    {
        return array_merge(['action' => 'add', 'function_type' => 'support', 'label' => 'Inventory', 'work_distribution_plan_ids' => [$this->plan()->id], 'reason' => 'Weekly work'], $over);
    }

    public function test_owner_files_add_via_http_and_sees_it_in_show_props(): void
    {
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload())->assertRedirect();

        $this->assertSame(1, Req::pending()->count());
        $this->actingAs($this->employee)->get(route('employee-ipcr-v2.show', $this->ipcr->id))
            ->assertInertia(fn (Assert $p) => $p
                ->has('functionRequests', 1)
                ->where('functionRequests.0.label', 'Inventory')
                ->where('functionRequests.0.status', 'pending')
                ->where('functionRequestMeta.canRequest', true)
                ->where('functionRequestMeta.approverName', $this->chief->name));
    }

    public function test_non_owner_and_non_editable_ipcr_get_refused(): void
    {
        $this->actingAs($this->chief)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload())->assertForbidden();

        $this->ipcr->update(['status' => 'Targets Approved']);
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload())
            ->assertSessionHasErrors('request');
        $this->assertSame(0, Req::count());

        $this->actingAs($this->employee)->get(route('employee-ipcr-v2.show', $this->ipcr->id))
            ->assertInertia(fn (Assert $p) => $p->where('functionRequestMeta.canRequest', false));
    }

    public function test_removal_request_over_http_and_withdraw(): void
    {
        $fn = EmployeeFunction::create(['user_id' => $this->employee->id, 'function_type' => 'support', 'source_type' => 'manual', 'label' => 'Own', 'weight_mode' => 'auto']);
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id),
            ['action' => 'remove', 'employee_function_id' => $fn->id, 'reason' => 'Not mine anymore'])->assertRedirect();
        $r = Req::first();
        $this->assertSame('remove', $r->action);

        $this->actingAs($this->chief)->post(route('employee-ipcr-v2.function-requests.withdraw', $r->id))->assertForbidden();
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.withdraw', $r->id))->assertRedirect();
        $this->assertSame('cancelled', $r->fresh()->status);
    }

    public function test_plans_search_returns_matching_plans_only_for_owner(): void
    {
        $match = $this->plan('Inventory reports on time');
        $this->plan('Something else');

        $this->actingAs($this->employee)->getJson(route('employee-ipcr-v2.function-request-plans', ['id' => $this->ipcr->id, 'q' => 'inventory']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $match->id);
        $this->actingAs($this->employee)->getJson(route('employee-ipcr-v2.function-request-plans', ['id' => $this->ipcr->id, 'q' => '#' . $match->id]))
            ->assertOk()->assertJsonPath('0.id', $match->id);
        $this->actingAs($this->chief)->getJson(route('employee-ipcr-v2.function-request-plans', ['id' => $this->ipcr->id, 'q' => 'inventory']))->assertForbidden();
    }

    public function test_rater_sees_request_in_inbox_tab_and_other_users_do_not(): void
    {
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload());
        $other = User::factory()->create();

        $tab = collect((new \App\Services\ApprovalInboxService($this->chief))->getPendingItems())->firstWhere('type', 'employee_function_requests');
        $this->assertNotNull($tab);
        $this->assertSame(1, $tab['count']);
        $this->assertSame($this->employee->name, $tab['items'][0]['requester_name']);
        $this->assertArrayHasKey('plans', $tab['items'][0]['extra']);
        $this->assertArrayHasKey('rows', $tab['items'][0]['extra']['preview']);

        $this->assertNull(collect((new \App\Services\ApprovalInboxService($other))->getPendingItems())->firstWhere('type', 'employee_function_requests'));
        $this->assertNull(collect((new \App\Services\ApprovalInboxService($this->employee))->getPendingItems())->firstWhere('type', 'employee_function_requests'));
    }

    public function test_inbox_approve_applies_change_and_decline_needs_reason(): void
    {
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload());
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload(['label' => 'Second']));
        [$a, $b] = Req::orderBy('id')->get()->all();

        $this->actingAs($this->chief)->post(route('approvals.approve', ['type' => 'employee_function_requests', 'id' => $a->id]))->assertRedirect();
        $this->assertSame('approved', $a->fresh()->status);
        $this->assertSame(1, EmployeeFunction::where('label', 'Inventory')->count());

        $this->actingAs($this->chief)->post(route('approvals.decline', ['type' => 'employee_function_requests', 'id' => $b->id]), [])->assertSessionHasErrors('reason');
        $this->actingAs($this->chief)->post(route('approvals.decline', ['type' => 'employee_function_requests', 'id' => $b->id]), ['reason' => 'Not needed'])->assertRedirect();
        $this->assertSame('declined', $b->fresh()->status);
    }

    public function test_inbox_approve_by_the_employee_is_403_and_a_second_approval_is_409(): void
    {
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload());
        $r = Req::first();

        $this->actingAs($this->employee)->post(route('approvals.approve', ['type' => 'employee_function_requests', 'id' => $r->id]))->assertForbidden();

        $this->actingAs($this->chief)->post(route('approvals.approve', ['type' => 'employee_function_requests', 'id' => $r->id]))->assertRedirect();
        $this->actingAs($this->chief)->post(route('approvals.approve', ['type' => 'employee_function_requests', 'id' => $r->id]))->assertStatus(409);
    }

    public function test_function_requests_cannot_be_bulk_approved(): void
    {
        $this->actingAs($this->chief)->postJson(route('approvals.bulk-approve'), ['type' => 'employee_function_requests', 'ids' => [1]])->assertStatus(422);
    }

    public function test_decision_plans_search_is_for_the_people_who_can_decide_that_request(): void
    {
        $match = $this->plan('Quarterly stocktake reports');
        $this->plan('Something else');
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload(['work_distribution_plan_ids' => [$match->id]]));
        $r = Req::first();

        $this->actingAs($this->chief)->getJson(route('function-requests.decision-plans', ['functionRequest' => $r->id, 'q' => 'stocktake']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $match->id);
        $this->actingAs($this->employee)->getJson(route('function-requests.decision-plans', ['functionRequest' => $r->id, 'q' => 'stocktake']))->assertForbidden();
        $this->actingAs(User::factory()->create())->getJson(route('function-requests.decision-plans', ['functionRequest' => $r->id, 'q' => 'stocktake']))->assertForbidden();
    }

    public function test_the_rater_sees_the_pending_request_on_the_division_chief_page_with_its_weight_effect(): void
    {
        $this->chief->update(['division_id' => $this->employee->division_id]);   // the page is limited to the chief's own division
        $match = $this->plan('Quarterly stocktake reports');
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload(['label' => 'Stocktake', 'work_distribution_plan_ids' => [$match->id]]));
        $this->actingAs($this->employee)->post(route('employee-ipcr-v2.function-requests.store', $this->ipcr->id), $this->payload(['label' => 'Filing', 'work_distribution_plan_ids' => [$match->id]]));
        Req::where('label', 'Filing')->update(['status' => 'declined']);   // decided ones are not shown

        $this->actingAs($this->chief)->get(route('division-chief-ipcr-v2.show', $this->ipcr->id))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->has('functionRequests', 1)
                ->where('functionRequests.0.extra.is_add', true)
                ->where('functionRequests.0.extra.plans.0.id', $match->id)
                ->has('functionRequests.0.extra.preview.rows')
                ->where('functionRequests.0.reason', 'Weekly work')
                ->where('functionRequests.0.summary', 'Add "Stocktake" (Support)'));
    }
}
