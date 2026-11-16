<?php

namespace Tests\Feature\Security;

use App\Models\Role;
use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Security audit 2026-11-15: any logged-in employee could assign a driver/vehicle to any vehicle request. */
class DriverAssignmentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function request(): VehicleRequest
    {
        $requester = User::factory()->create();

        return VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'OCD Approved']);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);

        return $user->fresh();
    }

    public function test_plain_employee_cannot_assign_a_driver(): void
    {
        $req = $this->request();
        $driver = User::factory()->create(['position' => 'Driver']);

        $this->actingAs(User::factory()->create())
            ->postJson("/vehicle-requests/{$req->id}/assign-driver", ['driver_id' => $driver->id])
            ->assertForbidden();

        $this->assertNull($req->fresh()->driver_id);
    }

    public function test_plain_employee_cannot_list_drivers(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/drivers')->assertForbidden();
    }

    public function test_gsu_head_can_assign_a_driver_and_list_drivers(): void
    {
        $req = $this->request();
        $driver = User::factory()->create(['position' => 'Driver']);
        $gsu = $this->userWithRole('GSU Head');

        $this->actingAs($gsu)->getJson('/api/drivers')->assertOk();
        $this->actingAs($gsu)
            ->postJson("/vehicle-requests/{$req->id}/assign-driver", ['driver_id' => $driver->id])
            ->assertSuccessful();

        $this->assertSame($driver->id, $req->fresh()->driver_id);
    }

    public function test_administrator_can_assign_a_driver(): void
    {
        $req = $this->request();
        $driver = User::factory()->create(['position' => 'Driver']);

        $this->actingAs($this->userWithRole('Administrator'))
            ->postJson("/vehicle-requests/{$req->id}/assign-driver", ['driver_id' => $driver->id])
            ->assertSuccessful();
    }
}
