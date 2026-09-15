<?php

namespace Tests\Feature\HR;

use App\Models\HR\BiometricLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BiometricResolveDeviceScopingTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'hr.biometric.manage'], ['module' => 'HR', 'description' => 'x']);
        $role = Role::firstOrCreate(['name' => 'HR']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_resolving_a_log_does_not_resolve_the_same_device_employee_id_from_a_different_device(): void
    {
        $logOnDeviceA = BiometricLog::create([
            'device_employee_id' => '5',
            'device_id'          => 'guardhouse-gt200',
            'log_datetime'       => '2026-09-10 08:00:00',
            'log_type'           => 'time_in',
            'source'             => 'api',
            'is_resolved'        => false,
            'is_duplicate'       => false,
        ]);

        $logOnDeviceB = BiometricLog::create([
            'device_employee_id' => '5',
            'device_id'          => 'FP2-ABC123',
            'log_datetime'       => '2026-09-10 08:05:00',
            'log_type'           => 'time_in',
            'source'             => 'api',
            'is_resolved'        => false,
            'is_duplicate'       => false,
        ]);

        $employeeOnDeviceA = User::factory()->create();

        $this->actingAs($this->manager())
            ->post(route('hr.biometric.resolve', $logOnDeviceA->id), ['user_id' => $employeeOnDeviceA->id])
            ->assertRedirect();

        $this->assertTrue($logOnDeviceA->fresh()->is_resolved);
        $this->assertSame($employeeOnDeviceA->id, $logOnDeviceA->fresh()->user_id);

        // The bug: device B's log for the SAME device_employee_id must stay
        // untouched — it's a different physical device, possibly a
        // completely different real person.
        $this->assertFalse($logOnDeviceB->fresh()->is_resolved);
        $this->assertNull($logOnDeviceB->fresh()->user_id);
    }
}
