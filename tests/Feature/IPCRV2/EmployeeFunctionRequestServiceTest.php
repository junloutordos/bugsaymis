<?php

namespace Tests\Feature\IPCRV2;

use App\Models\AgencyOutcome;
use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionRequest as Req;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use App\Services\EmployeeFunctionRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EmployeeFunctionRequestServiceTest extends TestCase
{
    use RefreshDatabase;

    private EmployeeFunctionRequestService $svc;
    private User $chief;
    private User $employee;
    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(EmployeeFunctionRequestService::class);
        $this->chief = User::factory()->create();
        $this->division = Division::create(['division_name' => 'CID ' . uniqid(), 'acronym' => 'C' . random_int(10, 99), 'division_chief_id' => $this->chief->id]);
        $this->employee = User::factory()->create(['division_id' => $this->division->id]);
    }

    private function record(string $status = 'New Target', ?User $employee = null): IpcrV2Record
    {
        $period = IPCRRatingPeriod::firstOrCreate(['label' => 'x'], ['year' => 2026, 'semester' => 1, 'status' => 'open']);

        return IpcrV2Record::create(['user_id' => ($employee ?? $this->employee)->id, 'rating_period_id' => $period->id, 'status' => $status]);
    }

    private function plan(string $text = 'Plan'): WorkDistributionPlan
    {
        $outcome = AgencyOutcome::firstOrCreate(['outcome' => 'Core Functions']);
        $indicator = PerformanceIndicator::firstOrCreate(['agency_outcome_id' => $outcome->id, 'description' => 'x']);

        return WorkDistributionPlan::create(['performance_indicator_id' => $indicator->id, 'success_indicator' => $text, 'fiscal_year' => (int) now()->format('Y')]);
    }

    private function fileAdd(string $label = 'Inventory and Property', ?IpcrV2Record $ipcr = null, string $type = 'support', ?array $plans = null): Req
    {
        return $this->svc->fileAdd($this->employee, $ipcr ?? $this->record(), $type, $label, null, $plans ?? [$this->plan()->id], 'I do this weekly.');
    }

    private function refused(callable $fn, ?string $contains = null): void
    {
        try {
            $fn();
            $this->fail('Expected the request to be refused.');
        } catch (ValidationException $e) {
            $msg = $e->errors()['request'][0] ?? '';
            $this->assertNotSame('', $msg);
            if ($contains) {
                $this->assertStringContainsString($contains, $msg);
            }
        }
    }

    public function test_employee_files_add_with_plans_and_reason(): void
    {
        $p = $this->plan();
        $r = $this->svc->fileAdd($this->employee, $this->record(), 'support', '  Inventory and Property  ', 'Output', [$p->id], 'Weekly work');

        $this->assertTrue($r->isPending());
        $this->assertSame('Inventory and Property', $r->label);
        $this->assertSame([$p->id], $r->work_distribution_plan_ids);
        $this->assertSame('Weekly work', $r->reason);
    }

    public function test_filing_requires_reason_and_at_least_one_plan_for_add(): void
    {
        $ipcr = $this->record();
        $this->refused(fn () => $this->svc->fileAdd($this->employee, $ipcr, 'support', 'X', null, [$this->plan()->id], '   '), 'Tell your rater');
        $this->refused(fn () => $this->svc->fileAdd($this->employee, $ipcr, 'support', 'X', null, [], 'why'), 'Work Distribution Plan');
        $this->refused(fn () => $this->svc->fileAdd($this->employee, $ipcr, 'support', 'X', null, [999999], 'why'), 'Work Distribution Plan');
    }

    public function test_filing_refused_outside_editable_statuses(): void
    {
        foreach (['Targets Approved', 'Submitted for Rating', 'Rated & For PMT Review', 'Submitted to HR', 'Submitted to PMT', 'PMT Returned for Revision', 'Approved by PMT', 'Director Signed'] as $status) {
            $e = User::factory()->create(['division_id' => $this->division->id]);
            $ipcr = $this->record($status, $e);
            $this->refused(fn () => $this->svc->fileAdd($e, $ipcr, 'support', 'X', null, [$this->plan()->id], 'why'), 'return');
        }
        $this->assertSame(0, Req::count());
    }

    public function test_only_the_owner_can_file(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->svc->fileAdd(User::factory()->create(), $this->record(), 'support', 'X', null, [$this->plan()->id], 'why');
    }

    public function test_duplicate_pending_add_refused_ignoring_case_and_spacing(): void
    {
        $ipcr = $this->record();
        $plans = [$this->plan()->id];
        $this->svc->fileAdd($this->employee, $ipcr, 'support', 'Inventory  and Property', null, $plans, 'why');
        $this->refused(fn () => $this->svc->fileAdd($this->employee, $ipcr, 'support', ' inventory AND property ', null, $plans, 'why'), 'already');
        $this->assertSame(1, Req::count());
    }

    public function test_add_refused_when_employee_already_has_that_function(): void
    {
        EmployeeFunction::create(['user_id' => $this->employee->id, 'function_type' => 'support', 'source_type' => 'manual', 'label' => 'Inventory and Property', 'weight_mode' => 'auto']);
        $this->refused(fn () => $this->fileAdd('inventory and property'), 'already');
    }

    public function test_remove_refused_for_locked_synced_row_and_second_pending_remove_refused(): void
    {
        $locked = EmployeeFunction::create(['user_id' => $this->employee->id, 'function_type' => 'support', 'source_type' => 'load_assignment',
            'sync_source_key' => 'committee_assignment:9', 'label' => 'Committee', 'weight_mode' => 'auto']);
        $own = EmployeeFunction::create(['user_id' => $this->employee->id, 'function_type' => 'support', 'source_type' => 'manual', 'label' => 'Own', 'weight_mode' => 'auto']);
        $ipcr = $this->record();

        $this->assertSame('From your committee assignment', $this->svc->lockReason($locked));
        $this->assertNull($this->svc->lockReason($own));
        $this->refused(fn () => $this->svc->fileRemove($this->employee, $ipcr, $locked, 'why'), 'assignment');

        $this->svc->fileRemove($this->employee, $ipcr, $own, 'why');
        $this->refused(fn () => $this->svc->fileRemove($this->employee, $ipcr, $own, 'again'), 'already');
    }

    public function test_approve_add_creates_function_syncs_ipcr_row_and_rebalances(): void
    {
        $r = $this->fileAdd();

        $this->svc->approve($this->chief, $r);

        $fn = EmployeeFunction::where('user_id', $this->employee->id)->first();
        $this->assertSame('Inventory and Property', $fn->label);
        $this->assertSame('support', $fn->function_type);
        $this->assertSame($this->chief->id, $fn->created_by);
        $this->assertEquals(100.0, (float) $fn->weight_percent);
        $this->assertSame(1, IpcrV2SupportItem::where('employee_function_id', $fn->id)->count());
        $r->refresh();
        $this->assertSame(Req::STATUS_APPROVED, $r->status);
        $this->assertSame($this->chief->id, $r->decided_by);
        $this->assertNotNull($r->decided_at);
    }

    public function test_approve_with_changed_plans_stores_approved_plan_ids(): void
    {
        $r = $this->fileAdd();
        $other = $this->plan('Other plan');

        $this->svc->approve($this->chief, $r, [$other->id]);

        $this->assertSame([$other->id], $r->fresh()->approved_plan_ids);
        $this->assertSame([$other->id], EmployeeFunction::first()->workDistributionPlans()->pluck('work_distribution_plans.id')->all());
    }

    public function test_approve_remove_prunes_empty_row_but_keeps_row_with_accomplishments(): void
    {
        $ipcr = $this->record();
        $this->svc->approve($this->chief, $this->fileAdd('Keep me', $ipcr));
        $this->svc->approve($this->chief, $this->fileAdd('Drop me', $ipcr));
        $keep = EmployeeFunction::where('label', 'Keep me')->first();
        $drop = EmployeeFunction::where('label', 'Drop me')->first();
        IpcrV2SupportItem::where('employee_function_id', $keep->id)->update(['actual_accomplishment' => 'Done 3 of 3']);

        $preview = $this->svc->preview($rk = $this->svc->fileRemove($this->employee, $ipcr, $keep, 'no longer mine'));
        $this->assertTrue($preview['keeps_accomplishments']);
        $this->svc->approve($this->chief, $rk);
        $this->svc->approve($this->chief, $this->svc->fileRemove($this->employee, $ipcr, $drop, 'no longer mine'));

        $this->assertNull(EmployeeFunction::find($keep->id));
        $this->assertSame(1, IpcrV2SupportItem::where('ipcr_v2_id', $ipcr->id)->where('label', 'Keep me')->count());
        $this->assertSame(0, IpcrV2SupportItem::where('ipcr_v2_id', $ipcr->id)->where('label', 'Drop me')->count());
    }

    public function test_approve_refused_when_ipcr_no_longer_editable_and_request_stays_pending(): void
    {
        $ipcr = $this->record();
        $r = $this->fileAdd('X', $ipcr);
        $ipcr->update(['status' => 'Targets Approved']);

        $this->refused(fn () => $this->svc->approve($this->chief, $r), 'moved on');

        $this->assertTrue($r->fresh()->isPending());
        $this->assertSame(0, EmployeeFunction::count());
    }

    public function test_approve_refused_when_function_already_gone_or_plan_deleted(): void
    {
        $ipcr = $this->record();
        $fn = EmployeeFunction::create(['user_id' => $this->employee->id, 'function_type' => 'support', 'source_type' => 'manual', 'label' => 'Own', 'weight_mode' => 'auto']);
        $rm = $this->svc->fileRemove($this->employee, $ipcr, $fn, 'why');
        $fn->delete();
        $this->refused(fn () => $this->svc->approve($this->chief, $rm), 'gone');
        $this->assertTrue($rm->fresh()->isPending());

        $plan = $this->plan();
        $ra = $this->svc->fileAdd($this->employee, $ipcr, 'support', 'New thing', null, [$plan->id], 'why');
        $plan->delete();
        $this->refused(fn () => $this->svc->approve($this->chief, $ra), 'Work Distribution Plan');
        $this->assertTrue($ra->fresh()->isPending());
        $this->assertSame(0, EmployeeFunction::where('label', 'New thing')->count());
    }

    public function test_decline_requires_note_and_double_decision_is_refused(): void
    {
        $r = $this->fileAdd();
        $this->refused(fn () => $this->svc->decline($this->chief, $r, '  '), 'reason');

        $this->svc->decline($this->chief, $r, 'Not part of your unit.');
        $this->assertSame(Req::STATUS_DECLINED, $r->fresh()->status);
        $this->assertSame('Not part of your unit.', $r->fresh()->decision_note);

        $this->refused(fn () => $this->svc->approve($this->chief, $r), 'already');
        $this->refused(fn () => $this->svc->decline($this->chief, $r, 'again'), 'already');
    }

    public function test_employee_cannot_decide_own_request(): void
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'employee_functions.manage'], ['module' => 'EF', 'description' => 'x'])->id]);
        $this->employee->roles()->attach($role->id);
        $r = $this->fileAdd();

        $this->assertFalse($this->svc->canDecide($this->employee, $r));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->svc->approve($this->employee, $r);
    }

    public function test_rater_ocd_and_in_scope_head_can_decide_but_other_users_cannot(): void
    {
        $r = $this->fileAdd();
        $ocd = User::factory()->create();
        $ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD'])->id);
        $hr = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'HR']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'employee_functions.manage'], ['module' => 'EF', 'description' => 'x'])->id]);
        $hr->roles()->attach($role->id);

        $this->assertTrue($this->svc->canDecide($this->chief, $r));
        $this->assertTrue($this->svc->canDecide($ocd, $r));
        $this->assertTrue($this->svc->canDecide($hr, $r));
        $this->assertFalse($this->svc->canDecide(User::factory()->create(), $r));
        $this->assertFalse($this->svc->canDecide(User::factory()->create(['division_id' => $this->division->id]), $r));
    }

    public function test_approver_falls_back_to_ocd_without_a_rater_and_withdraw_is_owner_only_while_pending(): void
    {
        $ocd = User::factory()->create();
        $ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD'])->id);
        $lonely = User::factory()->create();   // no division, so no chain rater

        $this->assertSame($ocd->id, $this->svc->approverFor($lonely)?->id);
        $this->assertSame($this->chief->id, $this->svc->approverFor($this->employee)?->id);

        $r = $this->fileAdd();
        try {
            $this->svc->withdraw($this->chief, $r);
            $this->fail('A non-owner must not withdraw.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->svc->withdraw($this->employee, $r);
        $this->assertSame(Req::STATUS_CANCELLED, $r->fresh()->status);
        $this->refused(fn () => $this->svc->withdraw($this->employee, $r), 'pending');
    }
}
