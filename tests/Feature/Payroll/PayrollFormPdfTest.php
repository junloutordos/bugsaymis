<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Payroll\Workbench\PayrollAmountInWords;
use App\Services\Payroll\Workbench\PayrollCertificationService;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollFormPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollFormPdfTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private const POSITIONS = ['A1' => 'AO-V/HRMO Designate', 'A2' => 'SAO', 'B' => 'Accountant II', 'C' => 'Director III', 'D' => 'Admin. Officer III/Cashier II'];

    /** @var array<string,User> */
    private array $holders = [];

    private function svc(): PayrollFormPdfService
    {
        return app(PayrollFormPdfService::class);
    }

    private function period(): PayrollPeriod
    {
        foreach (self::POSITIONS as $code => $position) {
            $u = User::factory()->create(['name' => "Holder {$code}", 'position' => $position, 'status' => 'active', 'emp_category' => 'COS Non Teaching', 'account_type' => 'employee']);
            app(DigitalSignatureService::class)->setPin($u, '123456');
            $this->holders[$code] = $u;
        }
        foreach ([['Abar, Emmalou C.', 'Plantilla Non-Teaching', 38764], ['Yamit, Marian Mae M.', 'Plantilla Teaching', 81796]] as [$name, $cat, $rate]) {
            $e = User::factory()->create(['name' => $name, 'emp_category' => $cat, 'account_type' => 'employee', 'status' => 'active', 'position' => $cat === 'Plantilla Teaching' ? 'SST IV' : 'AO III']);
            PayrollSalaryBasis::create(['user_id' => $e->id, 'monthly_rate' => $rate, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        }
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'draft',
            'attendance_year' => 2026, 'attendance_month' => 10, 'ors_burs_no' => '01-2026-11']);
        app(PayrollComputeService::class)->compute($p);

        return $p->fresh();
    }

    private function signAll(PayrollPeriod $p, array $slots): void
    {
        $cert = app(PayrollCertificationService::class);
        $cert->submit($p->fresh(), null);
        foreach ($slots as $s) {
            $cert->sign($p->fresh(), $s, $this->holders[$s], '123456');
        }
    }

    public function test_the_form_carries_the_header_every_column_and_both_sections(): void
    {
        $p = $this->period();
        $html = $this->svc()->html($p, 'blank');

        foreach (['PAYROLL', 'For the period NOVEMBER 1-30, 2026', 'PHILIPPINE SCIENCE HIGH SCHOOL CARAGA REGION CAMPUS', '01101101', '2026-11-001', 'ORS/BURS No.', '01-2026-11', 'JEV No.',
            'Salaries and Wages-Regular', 'PERA', 'Gross Amount Earned', 'Tardiness/LAWOP', 'BIR Withholding Tax', 'GSIS RLIP EE', 'PHIC EE Share', 'Total Deductions', 'Net Amount Due', '1-15', '16-31',
            'ABAR, EMMALOU C.', 'YAMIT, MARIAN MAE M.', 'GRAND TOTAL', 'STAFF', 'FACULTY'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertLessThan(strpos($html, 'FACULTY'), strpos($html, 'STAFF'));
        $this->assertStringContainsString("PERA and LAWOP computation shall be based on previous month's attendance.", $html);
    }

    public function test_the_grand_total_and_amount_in_words_match_the_period_totals(): void
    {
        $p = $this->period();
        $net = (float) $p->lines()->sum('net');
        $html = $this->svc()->html($p, 'blank');

        $this->assertStringContainsString(number_format($net, 2), $html);
        $this->assertStringContainsString(PayrollAmountInWords::pesos($net), $html);
        foreach (['Services duly rendered', 'Supporting documents complete and proper', 'APPROVED FOR PAYMENT', 'has been paid'] as $box) {
            $this->assertStringContainsString($box, $html, $box);
        }
    }

    public function test_blank_mode_never_shows_signatures_even_after_signing(): void
    {
        $p = $this->period();
        $this->signAll($p, ['A1', 'A2', 'B']);
        $html = $this->svc()->html($p->fresh(), 'blank');

        $this->assertStringNotContainsString('Digitally signed', $html);
        $this->assertStringNotContainsString('data:image', $html);
        $this->assertStringContainsString('HOLDER B', $html);                      // the name still prints under a blank line
    }

    public function test_signed_mode_shows_valid_signatures_and_a_verification_qr_but_not_voided_ones(): void
    {
        $p = $this->period();
        $this->signAll($p, ['A1', 'A2']);
        $signed = $this->svc()->html($p->fresh(), 'signed');

        $this->assertStringContainsString('Digitally signed', $signed);
        $this->assertStringContainsString('data:image/svg+xml', $signed);          // QR
        $this->assertStringContainsString('/verify', $signed);

        app(PayrollCertificationService::class)->reopen($p->fresh(), $this->holders['B'], 'Correction needed');
        $this->assertStringNotContainsString('Digitally signed', $this->svc()->html($p->fresh(), 'signed'));
    }

    public function test_printed_names_come_from_the_snapshot_not_the_live_holder(): void
    {
        $p = $this->period();
        app(PayrollCertificationService::class)->submit($p->fresh(), null);
        $this->holders['B']->update(['name' => 'Renamed, Someone']);

        $html = $this->svc()->html($p->fresh(), 'blank');
        $this->assertStringContainsString('HOLDER B', $html);
        $this->assertStringNotContainsString('RENAMED, SOMEONE', $html);
    }

    public function test_render_returns_a_pdf_and_rejects_unknown_modes(): void
    {
        $p = $this->period();
        $this->assertStringStartsWith('%PDF', $this->svc()->render($p, 'blank'));
        $this->assertStringStartsWith('%PDF', $this->svc()->render($p, 'signed'));

        $this->expectException(\InvalidArgumentException::class);
        $this->svc()->render($p, 'fancy');
    }
}
