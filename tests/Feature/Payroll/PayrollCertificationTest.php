<?php

namespace Tests\Feature\Payroll;

use App\Models\DigitalSignature;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\Role;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Payroll\Workbench\PayrollCertificationException;
use App\Services\Payroll\Workbench\PayrollCertificationService;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollPeriodException;
use App\Services\Payroll\Workbench\PayrollPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PayrollCertificationTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private const POSITIONS = ['A1' => 'AO-V/HRMO Designate', 'A2' => 'SAO', 'B' => 'Accountant II', 'C' => 'Director III', 'D' => 'Admin. Officer III/Cashier II'];

    /** @var array<string,User> */
    private array $holders = [];

    private function svc(): PayrollCertificationService
    {
        return app(PayrollCertificationService::class);
    }

    private function holders(bool $withDirector = true): void
    {
        foreach (self::POSITIONS as $code => $position) {
            if ($code === 'C' && ! $withDirector) {
                continue;
            }
            $u = User::factory()->create(['name' => "Holder {$code}", 'position' => $position, 'status' => 'active', 'emp_category' => 'COS Non Teaching', 'account_type' => 'employee']);   // off the Plantilla roster
            app(DigitalSignatureService::class)->setPin($u, '123456');
            $this->holders[$code] = $u;
        }
    }

    /** A computed period with one employee, certified holders in place. */
    private function computed(): PayrollPeriod
    {
        $e = User::factory()->create(['name' => 'Baguio, Louege N.', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active', 'position' => 'SRA']);
        PayrollSalaryBasis::create(['user_id' => $e->id, 'monthly_rate' => 24329, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
        app(PayrollComputeService::class)->compute($p);

        return $p->fresh();
    }

    private function ready(): PayrollPeriod
    {
        $this->holders();
        $p = $this->computed();

        return $this->svc()->submit($p, $this->holders['A1']->id);
    }

    private function sign(PayrollPeriod $p, string $slot, ?string $pin = '123456', ?User $as = null)
    {
        return $this->svc()->sign($p->fresh(), $slot, $as ?? $this->holders[$slot], $pin);
    }

    public function test_submit_snapshots_the_five_holders_and_locks_the_period(): void
    {
        $p = $this->ready();

        $this->assertSame('in_certification', $p->status);
        $this->assertNotNull($p->submitted_at);
        $rows = $p->signatures()->orderBy('id')->get();
        $this->assertSame(['A1', 'A2', 'B', 'C', 'D'], $rows->pluck('slot_code')->all());
        $this->assertSame('Holder B', $rows->firstWhere('slot_code', 'B')->name_snapshot);
        $this->assertSame(1, $p->events()->where('event', 'submitted')->count());
        $this->assertSame(5, \App\Models\SignatorySnapshot::where('signable_type', PayrollPeriod::class)->where('signable_id', $p->id)->count());
    }

    public function test_submit_names_a_slot_with_no_holder(): void
    {
        $this->holders(false);
        $p = $this->computed();

        try {
            $this->svc()->submit($p, null);
            $this->fail('submitted without a Director');
        } catch (PayrollCertificationException $e) {
            $this->assertStringContainsString('C', $e->getMessage());
        }
        $this->assertSame('computed', $p->fresh()->status);
    }

    public function test_submit_is_refused_while_a_line_has_an_error_flag(): void
    {
        $this->holders();
        $p = $this->computed();
        $line = PayrollPeriodLine::first();
        app(PayrollPeriodService::class)->setAmount($line, PayrollComponent::where('code', 'BIR')->first(), 500000, '', null);

        $this->expectException(PayrollCertificationException::class);
        $this->svc()->submit($p->fresh(), null);
    }

    public function test_edits_and_compute_are_blocked_once_submitted(): void
    {
        $p = $this->ready();
        $line = PayrollPeriodLine::first();

        try {
            app(PayrollPeriodService::class)->setAmount($line, PayrollComponent::where('code', 'BIR')->first(), 1, '', null);
            $this->fail('edited a certified payroll');
        } catch (PayrollPeriodException $e) {
            $this->assertStringContainsString('certification', $e->getMessage());
        }
        $this->expectException(\LogicException::class);
        app(PayrollComputeService::class)->compute($p);
    }

    public function test_signing_follows_the_order_and_a_signs_in_either_sequence(): void
    {
        $p = $this->ready();
        $this->assertEqualsCanonicalizing(['A1', 'A2'], $this->svc()->nextSlots($p->fresh()));

        try {
            $this->sign($p, 'B');
            $this->fail('B signed before A');
        } catch (PayrollCertificationException) {
            $this->assertTrue(true);
        }

        $this->sign($p, 'A2');
        $this->assertSame(['A1'], $this->svc()->nextSlots($p->fresh()));
        $this->sign($p, 'A1');
        $this->assertSame(['B'], $this->svc()->nextSlots($p->fresh()));
    }

    public function test_the_wrong_person_cannot_sign_a_slot(): void
    {
        $p = $this->ready();
        $this->expectException(PayrollCertificationException::class);
        $this->sign($p, 'A1', '123456', $this->holders['B']);
    }

    public function test_a_missing_wrong_or_unset_pin_is_refused_and_records_nothing(): void
    {
        $p = $this->ready();
        foreach ([null, '000000'] as $pin) {
            try {
                $this->sign($p, 'A1', $pin);
                $this->fail('signed with a bad PIN');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        $this->holders['A2']->forceFill(['signature_pin' => null])->save();
        try {
            $this->sign($p, 'A2', '123456');
            $this->fail('signed without a PIN set');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, DigitalSignature::count());
        $this->assertSame(0, $p->signatures()->whereNotNull('signed_at')->count());
    }

    public function test_a_correct_pin_records_a_signature_over_the_content_hash(): void
    {
        $p = $this->ready();
        $row = $this->sign($p, 'A1');

        $this->assertNotNull($row->signed_at);
        $sig = DigitalSignature::findOrFail($row->digital_signature_id);
        $this->assertSame(hash('sha256', $this->svc()->contentHash($p->fresh())), $sig->document_hash);
        $this->assertSame($this->holders['A1']->id, $sig->signer_id);
    }

    public function test_the_director_cannot_sign_while_lates_are_unposted_then_can(): void
    {
        $p = $this->ready();
        $emp = User::where('name', 'Baguio, Louege N.')->first();
        DtrRecord::create(['user_id' => $emp->id, 'work_date' => '2026-10-05', 'late_minutes' => 20, 'undertime_minutes' => 0, 'is_locked' => true]);
        foreach (['A1', 'A2', 'B'] as $s) {
            $this->sign($p, $s);
        }

        try {
            $this->sign($p, 'C');
            $this->fail('Director signed with unposted lates');
        } catch (PayrollCertificationException $e) {
            $this->assertStringContainsString('Lates', $e->getMessage());
        }

        LeaveTardinessDeduction::create(['user_id' => $emp->id, 'year' => 2026, 'month' => 10, 'revision' => 1, 'basis' => 'salary', 'status' => 'posted']);
        $this->sign($p, 'C');
        $this->assertSame('approved', $p->fresh()->status);
    }

    public function test_the_cashier_signing_marks_the_payroll_paid(): void
    {
        $p = $this->ready();
        foreach (['A1', 'A2', 'B', 'C'] as $s) {
            $this->sign($p, $s);
        }
        $this->assertSame(['D'], $this->svc()->nextSlots($p->fresh()));
        $this->sign($p, 'D');

        $this->assertSame('paid', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->paid_at);
    }

    public function test_only_an_administrator_or_the_accountant_holder_can_reopen_and_it_voids_everything(): void
    {
        $p = $this->ready();
        $this->sign($p, 'A1');
        $hr = User::factory()->create(['account_type' => 'admin']);

        foreach ([[$hr, 'Needs a correction'], [$this->holders['B'], 'no']] as [$by, $why]) {
            try {
                $this->svc()->reopen($p->fresh(), $by, $why);
                $this->fail('reopen allowed');
            } catch (PayrollCertificationException) {
                $this->assertTrue(true);
            }
        }

        $r = $this->svc()->reopen($p->fresh(), $this->holders['B'], 'BIR amount was wrong');
        $this->assertSame('computed', $r->status);
        $this->assertNull($r->submitted_at);
        $this->assertSame(5, $p->signatures()->whereNotNull('voided_at')->count());
        $this->assertSame(0, $p->signatures()->whereNull('voided_at')->count());
        $this->assertSame(1, $p->events()->where('event', 'reopened')->count());

        $admin = User::factory()->create(['account_type' => 'admin']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $again = $this->svc()->submit($r->fresh(), null);
        $this->svc()->reopen($again->fresh(), $admin, 'Second correction');
        $this->assertSame('computed', $p->fresh()->status);
    }

    public function test_a_closed_payroll_cannot_be_reopened(): void
    {
        $p = $this->ready();
        $p->update(['status' => 'closed']);
        $admin = User::factory()->create(['account_type' => 'admin']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->expectException(PayrollCertificationException::class);
        $this->svc()->reopen($p->fresh(), $admin, 'Please reopen this');
    }

    public function test_a_holder_change_after_submission_does_not_change_who_may_sign(): void
    {
        $p = $this->ready();
        $original = $this->holders['B'];
        $original->update(['position' => 'Retired']);
        $newcomer = User::factory()->create(['position' => 'Accountant II', 'status' => 'active', 'emp_category' => 'COS Non Teaching']);
        app(DigitalSignatureService::class)->setPin($newcomer, '123456');
        foreach (['A1', 'A2'] as $s) {
            $this->sign($p, $s);
        }

        try {
            $this->sign($p, 'B', '123456', $newcomer);
            $this->fail('new holder signed a submitted payroll');
        } catch (PayrollCertificationException) {
            $this->assertTrue(true);
        }
        $this->assertNotNull($this->sign($p, 'B', '123456', $original)->signed_at);
    }
}
