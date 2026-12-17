<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveRecall;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\LeaveCreditService;
use App\Services\HR\LeaveRecallMemoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Today is pinned to Fri 2026-12-18. */
class LeaveRecallHttpTest extends TestCase
{
    use RefreshDatabase;

    private const D1 = '2026-12-21';
    private const D2 = '2026-12-22';
    private const EXIGENCY = 'Year-end audit and liquidation deadline need this employee on site.';

    private User $chief;
    private User $employee;
    private User $ocd;
    private LeaveApplication $leave;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 09:00:00');

        $vl = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'days_per_year' => 15, 'is_creditable' => true, 'is_deductible' => true,
            'auto_grant_annual' => true, 'requires_approval' => true, 'with_pay' => true,
            'applicable_employment_types' => ['permanent'], 'is_active' => true, 'recallable' => true,
        ]);
        $this->chief = User::factory()->create();
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->chief->update(['division_id' => $division->id]);
        $this->employee = User::factory()->create(['division_id' => $division->id, 'emp_category' => 'Plantilla Non-Teaching']);
        $this->ocd = $this->withRole('OCD');

        $this->leave = LeaveApplication::create([
            'user_id' => $this->employee->id, 'leave_type_id' => $vl->id, 'date_from' => self::D1, 'date_to' => self::D2,
            'dates' => [self::D1, self::D2], 'days_applied' => 2, 'status' => 'approved',
        ]);
        app(LeaveCreditService::class)->applyLeaveDeduction($this->leave->id);

        $this->instance(LeaveRecallMemoService::class, \Mockery::mock(LeaveRecallMemoService::class, fn ($m) => $m->shouldReceive('generate')->andReturn('leave-recalls/x.pdf')->byDefault()));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function withRole(string $role, array $perms = []): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($perms as $p) {
            $r->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['name' => $p], ['module' => 'HR', 'description' => $p])->id);
        }
        $user = User::factory()->create();
        $user->roles()->attach($r->id);

        return $user->fresh();
    }

    private function store(User $by, array $over = [])
    {
        return $this->actingAs($by)->post(route('hr.leave.recalls.store', $this->leave), $over + ['dates' => [self::D2], 'exigency' => self::EXIGENCY]);
    }

    private function recommended(): LeaveRecall
    {
        $this->store($this->chief)->assertSessionHasNoErrors();

        return LeaveRecall::firstOrFail();
    }

    public function test_hr_gets_403_on_store(): void
    {
        $this->store($this->withRole('HR Officer', ['hr.leave.view', 'hr.leave.approve', 'hr.leave.cancel.force']))->assertForbidden();
        $this->assertSame(0, LeaveRecall::count());
    }

    public function test_other_division_chief_gets_403(): void
    {
        $other = User::factory()->create();
        Division::create(['division_name' => 'Other', 'acronym' => 'OT', 'division_chief_id' => $other->id, 'status' => 'active']);

        $this->store($other)->assertForbidden();
    }

    public function test_chief_store_creates_recall_and_notifies_the_director(): void
    {
        $this->store($this->chief)->assertSessionHasNoErrors()->assertSessionHas('success');

        $recall = LeaveRecall::firstOrFail();
        $this->assertSame([self::D2], $recall->dates);
        $this->assertSame(1, $this->ocd->notifications()->count());
    }

    public function test_store_validates_input(): void
    {
        $this->store($this->chief, ['exigency' => 'too short'])->assertSessionHasErrors('exigency');
        $this->store($this->chief, ['dates' => []])->assertSessionHasErrors('dates');
    }

    public function test_only_the_director_can_decide(): void
    {
        $recall = $this->recommended();
        $body = ['action' => 'approve', 'remarks' => 'Approved for the audit work.'];

        foreach ([$this->chief, $this->employee, $this->withRole('HR Officer', ['hr.leave.cancel.force'])] as $who) {
            $this->actingAs($who)->post(route('hr.leave.recalls.decide', $recall), $body)->assertForbidden();
        }
        $this->assertSame('recommended', $recall->fresh()->status);

        $this->actingAs($this->ocd)->post(route('hr.leave.recalls.decide', $recall), $body)->assertSessionHasNoErrors();
        $this->assertSame('approved', $recall->fresh()->status);
    }

    public function test_approve_notifies_employee_chief_and_hr_and_generates_the_memo(): void
    {
        $hr = $this->withRole('HR Officer', ['hr.leave.cancel.force']);
        $recall = $this->recommended();
        $this->app->make(LeaveRecallMemoService::class)->shouldReceive('generate')->once()->andReturn('leave-recalls/RC.pdf');

        $this->actingAs($this->ocd)->post(route('hr.leave.recalls.decide', $recall), ['action' => 'approve', 'remarks' => 'Approved for the audit work.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->employee->notifications()->count());
        $this->assertSame(1, $this->chief->notifications()->count());
        $this->assertSame(1, $hr->notifications()->count());
    }

    public function test_reject_requires_remarks_and_notifies_the_chief_only(): void
    {
        $recall = $this->recommended();

        $this->actingAs($this->ocd)->post(route('hr.leave.recalls.decide', $recall), ['action' => 'reject', 'remarks' => 'no'])->assertSessionHasErrors('remarks');
        $this->actingAs($this->ocd)->post(route('hr.leave.recalls.decide', $recall), ['action' => 'reject', 'remarks' => 'The work can wait for his return.'])->assertSessionHasNoErrors();

        $this->assertSame('rejected', $recall->fresh()->status);
        $this->assertSame(1, $this->chief->notifications()->count());
        $this->assertSame(0, $this->employee->notifications()->count());
    }

    public function test_chief_withdraws_and_employee_acknowledges(): void
    {
        $recall = $this->recommended();
        $this->actingAs($this->employee)->post(route('hr.leave.recalls.withdraw', $recall))->assertForbidden();
        $this->actingAs($this->chief)->post(route('hr.leave.recalls.withdraw', $recall))->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $recall->fresh()->status);

        $this->store($this->chief)->assertSessionHasNoErrors();
        $second = LeaveRecall::where('status', 'recommended')->firstOrFail();
        $this->actingAs($this->ocd)->post(route('hr.leave.recalls.decide', $second), ['action' => 'approve', 'remarks' => 'Approved for the audit work.']);

        $this->actingAs($this->chief)->post(route('hr.leave.recalls.acknowledge', $second))->assertForbidden();
        $this->actingAs($this->employee)->post(route('hr.leave.recalls.acknowledge', $second))->assertSessionHasNoErrors();
        $this->assertNotNull($second->fresh()->acknowledged_at);
    }

    public function test_memo_download_is_limited_to_the_people_involved(): void
    {
        $recall = $this->recommended();
        $this->actingAs($this->ocd)->post(route('hr.leave.recalls.decide', $recall), ['action' => 'approve', 'remarks' => 'Approved for the audit work.']);
        $this->app->make(LeaveRecallMemoService::class)->shouldReceive('stream')->andReturn('%PDF-fake');

        foreach ([$this->employee, $this->chief, $this->ocd, $this->withRole('HR Officer', ['hr.leave.monitor.view'])] as $who) {
            $this->actingAs($who)->get(route('hr.leave.recalls.memo', $recall))->assertOk()->assertHeader('content-type', 'application/pdf');
        }
        $this->actingAs(User::factory()->create())->get(route('hr.leave.recalls.memo', $recall))->assertForbidden();
    }

    public function test_memo_is_only_for_an_approved_recall(): void
    {
        $recall = $this->recommended();

        $this->actingAs($this->ocd)->get(route('hr.leave.recalls.memo', $recall))->assertNotFound();
    }

    public function test_leave_page_carries_the_recall_action_for_the_chief_and_the_acknowledge_for_the_employee(): void
    {
        $perms = ['hr.leave.view', 'hr.leave.file'];
        $chief = $this->chief;
        $chief->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief'])->id);
        $this->grant($chief, $perms);
        $this->grant($this->employee, $perms);

        $props = fn (User $u) => $this->actingAs($u->fresh())->get(route('hr.leave.show', $this->leave))->assertOk()->viewData('page')['props'];

        $asChief = $props($chief);
        $this->assertSame([self::D1, self::D2], $asChief['recallTarget']['dates']);
        $this->assertSame(route('hr.leave.recalls.store', $this->leave), $asChief['recallTarget']['recall_url']);
        $this->assertNull($props($this->employee)['recallTarget']);

        $recall = $this->recommended();
        $this->actingAs($this->ocd)->post(route('hr.leave.recalls.decide', $recall), ['action' => 'approve', 'remarks' => 'Approved for the audit work.']);

        $mine = $props($this->employee)['recalls'];
        $this->assertCount(1, $mine);
        $this->assertSame('approved', $mine[0]['status']);
        $this->assertTrue($mine[0]['can_acknowledge']);
        $this->assertSame(route('hr.leave.recalls.memo', $recall), $mine[0]['memo_url']);
    }

    private function grant(User $user, array $perms): void
    {
        $role = Role::create(['name' => 'G'.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'HR', 'description' => $p])->id);
        }
        $user->roles()->attach($role->id);
    }

    public function test_inbox_decides_a_recall_and_shows_the_tab_to_the_director_only(): void
    {
        $recall = $this->recommended();

        $this->actingAs($this->chief)->get('/inbox')->assertInertia(fn ($p) => $p->where('tabs', fn ($t) => collect($t)->doesntContain('type', 'leave_recalls')));
        $this->actingAs($this->ocd)->get('/inbox')->assertInertia(fn ($p) => $p->where('tabs', fn ($t) => collect($t)->contains('type', 'leave_recalls')));

        $this->actingAs($this->chief)->post("/inbox/leave_recalls/{$recall->id}/approve", ['remarks' => 'Approved for the audit work.'])->assertForbidden();
        $this->actingAs($this->ocd)->post("/inbox/leave_recalls/{$recall->id}/approve", ['remarks' => 'Approved for the audit work.'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $recall->fresh()->status);
    }
}
