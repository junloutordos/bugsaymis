<?php

namespace Tests\Feature\Payroll;

use App\Models\AuditLog;
use App\Models\Payroll\PayrollSignatorySlot;
use App\Models\Role;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollSignatoryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollSignatoryTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): PayrollSignatoryService
    {
        return app(PayrollSignatoryService::class);
    }

    private function slot(string $code): PayrollSignatorySlot
    {
        return PayrollSignatorySlot::where('code', $code)->firstOrFail();
    }

    private function person(string $name, string $position, string $status = 'active', string $cat = 'Plantilla Non-Teaching'): User
    {
        return User::factory()->create(['name' => $name, 'position' => $position, 'status' => $status, 'emp_category' => $cat, 'account_type' => 'employee']);
    }

    private function on(): Carbon
    {
        return Carbon::parse('2026-11-30');
    }

    public function test_the_five_slots_are_seeded_with_the_starting_positions(): void
    {
        $slots = PayrollSignatorySlot::orderBy('sign_order')->orderBy('id')->get();

        $this->assertSame(['A1', 'A2', 'B', 'C', 'D'], $slots->pluck('code')->all());
        $this->assertSame([1, 1, 2, 3, 4], $slots->pluck('sign_order')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('AO-V/HRMO Designate', $this->slot('A1')->resolver_value);
        $this->assertSame('SAO', $this->slot('A2')->resolver_value);
        $this->assertSame('Accountant II', $this->slot('B')->resolver_value);
        $this->assertSame('Director III', $this->slot('C')->resolver_value);
        $this->assertSame('Admin. Officer III/Cashier II', $this->slot('D')->resolver_value);
        $this->assertSame('position', $this->slot('B')->resolver);
    }

    public function test_position_match_ignores_case_and_spacing_and_inactive_users(): void
    {
        $this->person('Gone, Gina', 'Accountant II', 'inactive');
        $cuenca = $this->person('Cuenca, Celona Jane T.', '  accountant ii ');

        $this->assertSame($cuenca->id, $this->svc()->holder($this->slot('B'), $this->on())->id);
        $this->assertNull($this->svc()->holder($this->slot('C'), $this->on()));
    }

    public function test_several_matches_prefer_plantilla_then_the_lowest_id(): void
    {
        $this->person('Cos, Cora', 'SAO', 'active', 'COS Non Teaching');
        $first = $this->person('Plantilla, Pia', 'SAO');
        $this->person('Plantilla, Pam', 'SAO');

        $this->assertSame($first->id, $this->svc()->holder($this->slot('A2'), $this->on())->id);
    }

    public function test_an_acting_override_wins_only_inside_its_dates(): void
    {
        $this->person('Cuenca, Celona', 'Accountant II');
        $oic = $this->person('Oic, Olive', 'Accounting Staff');
        $this->svc()->update($this->slot('B'), ['acting_user_id' => $oic->id, 'acting_from' => '2026-11-10', 'acting_to' => '2026-11-20'], null);

        $this->assertSame($oic->id, $this->svc()->holder($this->slot('B')->fresh(), Carbon::parse('2026-11-15'))->id);
        $this->assertNotSame($oic->id, $this->svc()->holder($this->slot('B')->fresh(), Carbon::parse('2026-11-30'))->id);
    }

    public function test_role_and_user_resolvers(): void
    {
        $r = Role::create(['name' => 'Payroll Director Role']);
        $byRole = $this->person('Role, Ron', 'Whatever');
        $byRole->roles()->attach($r->id);
        $pinned = $this->person('Pinned, Pat', 'Other');

        $this->svc()->update($this->slot('C'), ['resolver' => 'role', 'resolver_value' => 'Payroll Director Role'], null);
        $this->svc()->update($this->slot('D'), ['resolver' => 'user', 'resolver_value' => (string) $pinned->id], null);

        $this->assertSame($byRole->id, $this->svc()->holder($this->slot('C')->fresh(), $this->on())->id);
        $this->assertSame($pinned->id, $this->svc()->holder($this->slot('D')->fresh(), $this->on())->id);
    }

    public function test_update_is_audited_and_validates_the_resolver(): void
    {
        $this->svc()->update($this->slot('A1'), ['designation' => 'HRMO'], 5);
        $this->assertSame(1, AuditLog::where('action', 'payroll_signatory_updated')->count());

        $this->expectException(\InvalidArgumentException::class);
        $this->svc()->update($this->slot('A1'), ['resolver' => 'telepathy'], 5);
    }

    public function test_snapshot_lists_every_active_slot_in_order_with_its_holder(): void
    {
        $cuenca = $this->person('Cuenca, Celona', 'Accountant II');
        $this->svc()->update($this->slot('D'), ['is_active' => false], null);

        $snap = $this->svc()->snapshotFor($this->on());

        $this->assertSame(['A1', 'A2', 'B', 'C'], array_column($snap, 'code'));
        $b = collect($snap)->firstWhere('code', 'B');
        $this->assertSame($cuenca->id, $b['user']->id);
        $this->assertSame('Cuenca, Celona', $b['name']);
        $this->assertNull(collect($snap)->firstWhere('code', 'A1')['user']);
    }
}
