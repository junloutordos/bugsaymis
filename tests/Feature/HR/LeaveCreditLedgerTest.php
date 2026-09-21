<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeaveCreditLedgerTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private LeaveType $sl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vl = $this->leaveType('VL', 'Vacation Leave', 1);
        $this->sl = $this->leaveType('SL', 'Sick Leave', 2);
    }

    private function leaveType(string $code, string $name, int $sort): LeaveType
    {
        return LeaveType::create([
            'code'              => $code,
            'name'              => $name,
            'is_creditable'     => true,
            'is_deductible'     => true,
            'requires_approval' => true,
            'with_pay'          => true,
            'is_active'         => true,
            'sort_order'        => $sort,
        ]);
    }

    private function hrUser(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.leave.credits.reports'],
            ['module' => 'HR', 'description' => 'Leave credit reports'],
        );
        $role = Role::create(['name' => 'Ledger Test HR '.uniqid()]);
        $role->permissions()->attach($permission);

        // Non-employee account type keeps the HR actor out of the directory under test.
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function employee(string $name, array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'name'         => $name,
            'emp_category' => 'Plantilla Non-Teaching',
            'account_type' => 'employee',
            'status'       => 'active',
        ], $attrs));
    }

    private function credit(User $user, LeaveType $type, float $earned, float $used = 0, ?int $year = null): LeaveCredit
    {
        return LeaveCredit::create([
            'user_id'       => $user->id,
            'leave_type_id' => $type->id,
            'year'          => $year ?? now()->year,
            'earned'        => $earned,
            'used'          => $used,
        ]);
    }

    private function tx(User $user, LeaveType $type, string $txType, float $amount, array $extra = []): LeaveCreditTransaction
    {
        return LeaveCreditTransaction::create(array_merge([
            'user_id'       => $user->id,
            'leave_type_id' => $type->id,
            'year'          => now()->year,
            'type'          => $txType,
            'amount'        => $amount,
            'balance_after' => $amount,
        ], $extra));
    }

    private function directory(User $hr, array $query = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($hr)->get(route('hr.reports.leave-credits.ledger', $query));
    }

    private function names(\Illuminate\Testing\TestResponse $response): array
    {
        return collect($response->viewData('page')['props']['employees']['data'])->pluck('name')->all();
    }

    // ── Access ────────────────────────────────────────────────────────────────

    public function test_directory_requires_reports_permission(): void
    {
        $faculty = User::factory()->create();

        $this->actingAs($faculty)->get(route('hr.reports.leave-credits.ledger'))->assertForbidden();
        $this->actingAs($faculty)->get(route('hr.leave-credits.ledger', $faculty->id))->assertForbidden();
    }

    // ── Directory ─────────────────────────────────────────────────────────────

    public function test_directory_lists_employees_including_those_without_credit_records(): void
    {
        $withCredits = $this->employee('Alice Withcredits');
        $this->credit($withCredits, $this->vl, 10, 2);
        $this->employee('Bob Norecord');
        $this->employee('Carol Nocategory', ['emp_category' => null]);

        $response = $this->directory($this->hrUser());

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('HR/Leave/Reports/Ledger')
            ->where('tab', 'employees')
            ->has('employees.data', fn (Assert $rows) => $rows->etc()));

        $names = $this->names($response);
        $this->assertContains('Alice Withcredits', $names);
        $this->assertContains('Bob Norecord', $names);
        $this->assertContains('Carol Nocategory', $names);
    }

    public function test_directory_excludes_student_and_parent_accounts(): void
    {
        $this->employee('Real Employee');
        $this->employee('Some Student', ['account_type' => 'student']);

        $names = $this->names($this->directory($this->hrUser()));

        $this->assertContains('Real Employee', $names);
        $this->assertNotContains('Some Student', $names);
    }

    public function test_directory_row_carries_pivoted_balances_and_used_total(): void
    {
        $alice = $this->employee('Alice Balances');
        $this->credit($alice, $this->vl, 10, 2.5);
        $this->credit($alice, $this->sl, 6, 1);

        $row = collect($this->directory($this->hrUser(), ['q' => 'Alice'])
            ->viewData('page')['props']['employees']['data'])->firstWhere('id', $alice->id);

        $this->assertEquals(7.5, (float) $row['vl_balance']);
        $this->assertEquals(5.0, (float) $row['sl_balance']);
        $this->assertEquals(3.5, (float) $row['used_total']);
        $this->assertSame('low', $row['balance_state']);
    }

    public function test_search_matches_name_badge_and_position(): void
    {
        $this->employee('Zed Searchable', ['badge_id' => 'BDG-777', 'position' => 'Registrar III']);
        $this->employee('Other Person', ['badge_id' => 'BDG-111', 'position' => 'Clerk']);
        $hr = $this->hrUser();

        $this->assertSame(['Zed Searchable'], $this->names($this->directory($hr, ['q' => 'Searchable'])));
        $this->assertSame(['Zed Searchable'], $this->names($this->directory($hr, ['q' => 'BDG-777'])));
        $this->assertSame(['Zed Searchable'], $this->names($this->directory($hr, ['q' => 'Registrar'])));
    }

    public function test_search_treats_like_wildcards_literally(): void
    {
        $this->employee('Percent Person');

        $this->assertSame([], $this->names($this->directory($this->hrUser(), ['q' => '%'])));
    }

    public function test_filter_by_employee_category_including_none(): void
    {
        $this->employee('Teach One', ['emp_category' => 'Plantilla Teaching']);
        $this->employee('Staff One');
        $this->employee('Blank One', ['emp_category' => '']);
        $this->employee('Null One', ['emp_category' => null]);
        $hr = $this->hrUser();

        $this->assertSame(['Teach One'], $this->names($this->directory($hr, ['emp_category' => 'Plantilla Teaching', 'q' => 'One'])));

        $none = $this->names($this->directory($hr, ['emp_category' => '__none', 'q' => 'One']));
        sort($none);
        $this->assertSame(['Blank One', 'Null One'], $none);
    }

    public function test_filter_by_division_and_inactive_default(): void
    {
        $division = Division::create(['division_name' => 'Curriculum Division', 'acronym' => 'CID', 'status' => 'active']);
        $this->employee('In Division', ['division_id' => $division->id]);
        $this->employee('No Division');
        $this->employee('Gone Employee', ['status' => 'inactive', 'division_id' => $division->id]);
        $hr = $this->hrUser();

        $this->assertSame(['In Division'], $this->names($this->directory($hr, ['division_id' => $division->id])));

        $withInactive = $this->names($this->directory($hr, ['division_id' => $division->id, 'include_inactive' => 1]));
        sort($withInactive);
        $this->assertSame(['Gone Employee', 'In Division'], $withInactive);
    }

    public function test_balance_status_filters(): void
    {
        $low  = $this->employee('Low Balance');
        $zero = $this->employee('Zero Balance');
        $good = $this->employee('Good Balance');
        $none = $this->employee('No Record');
        $teacher = $this->employee('Teacher NoRecord', ['emp_category' => 'COS Teaching']);
        $this->credit($low, $this->vl, 4);
        $this->credit($zero, $this->vl, 3, 3);
        $this->credit($good, $this->vl, 20);
        $hr = $this->hrUser();

        $this->assertSame(['Low Balance'], $this->names($this->directory($hr, ['balance_status' => 'low'])));
        $this->assertSame(['Zero Balance'], $this->names($this->directory($hr, ['balance_status' => 'zero'])));
        // Teaching staff without VL/SL rows are expected — not flagged as "no record".
        $this->assertSame(['No Record'], $this->names($this->directory($hr, ['balance_status' => 'none'])));
    }

    public function test_year_scopes_balances(): void
    {
        $emp = $this->employee('Year Scoped');
        $this->credit($emp, $this->vl, 12, 0, now()->year - 1);
        $hr = $this->hrUser();

        $currentRow = collect($this->directory($hr, ['q' => 'Year Scoped'])
            ->viewData('page')['props']['employees']['data'])->first();
        $this->assertNull($currentRow['vl_balance']);

        $lastYearRow = collect($this->directory($hr, ['q' => 'Year Scoped', 'year' => now()->year - 1])
            ->viewData('page')['props']['employees']['data'])->first();
        $this->assertEquals(12.0, (float) $lastYearRow['vl_balance']);
    }

    public function test_sort_by_vl_balance_descending_puts_null_last(): void
    {
        $a = $this->employee('Sort A');
        $b = $this->employee('Sort B');
        $this->employee('Sort C');
        $this->credit($a, $this->vl, 5);
        $this->credit($b, $this->vl, 9);

        $names = $this->names($this->directory($this->hrUser(), ['q' => 'Sort', 'sort' => 'vl', 'dir' => 'desc']));

        $this->assertSame(['Sort B', 'Sort A', 'Sort C'], $names);
    }

    public function test_service_credit_balance_is_reported_for_teaching_staff(): void
    {
        $teacher = $this->employee('Service Teacher', ['emp_category' => 'Plantilla Teaching']);
        ServiceCreditRecord::create([
            'user_id'         => $teacher->id,
            'service_date'    => now()->subDays(3)->toDateString(),
            'service_type'    => 'school_activity',
            'hours_rendered'  => 8,
            'days_equivalent' => 1.5,
            'status'          => 'approved',
        ]);

        $row = collect($this->directory($this->hrUser(), ['q' => 'Service Teacher'])
            ->viewData('page')['props']['employees']['data'])->first();

        $this->assertEquals(1.5, (float) $row['sc_balance']);
        $this->assertSame('service', $row['balance_state']);
    }

    public function test_kpis_reflect_the_filtered_set(): void
    {
        $a = $this->employee('Kpi A');
        $b = $this->employee('Kpi B');
        $this->credit($a, $this->vl, 10, 4);
        $this->credit($b, $this->vl, 3, 0);
        $this->employee('Kpi C');

        $this->directory($this->hrUser(), ['q' => 'Kpi'])->assertInertia(fn (Assert $page) => $page
            ->where('kpis.employees', 3)
            ->where('kpis.vl_total', fn ($v) => abs((float) $v - 9.0) < 0.0001)
            ->where('kpis.used_total', fn ($v) => abs((float) $v - 4.0) < 0.0001)
            ->where('kpis.low', 1)
            ->where('kpis.none', 1));
    }

    // ── All Transactions tab ──────────────────────────────────────────────────

    public function test_transactions_tab_applies_all_filters_to_rows_and_summary(): void
    {
        $alice = $this->employee('Tx Alice');
        $bob   = $this->employee('Tx Bob');
        $this->tx($alice, $this->vl, 'ACCRUAL', 1.25, ['remarks' => 'Monthly accrual — 2026-7']);
        $this->tx($alice, $this->sl, 'DEDUCTION', -1, ['remarks' => 'Sick day']);
        $this->tx($bob, $this->vl, 'ACCRUAL', 1.25);
        $hr = $this->hrUser();

        $this->directory($hr, ['tab' => 'transactions', 'type' => 'DEDUCTION'])->assertInertia(fn (Assert $page) => $page
            ->where('tab', 'transactions')
            ->has('transactions.data', 1)
            ->where('transactions.data.0.type', 'DEDUCTION')
            ->has('summary', 1));

        $this->directory($hr, ['tab' => 'transactions', 'q' => 'Tx Bob'])->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 1)
            ->where('transactions.data.0.user.name', 'Tx Bob'));

        $this->directory($hr, ['tab' => 'transactions', 'q' => 'Sick day'])->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 1));

        $this->directory($hr, ['tab' => 'transactions', 'leave_type_id' => $this->sl->id])->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 1));
    }

    public function test_transactions_tab_date_range_also_limits_the_summary_chips(): void
    {
        $alice = $this->employee('Range Alice');
        $old   = $this->tx($alice, $this->vl, 'ACCRUAL', 1.25);
        $old->forceFill(['created_at' => now()->subMonths(3)])->save();
        $this->tx($alice, $this->vl, 'ACCRUAL', 1.25);

        $this->directory($this->hrUser(), [
            'tab'       => 'transactions',
            'date_from' => now()->subDay()->toDateString(),
        ])->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 1)
            ->where('summary.0.count', 1));
    }

    // ── Full Ledger ───────────────────────────────────────────────────────────

    public function test_full_ledger_filters_by_type_leave_type_dates_and_remarks(): void
    {
        $emp = $this->employee('Full Ledger Emp');
        $other = $this->employee('Someone Else');
        $this->tx($emp, $this->vl, 'ACCRUAL', 1.25, ['remarks' => 'Monthly accrual']);
        $this->tx($emp, $this->sl, 'DEDUCTION', -2, ['remarks' => 'Flu leave']);
        $this->tx($other, $this->vl, 'ACCRUAL', 1.25);
        $hr = $this->hrUser();

        $this->actingAs($hr)->get(route('hr.leave-credits.ledger', $emp->id))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/Credits/Ledger')
                ->has('transactions.data', 2));

        $this->actingAs($hr)->get(route('hr.leave-credits.ledger', [$emp->id, 'type' => 'DEDUCTION']))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1));

        $this->actingAs($hr)->get(route('hr.leave-credits.ledger', [$emp->id, 'leave_type_id' => $this->vl->id]))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1));

        $this->actingAs($hr)->get(route('hr.leave-credits.ledger', [$emp->id, 'q' => 'flu']))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1));

        $this->actingAs($hr)->get(route('hr.leave-credits.ledger', [$emp->id, 'date_from' => now()->addDay()->toDateString()]))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 0));
    }

    public function test_full_ledger_all_years_includes_every_year(): void
    {
        $emp = $this->employee('All Years Emp');
        $this->tx($emp, $this->vl, 'ACCRUAL', 1.25);
        $this->tx($emp, $this->vl, 'INITIAL', 5, ['year' => now()->year - 1]);
        $hr = $this->hrUser();

        $this->actingAs($hr)->get(route('hr.leave-credits.ledger', $emp->id))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1));

        $this->actingAs($hr)->get(route('hr.leave-credits.ledger', [$emp->id, 'year' => 'all']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('transactions.data', 2)
                ->where('year', 'all'));
    }

    public function test_full_ledger_links_deductions_to_leave_application_and_lists_service_credits(): void
    {
        $teacher = $this->employee('Ledger Teacher', ['emp_category' => 'Plantilla Teaching']);
        $this->tx($teacher, $this->sl, 'DEDUCTION', -1, [
            'referenceable_type' => \App\Models\HR\LeaveApplication::class,
            'referenceable_id'   => 4242,
        ]);
        ServiceCreditRecord::create([
            'user_id'         => $teacher->id,
            'service_date'    => now()->subDays(2)->toDateString(),
            'service_type'    => 'school_activity',
            'hours_rendered'  => 8,
            'days_equivalent' => 1,
            'status'          => 'approved',
        ]);

        $this->actingAs($this->hrUser())->get(route('hr.leave-credits.ledger', $teacher->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transactions.data.0.leave_application_id', 4242)
                ->has('serviceCredits', 1)
                ->where('employee.id', $teacher->id));
    }

    public function test_invalid_filter_values_are_rejected(): void
    {
        $emp = $this->employee('Validation Emp');
        $hr  = $this->hrUser();

        $this->actingAs($hr)->get(route('hr.leave-credits.ledger', [$emp->id, 'type' => 'BOGUS']))
            ->assertSessionHasErrors('type');

        $this->actingAs($hr)->get(route('hr.reports.leave-credits.ledger', ['sort' => 'password']))
            ->assertSessionHasErrors('sort');
    }

    public function test_cos_rows_show_not_entitled_and_are_exempt_from_no_record(): void
    {
        $cos      = $this->employee('Cathy Cos', ['emp_category' => 'COS Non Teaching']);
        $cosStale = $this->employee('Carl Stale', ['emp_category' => 'COS Non Teaching']);
        $this->credit($cosStale, $this->vl, 10);   // residue from before the entitlement change
        $plain    = $this->employee('Pat Plain');  // Plantilla Non-Teaching, no record

        $response = $this->directory($this->hrUser());
        $props    = $response->viewData('page')['props'];
        $rows     = collect($props['employees']['data']);

        $this->assertSame('not_entitled', $rows->firstWhere('id', $cos->id)['balance_state']);
        $this->assertSame('not_entitled', $rows->firstWhere('id', $cosStale->id)['balance_state']);
        $this->assertTrue($rows->firstWhere('id', $cos->id)['is_cos']);
        $this->assertSame('none', $rows->firstWhere('id', $plain->id)['balance_state']);

        // "No record" KPI and filter count only the Plantilla Non-Teaching employee.
        $this->assertSame(1, $props['kpis']['none']);
        $this->assertSame(['Pat Plain'], $this->names($this->directory($this->hrUser(), ['balance_status' => 'none'])));
    }

    public function test_accrual_and_utilization_reports_exclude_cos(): void
    {
        $hr  = $this->hrUser();
        $pnt = $this->employee('Nina Plantilla');
        $cos = $this->employee('Cody Cos', ['emp_category' => 'COS Non Teaching']);
        foreach ([$pnt, $cos] as $user) {
            $this->credit($user, $this->vl, 5);
            $this->tx($user, $this->vl, 'ACCRUAL', 1.25);
        }

        $accrual = $this->actingAs($hr)->get(route('hr.reports.leave-credits.accrual'))
            ->viewData('page')['props']['rows']['data'];
        $this->assertSame([$pnt->id], collect($accrual)->pluck('user_id')->all());

        $utilization = $this->actingAs($hr)->get(route('hr.reports.leave-credits.utilization'))
            ->viewData('page')['props']['credits']['data'];
        $this->assertSame([$pnt->id], collect($utilization)->pluck('user_id')->all());
    }
}
