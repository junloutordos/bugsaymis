<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\Payroll\PayrollMatchService;
use App\Services\Payroll\Workbench\PayrollRosterService;
use App\Services\Payroll\Workbench\SalaryBasisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A role account (e.g. a chief's second login) is flagged payroll_excluded and never paid. */
class PayrollExcludedAccountTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $name, array $extra = []): User
    {
        return User::factory()->create($extra + ['name' => $name, 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active', 'position' => 'CID Chief']);
    }

    private function twins(): array
    {
        $role = $this->person('Fernando, Michelle B.');                          // lower id, same name
        $personal = $this->person('Fernando, Michelle B.');
        DB::table('users')->where('id', $role->id)->update(['payroll_excluded' => true]);

        return [$role->fresh(), $personal];
    }

    public function test_roster_skips_an_excluded_account(): void
    {
        [$role, $personal] = $this->twins();

        $ids = app(PayrollRosterService::class)->forMonth(2026, 11)->map(fn ($r) => $r['user']->id)->all();

        $this->assertSame([$personal->id], $ids);
    }

    public function test_salary_basis_seed_skips_an_excluded_account(): void
    {
        [$role, $personal] = $this->twins();
        $batch = PayrollBatch::create([
            'payroll_no' => 'T-'.uniqid(), 'disbursement_type' => ['monthly_salary'], 'period_start' => '2026-10-01', 'period_end' => '2026-10-28',
            'month' => 10, 'year' => 2026, 'uploaded_by' => User::factory()->create()->id,
        ]);
        foreach ([$role, $personal] as $u) {
            PayrollItem::create(['batch_id' => $batch->id, 'month' => 10, 'year' => 2026, 'matched_user_id' => $u->id, 'basic_salary' => 102603]);
        }

        $r = app(SalaryBasisService::class)->seedFromPayrollItems(true);

        $this->assertSame(1, $r['created']);
        $this->assertSame([$personal->id], PayrollSalaryBasis::pluck('user_id')->all());
    }

    public function test_name_matching_prefers_the_account_that_is_paid(): void
    {
        [$role, $personal] = $this->twins();

        $out = app(PayrollMatchService::class)->matchItems([['employee_name_raw' => 'Fernando, Michelle B.', 'employee_no' => '', 'position' => '']]);

        $this->assertSame($personal->id, $out[0]['matched_user_id']);
    }

    public function test_names_with_an_enye_match_whatever_the_letter_case(): void
    {
        // Excel writes SURNAMES in capitals (RAÑOLA); the user record keeps Rañola. Both must normalise the same.
        $u = $this->person('Rañola, John Philip S.');

        $out = app(PayrollMatchService::class)->matchItems([['employee_name_raw' => 'RAÑOLA, John Philip S.', 'employee_no' => '', 'position' => '']]);

        $this->assertSame($u->id, $out[0]['matched_user_id']);
        $this->assertSame('matched', $out[0]['match_status']);
    }

    public function test_exclude_command_dry_runs_then_applies_and_can_restore(): void
    {
        [, $personal] = $this->twins();
        $other = $this->person('Santos, Ana');

        $this->artisan('payroll:exclude-account', ['user_id' => $other->id, '--reason' => 'Office account'])->assertSuccessful();
        $this->assertFalse((bool) $other->fresh()->payroll_excluded, 'dry run must not write');

        $this->artisan('payroll:exclude-account', ['user_id' => $other->id, '--reason' => 'Office account', '--apply' => true])->assertSuccessful();
        $this->assertTrue((bool) $other->fresh()->payroll_excluded);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payroll_account_excluded']);

        $this->artisan('payroll:exclude-account', ['user_id' => $other->id, '--restore' => true, '--apply' => true])->assertSuccessful();
        $this->assertFalse((bool) $other->fresh()->payroll_excluded);
    }

    public function test_exclude_command_requires_a_reason_to_exclude(): void
    {
        $u = $this->person('Santos, Ana');

        $this->artisan('payroll:exclude-account', ['user_id' => $u->id, '--apply' => true])->assertFailed();
        $this->assertFalse((bool) $u->fresh()->payroll_excluded);
    }
}
