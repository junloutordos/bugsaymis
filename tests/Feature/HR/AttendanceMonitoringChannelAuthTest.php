<?php

namespace Tests\Feature\HR;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceMonitoringChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    // .env.testing defaults BROADCAST_CONNECTION to 'null', which trivially
    // authorizes every channel — must force the real pusher driver BEFORE
    // the app boots (routes/channels.php registers against whichever driver
    // is active at boot time), same pattern as SosChannelAuthTest.
    protected function setUp(): void
    {
        putenv('BROADCAST_CONNECTION=pusher');
        putenv('PUSHER_APP_KEY=test-key');
        putenv('PUSHER_APP_SECRET=test-secret');
        putenv('PUSHER_APP_ID=test-app-id');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('BROADCAST_CONNECTION');
        putenv('PUSHER_APP_KEY');
        putenv('PUSHER_APP_SECRET');
        putenv('PUSHER_APP_ID');

        parent::tearDown();
    }

    public function test_user_with_attendance_monitor_permission_can_join_biometric_feed(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.attendance.monitor'],
            ['module' => 'HR', 'description' => 'x']
        );
        $role = Role::firstOrCreate(['name' => 'DivisionChief']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $this->actingAs($user);

        $response = $this->postJson('/broadcasting/auth', [
            'channel_name' => 'private-biometric-feed',
            'socket_id'    => '1234.5678',
        ]);

        $response->assertOk();
    }

    public function test_user_without_any_relevant_permission_is_denied(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->postJson('/broadcasting/auth', [
            'channel_name' => 'private-biometric-feed',
            'socket_id'    => '1234.5678',
        ]);

        $response->assertForbidden();
    }
}
