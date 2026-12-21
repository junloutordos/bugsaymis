<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\ServiceCreditRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** My Credits lists worked rest days / holidays from the DTR so Plantilla Teaching can claim a service credit. */
class RestDayWorkServiceCreditTest extends TestCase
{
    use RefreshDatabase;

    private function employee(string $category): User
    {
        $perm = Permission::firstOrCreate(['name' => 'hr.leave.credits.view'], ['module' => 'HR', 'description' => 'view']);
        $role = Role::create(['name' => 'Credits ' . uniqid()]);
        $role->permissions()->attach($perm);
        $user = User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function dtr(User $u, string $date, array $attrs = []): DtrRecord
    {
        return DtrRecord::create($attrs + [
            'user_id' => $u->id, 'work_date' => $date, 'day_type' => 'regular', 'attendance_status' => 'present',
            'hours_worked' => 8, 'is_rest_day_work' => true,
        ]);
    }

    public function test_teaching_sees_worked_rest_days_with_claimed_flag(): void
    {
        $me = $this->employee('Plantilla Teaching');
        $sat = now()->previous('Saturday')->toDateString();
        $sun = now()->previous('Sunday')->toDateString();
        $this->dtr($me, $sat, ['hours_worked' => 8.4]);
        $this->dtr($me, $sun);
        // A fixed weekday: subDays(3) landed on the Sat/Sun rows above on Tue/Wed.
        $this->dtr($me, now()->previous('Wednesday')->toDateString(), ['is_rest_day_work' => false]); // ordinary day
        $this->dtr($me, now()->subDays(40)->toDateString(), ['hours_worked' => 3]);                  // under 4 h

        ServiceCreditRecord::create([
            'user_id' => $me->id, 'service_date' => $sun, 'service_type' => 'other', 'hours_rendered' => 8,
            'days_equivalent' => 1, 'status' => 'pending',
        ]);

        $this->actingAs($me)->get(route('hr.leave-credits.my'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/MyCredits')
                ->has('restDayWork', 2)
                ->where('restDayWork', function ($rows) use ($sat, $sun) {
                    $rows = collect($rows)->keyBy('date');

                    return $rows[$sat]['hours'] == 8.0 && $rows[$sat]['claimed'] === false
                        && $rows[$sun]['claimed'] === true;
                }));
    }

    public function test_rejected_claim_leaves_the_day_claimable(): void
    {
        $me  = $this->employee('Plantilla Teaching');
        $sat = now()->previous('Saturday')->toDateString();
        $this->dtr($me, $sat);
        ServiceCreditRecord::create([
            'user_id' => $me->id, 'service_date' => $sat, 'service_type' => 'other', 'hours_rendered' => 8,
            'days_equivalent' => 1, 'status' => 'rejected',
        ]);

        $this->actingAs($me)->get(route('hr.leave-credits.my'))
            ->assertInertia(fn (Assert $page) => $page->where('restDayWork.0.claimed', false));
    }

    public function test_non_teaching_and_cos_get_no_service_credit_list(): void
    {
        foreach (['Plantilla Non-Teaching', 'COS Non Teaching'] as $category) {
            $me = $this->employee($category);
            $this->dtr($me, now()->previous('Saturday')->toDateString());

            $this->actingAs($me)->get(route('hr.leave-credits.my'))
                ->assertInertia(fn (Assert $page) => $page->has('restDayWork', 0));
        }
    }
}
