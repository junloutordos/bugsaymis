<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveType;
use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class LeaveTardinessPostingTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private LeaveType $sl;
    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);
        Carbon::setTestNow('2026-10-05 09:00:00');   // September has ended

        foreach ([['VL', 'Vacation Leave', 1], ['SL', 'Sick Leave', 2]] as [$code, $name, $sort]) {
            $type = LeaveType::create([
                'code' => $code, 'name' => $name, 'is_creditable' => true, 'is_deductible' => true,
                'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => $sort,
            ]);
            $code === 'VL' ? $this->vl = $type : $this->sl = $type;
        }
        $this->hr = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): LeaveTardinessService
    {
        return app(LeaveTardinessService::class);
    }

    private function employee(string $category = 'Plantilla Non-Teaching'): User
    {
        return User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
    }

    private function credit(User $user, LeaveType $type, float $earned): void
    {
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $type->id, 'year' => 2026, 'earned' => $earned]);
    }

    /** 245 minutes over three days → CSC 0.510 day. */
    private function lates245(User $user, bool $locked = true): void
    {
        foreach ([['2026-09-01', 100, 0], ['2026-09-02', 90, 15], ['2026-09-03', 0, 40]] as [$date, $late, $ut]) {
            DtrRecord::create(['user_id' => $user->id, 'work_date' => $date, 'late_minutes' => $late, 'undertime_minutes' => $ut, 'is_locked' => $locked]);
        }
    }

    private function payrollItem(User $user, float $basic): void
    {
        $batch = PayrollBatch::create([
            'payroll_no' => 'T-'.uniqid(), 'disbursement_type' => ['monthly_salary'], 'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
            'month' => 8, 'year' => 2026, 'uploaded_by' => User::factory()->create()->id,
        ]);
        PayrollItem::create(['batch_id' => $batch->id, 'month' => 8, 'year' => 2026, 'matched_user_id' => $user->id, 'basic_salary' => $basic]);
    }

    private function draft(User $user): LeaveTardinessDeduction
    {
        return $this->service()->prepareFor($user, 2026, 9);
    }

    public function test_track_a_post_deducts_vl_and_links_the_ledger_row(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);

        $posted = $this->service()->post($this->draft($user), $this->hr->id);

        $this->assertSame('posted', $posted->status);
        $this->assertSame($this->hr->id, $posted->posted_by);
        $credit = LeaveCredit::where('user_id', $user->id)->where('leave_type_id', $this->vl->id)->first();
        $this->assertEquals(0.51, (float) $credit->used);
        $this->assertEquals(4.49, (float) $credit->balance);

        $tx = LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'DEDUCTION')->sole();
        $this->assertEquals(-0.51, (float) $tx->amount);
        $this->assertSame(LeaveTardinessDeduction::class, $tx->referenceable_type);
        $this->assertSame($posted->id, (int) $tx->referenceable_id);
        $this->assertSame($tx->id, (int) $posted->vl_transaction_id);
        $this->assertStringContainsString('245 min = 0.510 day', $tx->remarks);
    }

    public function test_partial_vl_coverage_deducts_what_is_left_and_notes_the_lwop(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 0.3);
        $this->payrollItem($user, 22000);
        $this->lates245($user);

        $posted = $this->service()->post($this->draft($user), $this->hr->id);

        $tx = LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'DEDUCTION')->sole();
        $this->assertEquals(-0.3, (float) $tx->amount);
        $this->assertStringContainsString('0.210 day without pay', $tx->remarks);
        $this->assertEquals(210.00, (float) $posted->salary_deduction_amount);
        $this->assertEquals(0.0, (float) LeaveCredit::where('user_id', $user->id)->where('leave_type_id', $this->vl->id)->value('balance'));
    }

    public function test_sl_charged_lines_post_a_separate_sl_deduction(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->credit($user, $this->sl, 5);
        $this->lates245($user);
        $draft = $this->draft($user);
        $draft->lines()->where('work_date', '2026-09-03')->first()->update(['charge_to' => 'SL']);

        $posted = $this->service()->post($draft, $this->hr->id);

        $this->assertNotNull($posted->vl_transaction_id);
        $this->assertNotNull($posted->sl_transaction_id);
        $this->assertEquals(-0.083, (float) LeaveCreditTransaction::find($posted->sl_transaction_id)->amount);
        $this->assertEquals(-0.427, (float) LeaveCreditTransaction::find($posted->vl_transaction_id)->amount);
    }

    public function test_track_b_post_writes_no_ledger_rows(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $this->payrollItem($teacher, 33000);
        $this->lates245($teacher);

        $posted = $this->service()->post($this->draft($teacher), $this->hr->id);

        $this->assertSame('posted', $posted->status);
        $this->assertEquals(765.00, (float) $posted->salary_deduction_amount);
        $this->assertSame(0, LeaveCreditTransaction::count());
        $this->assertSame(0, LeaveCredit::count());
    }

    public function test_a_row_that_needs_a_salary_but_has_none_cannot_be_posted(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $this->lates245($teacher);
        $draft = $this->draft($teacher);

        try {
            $this->service()->post($draft, $this->hr->id);
            $this->fail('Posting without a salary must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no monthly salary', $e->getMessage());
        }

        $this->assertSame('draft', $draft->fresh()->status);

        $this->service()->setManualSalary($draft, 33000);
        $this->assertSame('posted', $this->service()->post($draft->fresh(), $this->hr->id)->status);
    }

    public function test_warnings_block_posting_until_overridden(): void
    {
        Carbon::setTestNow('2026-09-15 09:00:00');   // September has not ended
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user, locked: false);
        $draft = $this->draft($user);

        $codes = array_column($this->service()->warnings($draft), 'code');
        $this->assertEqualsCanonicalizing(['month_not_ended', 'unlocked_dtr'], $codes);

        try {
            $this->service()->post($draft, $this->hr->id);
            $this->fail('Posting with warnings needs an override.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not ended', $e->getMessage());
        }
        $this->assertSame('draft', $draft->fresh()->status);

        $this->assertSame('posted', $this->service()->post($draft->fresh(), $this->hr->id, true)->status);
    }

    public function test_unlocked_dtr_days_alone_also_need_the_override(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user, locked: false);
        $draft = $this->draft($user);

        $this->assertSame(['unlocked_dtr'], array_column($this->service()->warnings($draft), 'code'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not locked');
        $this->service()->post($draft, $this->hr->id);
    }

    public function test_nothing_chargeable_cannot_be_posted(): void
    {
        $user = $this->employee();
        $this->lates245($user);
        $draft = $this->draft($user);
        foreach ($draft->lines as $line) {
            $this->service()->excludeLine($line, true, 'Work suspension');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('nothing to post');
        $this->service()->post($draft->fresh(), $this->hr->id);
    }

    public function test_a_deduction_can_only_be_posted_once(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $draft = $this->draft($user);
        $this->service()->post($draft, $this->hr->id);

        try {
            $this->service()->post($draft, $this->hr->id);
            $this->fail('A second post must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Only draft', $e->getMessage());
        }

        $this->assertSame(1, LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'DEDUCTION')->count());
    }

    public function test_posted_rows_are_frozen_and_prepare_leaves_them_alone(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $posted = $this->service()->post($this->draft($user), $this->hr->id);

        DtrRecord::where('user_id', $user->id)->where('work_date', '2026-09-01')->update(['late_minutes' => 999]);
        $again = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame($posted->id, $again->id);
        $this->assertSame('posted', $again->status);
        $this->assertSame(245, (int) $again->chargeable_minutes_vl);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Only draft');
        $this->service()->excludeLine($posted->lines->first(), true, 'too late');
    }

    public function test_void_restores_credits_and_opens_the_next_draft(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $posted = $this->service()->post($this->draft($user), $this->hr->id);

        $next = $this->service()->void($posted, $this->hr->id, 'DTR corrected');

        $old = $posted->fresh();
        $this->assertSame('voided', $old->status);
        $this->assertSame('DTR corrected', $old->void_reason);
        $this->assertSame($this->hr->id, $old->voided_by);

        $credit = LeaveCredit::where('user_id', $user->id)->where('leave_type_id', $this->vl->id)->first();
        $this->assertEquals(0.0, (float) $credit->used);
        $this->assertEquals(5.0, (float) $credit->balance);
        $restoration = LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'RESTORATION')->sole();
        $this->assertEquals(0.51, (float) $restoration->amount);
        $this->assertSame($posted->id, (int) $restoration->referenceable_id);

        $this->assertSame('draft', $next->status);
        $this->assertSame(2, (int) $next->revision);
        $this->assertSame(3, $next->lines()->count());
        $this->assertSame($next->id, $this->service()->prepareFor($user, 2026, 9)->id);
    }

    public function test_void_needs_a_reason_and_a_posted_row(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $draft = $this->draft($user);

        try {
            $this->service()->void($draft, $this->hr->id, 'because');
            $this->fail('A draft cannot be voided.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('posted', $e->getMessage());
        }

        $posted = $this->service()->post($draft, $this->hr->id);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reason');
        $this->service()->void($posted, $this->hr->id, '  ');
    }
}
