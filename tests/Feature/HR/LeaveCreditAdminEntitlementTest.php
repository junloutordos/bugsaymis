<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\LeaveCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class LeaveCreditAdminEntitlementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([['VL', 'Vacation Leave', 1], ['SL', 'Sick Leave', 2], ['WL', 'Wellness Leave', 3]] as [$code, $name, $sort]) {
            LeaveType::create([
                'code' => $code, 'name' => $name, 'is_creditable' => true, 'is_deductible' => true,
                'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => $sort,
            ]);
        }
    }

    private function hr(): User
    {
        $role = Role::create(['name' => 'Credit Admin Entitlement '.uniqid()]);
        foreach (['hr.leave.credits.manage', 'hr.leave.credits.service'] as $name) {
            $perm = Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name]);
            $role->permissions()->attach($perm);
        }
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function employee(string $name, ?string $category): User
    {
        return User::factory()->create([
            'name' => $name, 'emp_category' => $category, 'account_type' => 'employee', 'status' => 'active',
        ]);
    }

    private function seedFiveCategories(): void
    {
        $this->employee('Alpha Pnt', 'Plantilla Non-Teaching');
        $this->employee('Bravo Pt', 'Plantilla Teaching');
        $this->employee('Charlie Cos', 'COS Teaching');
        $this->employee('Delta Cosnt', 'COS Non Teaching');
        $this->employee('Echo None', null);
    }

    public function test_initialize_picker_lists_only_plantilla_employees(): void
    {
        $this->seedFiveCategories();

        $this->actingAs($this->hr())->get(route('hr.leave-credits.initialize'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/Credits/Initialize')
                ->has('employees.data', 2)
                ->where('employees.data.0.name', 'Alpha Pnt')
                ->where('employees.data.1.name', 'Bravo Pt'));
    }

    public function test_adjust_picker_lists_only_plantilla_employees(): void
    {
        $this->seedFiveCategories();

        $this->actingAs($this->hr())->get(route('hr.leave-credits.adjust'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('employees.data', 2)
                ->where('employees.data.0.name', 'Alpha Pnt')
                ->where('employees.data.1.name', 'Bravo Pt'));
    }

    public function test_initialize_rejects_cos_and_uncategorised_employees(): void
    {
        $hr = $this->hr();

        foreach (['COS Non Teaching', 'COS Teaching', null] as $category) {
            $target = $this->employee('Target '.uniqid(), $category);

            $this->actingAs($hr)->post(route('hr.leave-credits.initialize.store'), [
                'user_id' => $target->id, 'year' => 2026, 'remarks' => 'legacy',
                'balances' => [['leave_type_code' => 'VL', 'amount' => 10]],
            ])->assertSessionHas('error');

            $this->assertSame(0, LeaveCredit::where('user_id', $target->id)->count());
        }
    }

    public function test_initialize_rejects_service_credit_balance_for_cos_teaching(): void
    {
        $cos = $this->employee('Cos Teacher', 'COS Teaching');

        $this->actingAs($this->hr())->post(route('hr.leave-credits.initialize.store'), [
            'user_id' => $cos->id, 'year' => 2026, 'remarks' => 'legacy', 'sc_balance' => 2,
            'balances' => [['leave_type_code' => 'WL', 'amount' => 0]],
        ])->assertSessionHas('error');

        $this->assertSame(0, ServiceCreditRecord::where('user_id', $cos->id)->count());
    }

    public function test_initialize_still_accepts_service_credit_balance_for_plantilla_teaching(): void
    {
        $teacher = $this->employee('Plantilla Teacher', 'Plantilla Teaching');

        $this->actingAs($this->hr())->post(route('hr.leave-credits.initialize.store'), [
            'user_id' => $teacher->id, 'year' => 2026, 'remarks' => 'opening', 'sc_balance' => 2,
            'balances' => [['leave_type_code' => 'WL', 'amount' => 0]],
        ])->assertSessionHas('success');

        $this->assertSame(1, ServiceCreditRecord::where('user_id', $teacher->id)->where('status', 'approved')->count());
    }

    public function test_adjust_rejects_cos_but_accepts_plantilla_non_teaching(): void
    {
        $hr   = $this->hr();
        $cos  = $this->employee('Cos Person', 'COS Non Teaching');
        $pnt  = $this->employee('Plantilla Person', 'Plantilla Non-Teaching');
        $base = ['year' => 2026, 'leave_type_code' => 'VL', 'amount' => 1, 'remarks' => 'correction'];

        $this->actingAs($hr)->post(route('hr.leave-credits.adjust.store'), $base + ['user_id' => $cos->id])
            ->assertSessionHas('error');
        $this->assertSame(0, LeaveCreditTransaction::where('user_id', $cos->id)->count());

        $this->actingAs($hr)->post(route('hr.leave-credits.adjust.store'), $base + ['user_id' => $pnt->id])
            ->assertSessionHas('success');
        $this->assertSame(1, LeaveCreditTransaction::where('user_id', $pnt->id)->where('type', 'ADJUSTMENT')->count());
    }

    public function test_service_credit_service_methods_reject_cos_teaching(): void
    {
        $svc = app(LeaveCreditService::class);
        $cos = $this->employee('Cos Teacher', 'COS Teaching');

        try {
            $svc->addServiceCredits($cos->id, 8, 'other', '2026-09-15');
            $this->fail('addServiceCredits should reject COS Teaching');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Plantilla Teaching', $e->getMessage());
        }

        $record = ServiceCreditRecord::create([
            'user_id' => $cos->id, 'service_date' => '2026-09-01', 'service_type' => 'other',
            'hours_rendered' => 8, 'days_equivalent' => 1, 'status' => 'pending', 'expires_at' => '2027-09-01',
        ]);

        $this->actingAs($this->hr())->post(route('hr.leave-credits.service-credits.approve', $record))
            ->assertSessionHas('error');
        $this->assertSame('pending', $record->refresh()->status);
    }
}
