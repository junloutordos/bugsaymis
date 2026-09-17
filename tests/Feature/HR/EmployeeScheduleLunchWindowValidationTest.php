<?php

namespace Tests\Feature\HR;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A native <input type="time"> is easy to leave on the wrong AM/PM half
 * (e.g. "01:46" instead of "13:46") without either the browser or the old
 * date_format:H:i validation ever catching it. This traced back a real
 * production incident: SchedulePreset "COS Non Teaching" had exactly this
 * mistake on its Monday lunch_end, and EmployeeScheduleController::assign()
 * then stamped that identical bad value onto every employee it was bulk-
 * assigned to. Covers both entry points that accept daily_schedules.
 */
class EmployeeScheduleLunchWindowValidationTest extends TestCase
{
    use RefreshDatabase;

    private function hrScheduleManager(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.schedule.manage'],
            ['module' => 'HR', 'description' => 'Manage schedules'],
        );
        $role = Role::create(['name' => 'HRScheduleManager_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_store_preset_rejects_lunch_end_at_or_before_lunch_start(): void
    {
        $hr = $this->hrScheduleManager();

        $this->actingAs($hr)
            ->post(route('hr.schedules.presets.store'), [
                'name'            => 'Bad Preset',
                'schedule_type'   => 'fixed',
                'daily_schedules' => [
                    'Mon' => [
                        'time_in'     => '07:30',
                        'time_out'    => '16:30',
                        'lunch_start' => '12:00',
                        'lunch_end'   => '01:46',
                    ],
                ],
            ])
            ->assertSessionHasErrors('daily_schedules.Mon.lunch_end');

        $this->assertDatabaseMissing('schedule_presets', ['name' => 'Bad Preset']);
    }

    public function test_store_preset_accepts_a_valid_lunch_window(): void
    {
        $hr = $this->hrScheduleManager();

        $this->actingAs($hr)
            ->post(route('hr.schedules.presets.store'), [
                'name'            => 'Good Preset',
                'schedule_type'   => 'fixed',
                'daily_schedules' => [
                    'Mon' => [
                        'time_in'     => '07:30',
                        'time_out'    => '16:30',
                        'lunch_start' => '12:00',
                        'lunch_end'   => '13:00',
                    ],
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('schedule_presets', ['name' => 'Good Preset']);
    }

    public function test_submit_rejects_lunch_end_at_or_before_lunch_start(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)
            ->post(route('hr.schedules.submit'), [
                'name'            => 'My Flex Schedule',
                'daily_schedules' => [
                    'Mon' => [
                        'time_in'     => '08:00',
                        'time_out'    => '17:00',
                        'lunch_start' => '12:00',
                        'lunch_end'   => '00:40',
                    ],
                ],
                'effective_date' => now()->addDay()->toDateString(),
            ])
            ->assertSessionHasErrors('daily_schedules.Mon.lunch_end');

        $this->assertDatabaseMissing('employee_schedules', ['user_id' => $employee->id]);
    }
}
