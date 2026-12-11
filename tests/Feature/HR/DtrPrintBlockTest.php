<?php

namespace Tests\Feature\HR;

use App\Models\HR\GatePassReturnReminder;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

class DtrPrintBlockTest extends GatePassReturnTestCase
{
    private function viewer(): User
    {
        return $this->holder('hr.dtr.view');
    }

    private function prints(User $employee): array
    {
        return [
            route('hr.dtr.print', $employee->id).'?month=2026-11',
            route('hr.dtr.checklist', $employee->id).'?month=2026-11',
        ];
    }

    private function assertHeld($response): void
    {
        $response->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('HR/DTR/PrintBlocked')->has('passes', 1)->missing('records'));
    }

    public function test_every_print_route_is_held_only_while_the_block_is_on(): void
    {
        $employee = $this->holder('dtr.view_own');
        $this->pass($employee, '2026-11-05');
        $viewer = $this->viewer();
        $own = route('hr.my-dtr.checklist').'?month=2026-11';

        [$csc, $checklist] = $this->prints($employee);
        $this->actingAs($viewer)->get($csc)->assertInertia(fn (AssertableInertia $p) => $p->component('HR/DTR/PrintCsc'));
        $this->actingAs($viewer)->get($checklist)->assertInertia(fn (AssertableInertia $p) => $p->component('HR/DTR/PrintChecklist'));
        $this->actingAs($employee)->get($own)->assertInertia(fn (AssertableInertia $p) => $p->component('HR/DTR/PrintChecklist'));

        $this->blockOn();

        foreach ($this->prints($employee) as $url) {
            $this->assertHeld($this->actingAs($viewer)->get($url));
        }
        $this->assertHeld($this->actingAs($employee)->get($own));
    }

    public function test_only_the_period_holding_the_pass_is_held(): void
    {
        $employee = $this->employee(['emp_category' => 'COS Teaching']);
        $this->pass($employee, '2026-11-05');
        $this->blockOn();
        $viewer = $this->viewer();

        $this->actingAs($viewer)->get(route('hr.dtr.print', $employee->id).'?month=2026-10')
            ->assertInertia(fn (AssertableInertia $p) => $p->component('HR/DTR/PrintCsc'));
        $this->actingAs($viewer)->get(route('hr.dtr.checklist', $employee->id).'?date_from=2026-11-06&date_to=2026-12-05')
            ->assertInertia(fn (AssertableInertia $p) => $p->component('HR/DTR/PrintChecklist'));
        $this->assertHeld($this->actingAs($viewer)->get(route('hr.dtr.checklist', $employee->id).'?date_from=2026-10-20&date_to=2026-11-05'));
    }

    public function test_a_batch_prints_everyone_else_and_names_who_was_held(): void
    {
        $held = $this->employee(['name' => 'Held Person']);
        $this->pass($held, '2026-11-05');
        $this->blockOn();
        $viewer = $this->viewer();

        $this->actingAs($viewer)->get(route('hr.dtr.print.batch').'?month=2026-11')
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('HR/DTR/PrintBatch')
                ->where('held.0.user_id', $held->id)
                ->has('held', 1)
                ->where('employees', fn ($rows) => ! collect($rows)->pluck('user.id')->contains($held->id)));

        $this->actingAs($viewer)->get(route('hr.dtr.print.batch').'?month=2026-11&user_id='.$held->id)
            ->assertInertia(fn (AssertableInertia $p) => $p->has('employees', 0)->has('held', 1));
    }

    public function test_a_large_batch_checks_the_gate_passes_in_one_pass(): void
    {
        foreach (range(1, 12) as $i) {
            $this->pass($this->employee(), '2026-11-05');
        }
        $this->blockOn();
        $viewer = $this->viewer();

        \Illuminate\Support\Facades\DB::enableQueryLog();
        app(\App\Services\HR\GatePassReturnService::class)->blockingForMany(User::all(), '2026-11-01', '2026-11-30');

        $this->assertLessThanOrEqual(8, count(\Illuminate\Support\Facades\DB::getQueryLog()));
    }

    public function test_an_administrator_is_held_too(): void
    {
        $employee = $this->employee();
        $this->pass($employee, '2026-11-05');
        $this->blockOn();
        $admin = $this->employee();
        $admin->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator']));

        $this->assertHeld($this->actingAs($admin)->get($this->prints($employee)[0]));
    }

    public function test_hr_releases_with_a_reason_but_never_their_own(): void
    {
        $employee = $this->employee();
        $this->pass($employee, '2026-11-05');
        $this->blockOn();
        $hr = $this->hr();
        $own = $this->hr();
        $this->pass($own, '2026-11-05');

        $this->actingAs($hr)->postJson(route('gatepass.returns.release'), ['user_id' => $employee->id])->assertStatus(422);
        $this->actingAs($own)->post(route('gatepass.returns.release'), ['user_id' => $own->id, 'reason' => 'Payroll cut-off'])->assertForbidden();
        $this->actingAs($hr)->post(route('gatepass.returns.release'), ['user_id' => $employee->id, 'reason' => 'Payroll cut-off'])->assertRedirect();

        $this->actingAs($this->viewer())->get($this->prints($employee)[0])
            ->assertInertia(fn (AssertableInertia $p) => $p->component('HR/DTR/PrintCsc'));
    }

    public function test_a_held_print_tells_the_employee_once_a_day(): void
    {
        $employee = $this->employee();
        $this->pass($employee, '2026-11-05');
        $this->blockOn();
        $viewer = $this->viewer();

        $this->actingAs($viewer)->get($this->prints($employee)[0]);
        $this->actingAs($viewer)->get($this->prints($employee)[1]);

        $this->assertSame(1, $employee->notifications()->count());
        $this->assertSame(1, GatePassReturnReminder::where('kind', 'blocked_print')->count());
    }

    public function test_the_employee_is_warned_on_their_own_pages(): void
    {
        $employee = $this->holder('dtr.view_own');
        $this->pass($employee, '2026-11-05');
        $this->blockOn();

        foreach ([route('hr.my-dtr.index'), route('gatepass.index')] as $url) {
            $this->actingAs($employee)->get($url)->assertInertia(fn (AssertableInertia $p) => $p
                ->has('unreturned.passes', 1)->where('unreturned.holds_dtr', true));
        }
    }
}
