<?php

namespace Tests\Feature\Payroll;

use App\Models\AuditLog;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollLoan;
use App\Models\Payroll\PayrollLoanEntry;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollLoanException;
use App\Services\Payroll\Workbench\PayrollLoanService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollLoanServiceTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): PayrollLoanService
    {
        return app(PayrollLoanService::class);
    }

    private function comp(string $code): PayrollComponent
    {
        return PayrollComponent::where('code', $code)->firstOrFail();
    }

    private function user(): User
    {
        return User::factory()->create(['emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
    }

    private function loan(User $u, array $data = [], string $code = 'GSIS_MPL'): PayrollLoan
    {
        return $this->svc()->create($u, $this->comp($code), $data + ['lender' => 'GSIS', 'monthly_amortization' => 1000, 'start_period' => '2026-11-15'], null);
    }

    private function period(): PayrollPeriod
    {
        return PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'paid', 'attendance_year' => 2026, 'attendance_month' => 10]);
    }

    /** Put a loan cell on the period for a user. */
    private function cell(PayrollPeriod $p, User $u, string $code, float $amount, string $origin = 'ledger'): void
    {
        $line = PayrollPeriodLine::firstOrCreate(['period_id' => $p->id, 'user_id' => $u->id], ['serial' => 1, 'section' => 'FACULTY', 'name' => $u->name]);
        PayrollLineAmount::updateOrCreate(['line_id' => $line->id, 'component_id' => $this->comp($code)->id], ['amount' => $amount, 'origin' => $origin]);
    }

    private function nov(): Carbon
    {
        return Carbon::parse('2026-11-30');
    }

    public function test_create_normalises_the_start_and_derives_the_end_from_the_term(): void
    {
        $l = $this->loan($this->user(), ['term_months' => 12, 'opening_balance' => 12000]);

        $this->assertSame('2026-11-01', $l->start_period->toDateString());
        $this->assertSame('2027-10-01', $l->end_period->toDateString());
        $this->assertSame('12000.00', $l->balance);
        $this->assertSame('active', $l->status);
    }

    public function test_create_rejects_non_loan_components_bad_amounts_and_unknown_lenders(): void
    {
        $u = $this->user();
        foreach ([
            fn () => $this->svc()->create($u, $this->comp('BASIC'), ['lender' => 'GSIS', 'monthly_amortization' => 100, 'start_period' => '2026-11-01'], null),
            fn () => $this->loan($u, ['monthly_amortization' => 0]),
            fn () => $this->loan($u, ['lender' => 'LOANSHARK']),
        ] as $try) {
            try {
                $try();
                $this->fail('accepted');
            } catch (PayrollLoanException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, PayrollLoan::count());
    }

    public function test_scheduled_amount_is_the_amortization_capped_by_a_known_balance(): void
    {
        $u = $this->user();
        $this->assertSame(1000.0, $this->svc()->scheduledAmount($this->loan($u), $this->nov()));
        $this->assertSame(400.0, $this->svc()->scheduledAmount($this->loan($u, ['opening_balance' => 400]), $this->nov()));
    }

    public function test_paused_cancelled_early_and_ended_loans_schedule_nothing(): void
    {
        $u = $this->user();
        $paused = $this->loan($u);
        $this->svc()->pause($paused, 'On leave', null);
        $cancelled = $this->loan($u);
        $this->svc()->cancel($cancelled, 'Paid off', null);
        $future = $this->loan($u, ['start_period' => '2027-01-01']);
        $ended = $this->loan($u, ['start_period' => '2026-01-01', 'end_period' => '2026-10-01']);

        foreach ([$paused, $cancelled, $future, $ended] as $l) {
            $this->assertSame(0.0, $this->svc()->scheduledAmount($l->fresh(), $this->nov()));
        }
    }

    public function test_the_map_sums_two_loans_of_the_same_type_for_one_employee(): void
    {
        $u = $this->user();
        $this->loan($u, ['monthly_amortization' => 1000]);
        $this->loan($u, ['monthly_amortization' => 250.50]);
        $other = $this->user();
        $this->loan($other, ['monthly_amortization' => 99], 'COOP');

        $map = $this->svc()->scheduledMap($this->nov(), [$u->id, $other->id]);
        $this->assertSame(1250.5, $map[$u->id][$this->comp('GSIS_MPL')->id]);
        $this->assertSame(99.0, $map[$other->id][$this->comp('COOP')->id]);
        $this->assertSame(1250.5, $this->svc()->scheduledFor($u->id, $this->comp('GSIS_MPL')->id, $this->nov())['amount']);
    }

    public function test_posting_writes_entries_lowers_balances_and_completes_loans(): void
    {
        $p = $this->period();
        $u = $this->user();
        $running = $this->loan($u, ['opening_balance' => 5000]);                                   // 1000 -> 4000
        $last = $this->loan($u, ['opening_balance' => 300], 'GSIS_POL');                           // capped 300 -> 0 -> completed
        $endsNow = $this->loan($u, ['end_period' => '2026-11-01'], 'COOP');                        // end month -> completed, balance unknown
        $this->cell($p, $u, 'GSIS_MPL', 1000);
        $this->cell($p, $u, 'GSIS_POL', 300);
        $this->cell($p, $u, 'COOP', 1000);

        $r = $this->svc()->postPeriod($p, null);

        $this->assertSame(3, $r['posted']);
        $this->assertSame([], $r['skipped']);
        $this->assertSame('4000.00', $running->fresh()->balance);
        $this->assertSame('active', $running->fresh()->status);
        $this->assertSame('0.00', $last->fresh()->balance);
        $this->assertSame('completed', $last->fresh()->status);
        $this->assertSame('completed', $endsNow->fresh()->status);
        $this->assertSame('4000.00', PayrollLoanEntry::where('loan_id', $running->id)->value('balance_after'));
    }

    public function test_posting_twice_does_not_double_count(): void
    {
        $p = $this->period();
        $u = $this->user();
        $l = $this->loan($u, ['opening_balance' => 5000]);
        $this->cell($p, $u, 'GSIS_MPL', 1000);

        $this->svc()->postPeriod($p, null);
        $again = $this->svc()->postPeriod($p, null);

        $this->assertSame(0, $again['posted']);
        $this->assertSame(1, PayrollLoanEntry::where('loan_id', $l->id)->count());
        $this->assertSame('4000.00', $l->fresh()->balance);
    }

    public function test_a_hand_edited_cell_is_skipped_and_reported_without_writing(): void
    {
        $p = $this->period();
        $u = $this->user();
        $l = $this->loan($u, ['opening_balance' => 5000]);
        $this->cell($p, $u, 'GSIS_MPL', 800, 'manual');

        $r = $this->svc()->postPeriod($p, null);

        $this->assertSame(0, $r['posted']);
        $this->assertSame($l->id, $r['skipped'][0]['loan_id']);
        $this->assertSame('cell_differs', $r['skipped'][0]['reason']);
        $this->assertSame(0, PayrollLoanEntry::count());
        $this->assertSame('5000.00', $l->fresh()->balance);
    }

    public function test_an_employee_not_on_the_payroll_is_reported_not_posted(): void
    {
        $p = $this->period();
        $l = $this->loan($this->user());

        $r = $this->svc()->postPeriod($p, null);

        $this->assertSame(0, $r['posted']);
        $this->assertSame('not_on_payroll', $r['skipped'][0]['reason']);
        $this->assertSame($l->id, $r['skipped'][0]['loan_id']);
    }

    public function test_adjustments_are_append_only_need_a_reason_and_can_repeat(): void
    {
        $l = $this->loan($this->user(), ['opening_balance' => 5000]);

        try {
            $this->svc()->adjust($l, 100, ' ', null);
            $this->fail('blank reason accepted');
        } catch (PayrollLoanException) {
            $this->assertTrue(true);
        }

        $this->svc()->adjust($l, 1000, 'Lump-sum payment', null);
        $this->svc()->adjust($l, 500, 'Second payment', null);

        $this->assertSame('3500.00', $l->fresh()->balance);
        $this->assertSame(2, PayrollLoanEntry::where('loan_id', $l->id)->where('source', 'adjustment')->count());
    }

    public function test_balance_never_goes_negative_on_adjustment(): void
    {
        $l = $this->loan($this->user(), ['opening_balance' => 300]);
        $this->svc()->adjust($l, 1000, 'Overpaid', null);
        $this->assertSame('0.00', $l->fresh()->balance);
        $this->assertSame('completed', $l->fresh()->status);
    }

    public function test_lifecycle_changes_need_a_reason_and_valid_transitions(): void
    {
        $l = $this->loan($this->user());
        foreach ([fn () => $this->svc()->pause($l, '', null), fn () => $this->svc()->resume($l, 'x', null)] as $try) {
            try {
                $try();
                $this->fail('accepted');
            } catch (PayrollLoanException) {
                $this->assertTrue(true);
            }
        }
        $this->svc()->pause($l, 'On leave', null);
        $this->assertSame('paused', $l->fresh()->status);
        $this->svc()->resume($l->fresh(), 'Back', null);
        $this->assertSame('active', $l->fresh()->status);
        $this->svc()->update($l->fresh(), ['monthly_amortization' => 1500], 'Restructured', null);
        $this->assertSame('1500.00', $l->fresh()->monthly_amortization);
    }

    public function test_every_mutation_is_audited(): void
    {
        $l = $this->loan($this->user());
        $this->svc()->update($l, ['reference_no' => 'R-1'], 'typo', null);
        $this->svc()->pause($l->fresh(), 'x', null);
        $this->svc()->cancel($l->fresh(), 'y', null);

        foreach (['payroll_loan_created', 'payroll_loan_updated', 'payroll_loan_paused', 'payroll_loan_cancelled'] as $a) {
            $this->assertSame(1, AuditLog::where('action', $a)->count(), $a);
        }
    }
}
