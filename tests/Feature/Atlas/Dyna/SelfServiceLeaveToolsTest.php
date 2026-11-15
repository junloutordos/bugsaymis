<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\GetMyLeaveApplicationsTool;
use App\Services\Atlas\Dyna\Tools\GetMyLeaveCreditsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Atlas\Dyna\Concerns\AssertsJsonSafeToolResult;
use Tests\TestCase;

class SelfServiceLeaveToolsTest extends TestCase
{
    use AssertsJsonSafeToolResult;
    use RefreshDatabase;

    private function credit(User $user, string $code, string $name, float $earned, float $used, float $carried = 0): void
    {
        $type = LeaveType::factory()->create(['code' => $code, 'name' => $name, 'is_active' => true]);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $type->id, 'year' => now()->year, 'earned' => $earned, 'carried_over' => $carried, 'used' => $used, 'forfeited' => 0, 'monetized' => 0, 'balance' => $earned + $carried - $used]);
    }

    public function test_my_leave_credits_is_a_table_of_my_own_credits_with_totals_and_the_definition(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $this->credit($me, 'VL', 'Vacation Leave', 15, 2.5);
        $this->credit($me, 'SL', 'Sick Leave', 15, 1, 2);
        $this->credit($other, 'XX', 'Other Persons Leave', 99, 0);

        $out = app(GetMyLeaveCreditsTool::class)->execute($me, []);

        $this->assertNoNonScalarLeaves($out);
        $this->assertSame(12.5, $out['balances']['VL']['balance']);
        $this->assertArrayNotHasKey('XX', $out['balances'], "someone else's credits must never appear");

        $table = $out['ui'][0];
        $this->assertSame('table', $table['type']);
        $this->assertSame(['Vacation Leave', 'Sick Leave'], array_column($table['rows'], 'type'));
        $this->assertEquals(['earned' => 32.0, 'used' => 3.5, 'balance' => 28.5], $table['totals']);
        $this->assertStringContainsString('earned + carried over', $out['definition']);
    }

    public function test_contract_of_service_staff_are_told_they_do_not_earn_credits(): void
    {
        $cos = User::factory()->create(['emp_category' => 'COS Non Teaching']);

        $out = app(GetMyLeaveCreditsTool::class)->execute($cos, []);

        $this->assertStringContainsString('do not earn', $out['note']);
        $this->assertArrayNotHasKey('ui', $out);
    }

    public function test_my_leave_applications_lists_only_mine_newest_first_with_a_count_by_status(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $vl = LeaveType::factory()->create(['code' => 'VL', 'name' => 'Vacation Leave', 'is_active' => true]);
        $a = LeaveApplication::factory()->create(['user_id' => $me->id, 'leave_type_id' => $vl->id, 'date_from' => '2026-10-05', 'date_to' => '2026-10-06', 'days_applied' => 2, 'status' => 'approved']);
        $b = LeaveApplication::factory()->create(['user_id' => $me->id, 'leave_type_id' => $vl->id, 'date_from' => '2026-11-20', 'date_to' => '2026-11-20', 'days_applied' => 1, 'status' => 'pending']);
        LeaveApplication::factory()->create(['user_id' => $other->id, 'leave_type_id' => $vl->id, 'status' => 'pending']);

        $out = app(GetMyLeaveApplicationsTool::class)->execute($me, []);

        $this->assertNoNonScalarLeaves($out);
        $this->assertEquals(['pending' => 1, 'approved' => 1], $out['count_by_status']);
        $rows = $out['ui'][0]['rows'];
        $this->assertCount(2, $rows);
        $this->assertSame('2026-11-20', $rows[0]['from'], 'newest first');
        $this->assertSame('Pending', $rows[0]['status']);
    }

    public function test_my_leave_applications_can_filter_by_status(): void
    {
        $me = User::factory()->create();
        $vl = LeaveType::factory()->create(['code' => 'VL', 'name' => 'Vacation Leave', 'is_active' => true]);
        LeaveApplication::factory()->create(['user_id' => $me->id, 'leave_type_id' => $vl->id, 'status' => 'approved']);
        LeaveApplication::factory()->create(['user_id' => $me->id, 'leave_type_id' => $vl->id, 'status' => 'pending']);

        $out = app(GetMyLeaveApplicationsTool::class)->execute($me, ['status' => 'approved']);

        $this->assertCount(1, $out['ui'][0]['rows']);
    }

    public function test_the_self_service_tools_are_open_to_every_dyna_user(): void
    {
        $registry = app(DynaToolRegistry::class);
        $plain = User::factory()->create();

        $this->assertTrue($registry->allows($plain, 'get_my_leave_credits'));
        $this->assertTrue($registry->allows($plain, 'get_my_leave_applications'));
    }
}
