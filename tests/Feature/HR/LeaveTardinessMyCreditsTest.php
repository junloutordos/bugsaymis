<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveTardinessDeduction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeaveTardinessMyCreditsTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'hr.leave.credits.view'], ['module' => 'HR', 'description' => 'view']);
        $role = Role::create(['name' => 'My Credits '.uniqid()]);
        $role->permissions()->attach($perm);
        $user = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function deduction(User $user, array $attrs): LeaveTardinessDeduction
    {
        return LeaveTardinessDeduction::create($attrs + [
            'user_id' => $user->id, 'year' => now()->year, 'month' => 9, 'late_minutes' => 200, 'undertime_minutes' => 45,
            'day_equivalent' => 0.510, 'charged_vl' => 0.510, 'status' => 'posted', 'posted_at' => now(),
        ]);
    }

    public function test_my_credits_lists_only_my_posted_deductions_for_the_year(): void
    {
        $me    = $this->employee();
        $other = $this->employee();
        $this->deduction($me, ['month' => 8]);
        $this->deduction($me, ['month' => 9]);
        $this->deduction($me, ['month' => 10, 'status' => 'draft']);
        $this->deduction($me, ['month' => 7, 'status' => 'voided']);
        $this->deduction($me, ['month' => 6, 'year' => now()->year - 1]);
        $this->deduction($other, ['month' => 9]);

        $this->actingAs($me)->get(route('hr.leave-credits.my'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/MyCredits')
                ->has('tardiness', 2)
                ->where('tardiness.0.month', 9)
                ->where('tardiness.1.month', 8)
                ->where('tardiness.0.charged_vl', '0.510'));
    }
}
