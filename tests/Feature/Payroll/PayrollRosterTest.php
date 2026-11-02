<?php

namespace Tests\Feature\Payroll;

use App\Models\HR\EmployeeProfile;
use App\Models\HR\ServiceRecordEntry;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollRosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollRosterTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $name, string $cat, string $status = 'active', array $extra = []): User
    {
        return User::factory()->create($extra + ['name' => $name, 'emp_category' => $cat, 'account_type' => 'employee', 'status' => $status, 'position' => 'SST I']);
    }

    private function roster(int $y = 2026, int $m = 11)
    {
        return app(PayrollRosterService::class)->forMonth($y, $m);
    }

    private function appointed(User $u, string $date): void
    {
        (new EmployeeProfile())->forceFill(['user_id' => $u->id, 'employment_type' => 'permanent', 'appointment_date' => $date])->save();
    }

    private function separated(User $u, string $date): void
    {
        ServiceRecordEntry::create([
            'user_id' => $u->id, 'service_from' => '2020-01-01', 'service_to' => $date, 'position_title' => 'SST I',
            'separation_date' => $date, 'separation_cause' => 'Resigned', 'status' => 'verified',
        ]);
    }

    public function test_staff_come_before_faculty_and_each_is_sorted_by_name(): void
    {
        $this->person('Zamora, Zed', 'Plantilla Non-Teaching');
        $this->person('Abad, Ana', 'Plantilla Non-Teaching');
        $this->person('Mabini, Mia', 'Plantilla Teaching');

        $r = $this->roster();
        $this->assertSame(['Abad, Ana', 'Zamora, Zed', 'Mabini, Mia'], $r->map(fn ($x) => $x['user']->name)->all());
        $this->assertSame(['STAFF', 'STAFF', 'FACULTY'], $r->pluck('section')->all());
    }

    public function test_cos_no_category_and_inactive_users_are_excluded(): void
    {
        $this->person('Cos, Pedro', 'COS Teaching');
        $this->person('None, Nina', '');
        $this->person('Gone, Gina', 'Plantilla Teaching', 'inactive');
        $this->person('Here, Hal', 'Plantilla Teaching');

        $this->assertSame(['Here, Hal'], $this->roster()->map(fn ($x) => $x['user']->name)->all());
    }

    public function test_full_month_employee_gets_all_working_days(): void
    {
        $this->person('Full, Fay', 'Plantilla Teaching');
        $row = $this->roster()->first();
        $this->assertSame(21, $row['days_in_month']);
        $this->assertSame(21, $row['days_employed']);
    }

    public function test_hired_after_month_end_is_absent_and_mid_month_hire_is_prorated(): void
    {
        $late = $this->person('Later, Lou', 'Plantilla Teaching');
        $this->appointed($late, '2026-12-01');
        $mid = $this->person('Mid, Max', 'Plantilla Teaching');
        $this->appointed($mid, '2026-11-17');                 // 17–30 Nov = 10 working days

        $names = $this->roster()->map(fn ($x) => $x['user']->name)->all();
        $this->assertSame(['Mid, Max'], $names);
        $this->assertSame(10, $this->roster()->first()['days_employed']);
    }

    public function test_hired_year_month_is_the_fallback_start(): void
    {
        $this->person('Fallback, Fox', 'Plantilla Teaching', 'active', ['hired_year' => 2027, 'hired_month' => 1]);
        $this->assertCount(0, $this->roster());
    }

    public function test_separated_before_month_start_is_excluded_and_mid_month_leaver_is_prorated(): void
    {
        $gone = $this->person('Gone, Gus', 'Plantilla Teaching', 'inactive');
        $this->separated($gone, '2026-10-31');
        $leaver = $this->person('Leaver, Lea', 'Plantilla Teaching', 'inactive');
        $this->separated($leaver, '2026-11-12');             // 2–12 Nov = 9 working days

        $r = $this->roster();
        $this->assertSame(['Leaver, Lea'], $r->map(fn ($x) => $x['user']->name)->all());
        $this->assertSame(9, $r->first()['days_employed']);
    }
}
