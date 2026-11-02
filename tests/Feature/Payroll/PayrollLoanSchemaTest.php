<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLoan;
use App\Models\Payroll\PayrollLoanEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PayrollLoanSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function loan(array $over = []): PayrollLoan
    {
        $u = User::factory()->create();

        return PayrollLoan::create($over + [
            'user_id' => $u->id, 'component_id' => PayrollComponent::where('code', 'GSIS_MPL')->value('id'), 'lender' => 'GSIS',
            'monthly_amortization' => 1000, 'start_period' => '2026-11-01', 'status' => 'active',
        ]);
    }

    public function test_loan_tables_and_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('payroll_loans', ['user_id', 'component_id', 'lender', 'monthly_amortization', 'start_period', 'end_period', 'opening_balance', 'balance', 'status']));
        $this->assertTrue(Schema::hasColumns('payroll_loan_entries', ['loan_id', 'period_id', 'year', 'month', 'amount', 'balance_after', 'source']));
    }

    public function test_a_period_entry_is_unique_per_loan_and_month(): void
    {
        $l = $this->loan();
        PayrollLoanEntry::create(['loan_id' => $l->id, 'year' => 2026, 'month' => 11, 'amount' => 1000, 'source' => 'period']);
        $this->expectException(QueryException::class);
        PayrollLoanEntry::create(['loan_id' => $l->id, 'year' => 2026, 'month' => 11, 'amount' => 1000, 'source' => 'period']);
    }

    public function test_is_scheduled_for_respects_window_status_and_balance(): void
    {
        $l = $this->loan(['start_period' => '2026-11-01', 'end_period' => '2027-02-01']);
        $this->assertFalse($l->isScheduledFor(Carbon::parse('2026-10-15')));
        $this->assertTrue($l->isScheduledFor(Carbon::parse('2026-11-30')));
        $this->assertTrue($l->isScheduledFor(Carbon::parse('2027-02-10')));
        $this->assertFalse($l->isScheduledFor(Carbon::parse('2027-03-01')));

        $this->assertFalse($this->loan(['status' => 'paused'])->isScheduledFor(Carbon::parse('2026-11-30')));
        $this->assertFalse($this->loan(['balance' => 0])->isScheduledFor(Carbon::parse('2026-11-30')));
        $this->assertTrue($this->loan(['balance' => 500])->isScheduledFor(Carbon::parse('2026-11-30')));
    }
}
