<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalaryGrade;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HabitualTardinessReportTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-01']);

        $this->vl = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);

        // A resolvable salary for Track B (Plantilla Teaching) employees.
        SalaryGrade::create(['grade' => 11, 'step' => 1, 'monthly_rate' => 30000, 'tranche' => 'T', 'effective_date' => '2026-01-01', 'is_current' => true]);
    }

    /** Enough VL for Track A to never fall back to LWOP, and a resolvable salary for Track B. */
    private function ensureFunds(User $user): void
    {
        LeaveCredit::firstOrCreate(
            ['user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => 2026],
            ['earned' => 100]
        );
        if (! $user->salary_grade) {
            $user->update(['salary_grade' => 11, 'salary_step' => 1]);
        }
    }

    private function hr(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'hr.leave.credits.reports'], ['module' => 'HR', 'description' => 'reports']);
        $role = Role::create(['name' => 'Habitual Tardiness HR '.uniqid()]);
        $role->permissions()->attach($perm);
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        return $user;
    }

    /** Posts a deduction with exactly $daysLate late-days in the given month for $user. */
    private function postMonth(User $user, int $month, int $daysLate, int $by): void
    {
        $this->ensureFunds($user);

        for ($d = 1; $d <= $daysLate; $d++) {
            DtrRecord::create([
                'user_id' => $user->id, 'work_date' => sprintf('2026-%02d-%02d', $month, $d),
                'late_minutes' => 15, 'undertime_minutes' => 0, 'is_locked' => true,
            ]);
        }
        $service = app(LeaveTardinessService::class);
        $draft = $service->prepareFor($user, 2026, $month);
        $service->post($draft, $by);
    }

    private function employee(string $name, string $category = 'Plantilla Non-Teaching'): User
    {
        return User::factory()->create(['name' => $name, 'emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
    }

    public function test_requires_the_reports_permission(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('hr.reports.leave-credits.habitual-tardiness'))
            ->assertForbidden();
    }

    public function test_flags_an_employee_with_two_qualifying_months_in_the_same_semester(): void
    {
        $hrUser = $this->hr();
        $flagged = $this->employee('Flagged Person');
        $this->postMonth($flagged, 2, 10, $hrUser->id);
        $this->postMonth($flagged, 5, 12, $hrUser->id);

        $clean = $this->employee('Clean Person');
        $this->postMonth($clean, 3, 5, $hrUser->id);

        $this->actingAs($hrUser)->get(route('hr.reports.leave-credits.habitual-tardiness', ['year' => 2026]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/Reports/HabitualTardiness')
                ->has('rows', 1)
                ->where('rows.0.user.name', 'Flagged Person')
                ->where('rows.0.trigger', 'semester')
                ->has('rows.0.months', 2));
    }

    public function test_a_track_b_salary_only_employee_is_still_eligible(): void
    {
        $hrUser = $this->hr();
        $teacher = $this->employee('Salary Track Teacher', 'Plantilla Teaching');
        $this->postMonth($teacher, 2, 10, $hrUser->id);
        $this->postMonth($teacher, 3, 11, $hrUser->id);

        $this->actingAs($hrUser)->get(route('hr.reports.leave-credits.habitual-tardiness', ['year' => 2026]))
            ->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('rows.0.trigger', 'consecutive'));
    }

    public function test_draft_deductions_never_count(): void
    {
        $hrUser = $this->hr();
        $user = $this->employee('Draft Only');
        for ($d = 1; $d <= 12; $d++) {
            DtrRecord::create(['user_id' => $user->id, 'work_date' => sprintf('2026-02-%02d', $d), 'late_minutes' => 15, 'undertime_minutes' => 0, 'is_locked' => true]);
        }
        app(LeaveTardinessService::class)->prepareFor($user, 2026, 2);   // never posted

        $this->actingAs($hrUser)->get(route('hr.reports.leave-credits.habitual-tardiness', ['year' => 2026]))
            ->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    }
}
