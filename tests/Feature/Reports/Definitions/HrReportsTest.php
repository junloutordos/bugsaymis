<?php

namespace Tests\Feature\Reports\Definitions;

use App\Models\Division;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Services\Reports\Definitions\Hr\BirthdaysRetirementReport;
use App\Services\Reports\Definitions\Hr\DemographicsReport;
use App\Services\Reports\Definitions\Hr\EmployeeHeadcountReport;
use App\Services\Reports\Definitions\Hr\NewAppointmentsReport;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportRunner;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class HrReportsTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function runReport(ReportDefinition $definition, array $input = [], ?User $viewer = null): ReportResult
    {
        $viewer ??= $this->viewerWith(['reports.hr', 'reports.all-divisions']);
        $runner = app(ReportRunner::class);

        return $runner->run($definition, $runner->filtersFor($definition, $input), $viewer);
    }

    /** Real homes of this data: pds_personal_info (dob, civil status) and employee_profiles (appointment). */
    private function personal(User $u, ?string $dob = null, ?string $civil = null, ?string $appointed = null): void
    {
        $pdsId = DB::table('pds')->insertGetId(['user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pds_personal_info')->insert([
            'pds_id' => $pdsId, 'surname' => 'Test', 'first_name' => 'Test',
            'date_of_birth' => $dob, 'civil_status' => $civil,
        ]);
        if ($appointed !== null) {
            DB::table('employee_profiles')->insert(['user_id' => $u->id, 'original_appointment_date' => $appointed]);
        }
    }

    private function division(string $name): Division
    {
        return Division::create(['division_name' => $name, 'acronym' => strtoupper(substr($name, 0, 3)), 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── 1. Headcount ─────────────────────────────────────────────────────────

    public function test_headcount_lists_active_employees_with_summary_and_chart(): void
    {
        $cid = $this->division('CID');
        $fad = $this->division('FAD');
        $this->employee(['name' => 'Ana', 'division_id' => $cid->id, 'emp_category' => 'Plantilla Teaching']);
        $this->employee(['name' => 'Ben', 'division_id' => $cid->id, 'emp_category' => 'COS Teaching']);
        $this->employee(['name' => 'Cara', 'division_id' => $fad->id, 'emp_category' => 'Plantilla Non-Teaching']);
        $this->employee(['name' => 'Gone', 'status' => 'inactive', 'division_id' => $fad->id]);
        $this->employee(['name' => 'Student', 'account_type' => 'student', 'division_id' => $fad->id]);

        $result = $this->runReport(app(EmployeeHeadcountReport::class));

        $this->assertSame(['Ana', 'Ben', 'Cara'], $result->rows->pluck('name')->all());
        $this->assertSame(3, $result->summary[0]['value']);
        $this->assertSame(['CID', 'FAD'], $result->chart['labels']);
        $this->assertSame([2, 1], $result->chart['datasets'][0]['data']);
    }

    public function test_headcount_status_and_category_filters(): void
    {
        $this->employee(['name' => 'Active One', 'emp_category' => 'COS Teaching']);
        $this->employee(['name' => 'Gone', 'status' => 'inactive', 'emp_category' => 'COS Teaching']);

        $all = $this->runReport(app(EmployeeHeadcountReport::class), ['status' => 'all']);
        $inactive = $this->runReport(app(EmployeeHeadcountReport::class), ['status' => 'inactive']);
        $plantilla = $this->runReport(app(EmployeeHeadcountReport::class), ['emp_category' => 'Plantilla Teaching']);

        $this->assertCount(2, $all->rows);
        $this->assertSame(['Gone'], $inactive->rows->pluck('name')->all());
        $this->assertCount(0, $plantilla->rows);
    }

    public function test_headcount_unassigned_division_and_missing_category_are_labelled(): void
    {
        $this->employee(['name' => 'Loose End', 'division_id' => null, 'emp_category' => null]);

        $row = $this->runReport(app(EmployeeHeadcountReport::class))->rows->first();

        $this->assertSame('Unassigned', $row['division']);
        $this->assertSame('Uncategorized', $row['category']);
    }

    // ── 2. Demographics ──────────────────────────────────────────────────────

    public function test_demographics_buckets_and_not_recorded(): void
    {
        Carbon::setTestNow('2026-10-05');
        $a = $this->employee(['sex' => 'Female']);
        $this->personal($a, '1990-03-01', 'Married', '2012-01-10');
        $b = $this->employee(['sex' => 'Male']);
        $this->personal($b, '1960-01-01', 'Single', '2025-06-01');
        $this->employee(['sex' => null]); // no profile at all

        $rows = $this->runReport(app(DemographicsReport::class))->rows;
        $find = fn (string $dim, string $group) => $rows->first(fn ($r) => $r['dimension'] === $dim && $r['group'] === $group);

        $this->assertSame(1, $find('Sex', 'Female')['count']);
        $this->assertSame(1, $find('Sex', 'Not recorded')['count']);
        $this->assertSame(1, $find('Age band', '30–39')['count']);        // born 1990 → 36
        $this->assertSame(1, $find('Age band', '60 and above')['count']); // born 1960 → 66
        $this->assertSame(1, $find('Age band', 'Not recorded')['count']);
        $this->assertSame(1, $find('Civil status', 'Married')['count']);
        $this->assertSame(1, $find('Years of service', '10–19')['count']); // 2012 → 14y
        $this->assertSame(1, $find('Years of service', 'Under 5')['count']);
        $this->assertEqualsWithDelta(33.3, $find('Sex', 'Male')['percent'], 0.1);
    }

    public function test_demographics_with_no_employees_is_empty(): void
    {
        $this->assertCount(0, $this->runReport(app(DemographicsReport::class))->rows);
    }

    // ── 3. New Hires & Appointments ──────────────────────────────────────────

    public function test_new_appointments_filters_by_date_range_and_scope(): void
    {
        $cid = $this->division('CID');
        $in = $this->employee(['name' => 'In Range', 'division_id' => $cid->id]);
        $this->personal($in, null, null, '2026-03-10');
        $out = $this->employee(['name' => 'Out Of Range']);
        $this->personal($out, null, null, '2025-03-10');

        $result = $this->runReport(app(NewAppointmentsReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);

        $this->assertSame(['In Range'], $result->rows->pluck('name')->all());
        $this->assertSame('2026-03-10', $result->rows->first()['appointed_on']);
        $this->assertSame(1, $result->summary[0]['value']);
    }


    public function test_new_appointments_falls_back_to_hired_year_and_month(): void
    {
        $this->employee(['name' => 'Fallback Fran', 'hired_year' => 2026, 'hired_month' => 3]);
        $this->employee(['name' => 'Year Only', 'hired_year' => 2026]); // month unknown → January

        $march = $this->runReport(app(NewAppointmentsReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
        $jan = $this->runReport(app(NewAppointmentsReport::class), ['date_from' => '2026-01-01', 'date_to' => '2026-01-31']);

        $this->assertSame(['Fallback Fran'], $march->rows->pluck('name')->all());
        $this->assertSame(['Year Only'], $jan->rows->pluck('name')->all());
    }

    // ── 4. Birthdays & Retirement ────────────────────────────────────────────

    public function test_birthdays_and_retirement_forecast(): void
    {
        Carbon::setTestNow('2026-10-05');
        $bday = $this->employee(['name' => 'October Baby']);
        $this->personal($bday, '1995-10-20', null, null);
        $retiring = $this->employee(['name' => 'Almost Retired']);
        $this->personal($retiring, '1961-12-15', null, null); // turns 65 on 2026-12-15
        $far = $this->employee(['name' => 'Far Off']);
        $this->personal($far, '1985-06-01', null, null);
        $this->employee(['name' => 'No Profile']);
        $nodob = $this->employee(['name' => 'No Birthdate']);
        $this->personal($nodob, null, null, null);

        $rows = $this->runReport(app(BirthdaysRetirementReport::class), ['month' => 10, 'retire_months' => 24])->rows;

        $this->assertSame(['October Baby', 'Almost Retired'], $rows->pluck('name')->all());
        $this->assertSame('Birthday', $rows[0]['event']);
        $this->assertSame('2026-10-20', $rows[0]['event_date']);
        $this->assertSame(31, $rows[0]['age']);
        $this->assertSame('Turns 65 (compulsory retirement)', $rows[1]['event']);
        $this->assertSame('2026-12-15', $rows[1]['event_date']);
    }

    public function test_leap_day_birthday_lands_on_feb_28_in_a_non_leap_year(): void
    {
        Carbon::setTestNow('2027-01-10');
        $u = $this->employee(['name' => 'Leap Baby']);
        $this->personal($u, '2000-02-29', null, null);

        $rows = $this->runReport(app(BirthdaysRetirementReport::class), ['month' => 2, 'retire_months' => 6])->rows;

        $this->assertSame('2027-02-28', $rows->first()['event_date']);
    }
}
