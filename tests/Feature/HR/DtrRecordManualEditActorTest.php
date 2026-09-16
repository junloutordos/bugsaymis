<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers DtrRecordController::edit() recording which kind of actor made a
 * manual punch correction, so the Attendance Monitoring roster can show the
 * "(Manual)" label only for HR-made edits, not Administrator ones.
 */
class DtrRecordManualEditActorTest extends TestCase
{
    use RefreshDatabase;

    private function hrManager(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.dtr.manage'],
            ['module' => 'DTR', 'description' => 'Manage DTR'],
        );
        $role = Role::create(['name' => 'HRDtrManager_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    private function administrator(): User
    {
        $role = Role::firstOrCreate(['name' => 'Administrator']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_edit_by_hr_flags_manually_edited_by_admin_as_false(): void
    {
        $hr = $this->hrManager();
        $employee = User::factory()->create();

        $record = DtrRecord::create([
            'user_id'           => $employee->id,
            'work_date'         => '2026-07-01',
            'attendance_status' => 'present',
            'source'            => 'biometric',
        ]);

        $this->actingAs($hr)
            ->patch(route('hr.dtr.edit', $record->id), ['time_in_am' => '08:00:00'])
            ->assertRedirect();

        $record->refresh();
        $this->assertTrue($record->time_manually_edited);
        $this->assertFalse((bool) $record->manually_edited_by_admin);
    }

    public function test_edit_by_administrator_flags_manually_edited_by_admin_as_true(): void
    {
        $admin = $this->administrator();
        $employee = User::factory()->create();

        $record = DtrRecord::create([
            'user_id'           => $employee->id,
            'work_date'         => '2026-07-01',
            'attendance_status' => 'present',
            'source'            => 'biometric',
        ]);

        $this->actingAs($admin)
            ->patch(route('hr.dtr.edit', $record->id), ['time_in_am' => '08:00:00'])
            ->assertRedirect();

        $record->refresh();
        $this->assertTrue($record->time_manually_edited);
        $this->assertTrue((bool) $record->manually_edited_by_admin);
    }
}
