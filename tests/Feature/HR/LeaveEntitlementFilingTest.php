<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\LeaveCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeaveEntitlementFilingTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vl = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    private function actor(?string $category, string $permission): User
    {
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'HR', 'description' => $permission]);
        $role = Role::create(['name' => 'Entitlement Filing '.uniqid()]);
        $role->permissions()->attach($perm);

        $user = User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_check_balance_reports_cos_as_not_entitled(): void
    {
        $cos = $this->actor('COS Non Teaching', 'hr.leave.file');

        $response = $this->actingAs($cos)
            ->getJson(route('hr.leave.balance.check', ['leave_type_id' => $this->vl->id, 'days' => 2]))
            ->assertOk()
            ->assertJsonPath('not_entitled', true)
            ->assertJsonPath('sufficient', false);

        $this->assertEquals(2, $response->json('lwop_days'));
    }

    public function test_check_balance_is_unchanged_for_plantilla_non_teaching(): void
    {
        $user = $this->actor('Plantilla Non-Teaching', 'hr.leave.file');
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => now()->year, 'earned' => 3]);

        $response = $this->actingAs($user)
            ->getJson(route('hr.leave.balance.check', ['leave_type_id' => $this->vl->id, 'days' => 2]))
            ->assertOk()
            ->assertJsonPath('sufficient', true);

        $this->assertArrayNotHasKey('not_entitled', $response->json());
    }

    public function test_create_page_marks_cos_and_hides_credits(): void
    {
        $cos = $this->actor('COS Teaching', 'hr.leave.file');
        LeaveCredit::create(['user_id' => $cos->id, 'leave_type_id' => $this->vl->id, 'year' => now()->year, 'earned' => 9]);

        $this->actingAs($cos)->get(route('hr.leave.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/Create')
                ->where('isCos', true)
                ->where('isTeaching', false)
                ->where('credits', [])
                ->where('cosNotice', LeaveCreditService::COS_WITHOUT_PAY_NOTICE));
    }

    public function test_create_page_keeps_teaching_flag_for_plantilla_teaching(): void
    {
        $teacher = $this->actor('Plantilla Teaching', 'hr.leave.file');

        $this->actingAs($teacher)->get(route('hr.leave.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('isCos', false)
                ->where('isTeaching', true)
                ->where('cosNotice', null));
    }

    public function test_my_credits_hides_service_credits_for_cos_teaching(): void
    {
        $cos = $this->actor('COS Teaching', 'hr.leave.credits.view');
        ServiceCreditRecord::create([
            'user_id' => $cos->id, 'service_date' => '2026-09-01', 'service_type' => 'other',
            'hours_rendered' => 8, 'days_equivalent' => 1, 'status' => 'approved', 'expires_at' => '2027-09-01',
        ]);

        $this->actingAs($cos)->get(route('hr.leave-credits.my'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/MyCredits')
                ->where('isCos', true)
                ->where('isTeaching', false)
                ->where('serviceRecords', []));
    }

    public function test_cos_teaching_cannot_file_service_credits_but_plantilla_teaching_can(): void
    {
        $payload = ['service_date' => '2026-09-15', 'service_type' => 'other', 'hours_rendered' => 8];

        $cos = $this->actor('COS Teaching', 'hr.leave.credits.view');
        $this->actingAs($cos)->post(route('hr.leave-credits.my.service-credits.store'), $payload)->assertForbidden();
        $this->assertSame(0, ServiceCreditRecord::where('user_id', $cos->id)->count());

        $teacher = $this->actor('Plantilla Teaching', 'hr.leave.credits.view');
        $this->actingAs($teacher)->post(route('hr.leave-credits.my.service-credits.store'), $payload)->assertRedirect();
        $this->assertSame(1, ServiceCreditRecord::where('user_id', $teacher->id)->where('status', 'pending')->count());
    }
}
