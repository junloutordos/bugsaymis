<?php

namespace Tests\Feature\Payroll;

use App\Models\AuditLog;
use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollItem;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollLoanEntry;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\Payroll\PayrollPdfService;
use App\Services\Payroll\Workbench\PayrollCertificationException;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollLoanService;
use App\Services\Payroll\Workbench\PayrollReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollReleaseTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): PayrollReleaseService
    {
        return app(PayrollReleaseService::class);
    }

    private function employee(string $name = 'Baguio, Louege N.'): User
    {
        $u = User::factory()->create(['name' => $name, 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active', 'position' => 'SRA']);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 24329, 'effective_from' => '2026-01-01', 'source' => 'manual']);

        return $u;
    }

    private function paidPeriod(User $u, bool $withLoan = true): PayrollPeriod
    {
        if ($withLoan) {
            app(PayrollLoanService::class)->create($u, PayrollComponent::where('code', 'GSIS_MPL')->first(),
                ['lender' => 'GSIS', 'monthly_amortization' => 4992.99, 'opening_balance' => 20000, 'start_period' => '2026-11-01'], null);
        }
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
        app(PayrollComputeService::class)->compute($p);
        $p->update(['status' => 'paid', 'paid_at' => now()]);

        return $p->fresh();
    }

    public function test_release_is_refused_before_the_cashier_has_signed(): void
    {
        $u = $this->employee();
        $p = $this->paidPeriod($u);
        $p->update(['status' => 'approved']);

        $this->expectException(PayrollCertificationException::class);
        $this->svc()->release($p->fresh(), null);
    }

    public function test_release_posts_loans_creates_the_batch_and_items_and_closes(): void
    {
        $u = $this->employee();
        $p = $this->paidPeriod($u);

        $r = $this->svc()->release($p, null);

        $this->assertSame('closed', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->closed_at);
        $this->assertSame(1, $r['loans']['posted']);
        $this->assertSame(1, PayrollLoanEntry::count());

        $batch = PayrollBatch::findOrFail($r['batch_id']);
        $this->assertSame('2026-11-001', $batch->payroll_no);
        $this->assertTrue($batch->isMonthly());
        $this->assertSame(11, (int) $batch->month);

        $line = PayrollPeriodLine::where('period_id', $p->id)->first();
        $item = PayrollItem::where('matched_user_id', $u->id)->where('month', 11)->where('year', 2026)->firstOrFail();
        $this->assertSame((float) $line->net, (float) $item->net_pay);
        $this->assertSame((float) $line->first_half, (float) $item->first_half_amount);
        $this->assertSame(24329.0, (float) $item->basic_salary);
        $this->assertSame(2189.61, (float) $item->gsis_contribution);
        $this->assertSame(4992.99, (float) $item->gsis_mpl);
        $this->assertSame(608.22, (float) $item->philhealth_contribution);
        $this->assertSame('matched', $item->match_status);
        $this->assertTrue($item->batches()->where('payroll_batches.id', $batch->id)->exists());
        $this->assertSame(1, AuditLog::where('action', 'payroll_released')->count());
    }

    public function test_an_existing_item_for_the_same_month_is_updated_not_duplicated(): void
    {
        $u = $this->employee();
        $old = PayrollBatch::create(['payroll_no' => 'OLD-1', 'disbursement_type' => ['monthly_salary'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'month' => 11, 'year' => 2026, 'uploaded_by' => $u->id]);
        PayrollItem::create(['batch_id' => $old->id, 'month' => 11, 'year' => 2026, 'matched_user_id' => $u->id, 'basic_salary' => 1, 'net_pay' => 1]);
        $p = $this->paidPeriod($u, false);

        $this->svc()->release($p, null);

        $this->assertSame(1, PayrollItem::where('matched_user_id', $u->id)->where('month', 11)->where('year', 2026)->count());
        $this->assertSame(24329.0, (float) PayrollItem::where('matched_user_id', $u->id)->first()->basic_salary);
    }

    public function test_a_second_release_is_refused_and_loans_post_once(): void
    {
        $u = $this->employee();
        $p = $this->paidPeriod($u);
        $this->svc()->release($p, null);

        try {
            $this->svc()->release($p->fresh(), null);
            $this->fail('released twice');
        } catch (PayrollCertificationException) {
            $this->assertTrue(true);
        }
        $this->assertSame(1, PayrollLoanEntry::count());
    }

    public function test_a_hand_edited_loan_cell_is_reported_but_the_release_still_happens(): void
    {
        $u = $this->employee();
        $p = $this->paidPeriod($u);
        $line = PayrollPeriodLine::where('period_id', $p->id)->first();
        PayrollLineAmount::where('line_id', $line->id)->where('component_id', PayrollComponent::where('code', 'GSIS_MPL')->value('id'))->update(['amount' => 1000, 'origin' => 'manual']);

        $r = $this->svc()->release($p, null);

        $this->assertSame(0, $r['loans']['posted']);
        $this->assertSame('cell_differs', $r['loans']['skipped'][0]['reason']);
        $this->assertSame('closed', $p->fresh()->status);
    }

    public function test_the_released_item_can_produce_a_payslip(): void
    {
        $u = $this->employee();
        $p = $this->paidPeriod($u, false);
        $this->svc()->release($p, null);

        $pdf = app(PayrollPdfService::class)->generate(PayrollItem::where('matched_user_id', $u->id)->first());
        $this->assertStringStartsWith('%PDF', $pdf);
    }
}
