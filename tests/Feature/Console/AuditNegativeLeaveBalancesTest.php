<?php

namespace Tests\Feature\Console;

use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AuditNegativeLeaveBalancesTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $wl;
    private LeaveType $vl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wl = LeaveType::create([
            'code' => 'WL', 'name' => 'Wellness Leave', 'days_per_year' => 5, 'auto_grant_annual' => true,
            'is_creditable' => true, 'is_deductible' => true, 'requires_approval' => true, 'with_pay' => true,
            'is_active' => true, 'sort_order' => 18,
        ]);
        $this->vl = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);

        Storage::fake('s3');
    }

    private function employee(): User
    {
        return User::factory()->create(['emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
    }

    private function credit(User $user, LeaveType $type, array $attrs): LeaveCredit
    {
        return LeaveCredit::create(array_merge(
            ['user_id' => $user->id, 'leave_type_id' => $type->id, 'year' => 2026, 'earned' => 0, 'carried_over' => 0, 'used' => 0],
            $attrs,
        ));
    }

    private function balance(LeaveCredit $credit): float
    {
        return (float) $credit->fresh()->balance;
    }

    public function test_dry_run_lists_negative_rows_and_changes_nothing(): void
    {
        $user   = $this->employee();
        $credit = $this->credit($user, $this->wl, ['carried_over' => 2, 'used' => 3]);
        $this->assertEquals(-1.0, $this->balance($credit));

        Artisan::call('leave:audit-negative-balances');
        $out = Artisan::output();

        $this->assertStringContainsString($user->name, $out);
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertEquals(-1.0, $this->balance($credit));
        $this->assertSame(0, LeaveCreditTransaction::count());
    }

    public function test_apply_restores_wellness_leave_entitlement_with_backup_and_audit_row(): void
    {
        $user   = $this->employee();
        $credit = $this->credit($user, $this->wl, ['carried_over' => 2, 'used' => 3]);

        Artisan::call('leave:audit-negative-balances', ['--apply' => true]);

        // 5-day entitlement minus 3 used = 2 remaining.
        $this->assertEquals(2.0, $this->balance($credit));

        $tx = LeaveCreditTransaction::where('user_id', $user->id)->where('leave_type_id', $this->wl->id)->first();
        $this->assertNotNull($tx);
        $this->assertSame('ADJUSTMENT', $tx->type);
        $this->assertEquals(3.0, (float) $tx->amount);
        $this->assertEquals(2.0, (float) $tx->balance_after);

        $this->assertNotEmpty(Storage::disk('s3')->allFiles('backups/leave-audit'), 'Affected rows must be backed up before any change.');
    }

    public function test_apply_never_touches_non_wellness_negatives(): void
    {
        $user   = $this->employee();
        $credit = $this->credit($user, $this->vl, ['earned' => 1, 'used' => 3]);

        Artisan::call('leave:audit-negative-balances', ['--apply' => true]);
        $out = Artisan::output();

        $this->assertStringContainsString($user->name, $out, 'Still listed for manual review.');
        $this->assertEquals(-2.0, $this->balance($credit));
        $this->assertSame(0, LeaveCreditTransaction::count());
    }

    public function test_wellness_row_already_at_full_entitlement_is_left_for_manual_review(): void
    {
        $user   = $this->employee();
        // 5 entitled, 6 used: restoring entitlement cannot fix this — needs a human.
        $credit = $this->credit($user, $this->wl, ['earned' => 5, 'used' => 6]);

        Artisan::call('leave:audit-negative-balances', ['--apply' => true]);

        $this->assertEquals(-1.0, $this->balance($credit));
        $this->assertSame(0, LeaveCreditTransaction::count());
    }

    public function test_user_option_limits_apply_to_the_named_employees(): void
    {
        $a = $this->employee();
        $b = $this->employee();
        $ca = $this->credit($a, $this->wl, ['carried_over' => 2, 'used' => 3]);
        $cb = $this->credit($b, $this->wl, ['carried_over' => 2, 'used' => 3]);

        Artisan::call('leave:audit-negative-balances', ['--apply' => true, '--user' => [$a->id]]);

        $this->assertEquals(2.0, $this->balance($ca));
        $this->assertEquals(-1.0, $this->balance($cb));
    }

    public function test_healthy_balances_are_ignored(): void
    {
        $user   = $this->employee();
        $credit = $this->credit($user, $this->wl, ['earned' => 5, 'used' => 3]);

        Artisan::call('leave:audit-negative-balances', ['--apply' => true]);

        $this->assertEquals(2.0, $this->balance($credit));
        $this->assertSame(0, LeaveCreditTransaction::count());
    }
}
