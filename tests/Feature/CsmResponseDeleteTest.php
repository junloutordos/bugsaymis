<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CsmResponse;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CsmResponseDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function makeResponse(): CsmResponse
    {
        $user = User::factory()->create();
        return CsmResponse::create([
            'respondable_type' => Office::class, 'respondable_id' => 999,
            'user_id' => $user->id, 'client_type' => 'citizen',
            'region_of_residence' => 'Caraga', 'date_of_transaction' => now()->toDateString(),
            'office_availed' => 'Office', 'service_availed' => ['x'], 'cc1' => 1,
            'sqd0' => 1, 'sqd1' => 2, 'sqd2' => 3, 'sqd3' => 4, 'sqd4' => 5,
            'sqd5' => 5, 'sqd6' => 5, 'sqd7' => 5, 'sqd8' => 5,
        ]);
    }

    public function test_administrator_can_delete_without_audit_log(): void
    {
        $admin = $this->userWithRole('Administrator');
        $csm = $this->makeResponse();
        $before = AuditLog::where('auditable_type', CsmResponse::class)->count();

        $this->actingAs($admin)->delete(route('csm.destroy', $csm->id))
            ->assertRedirect(route('csm.list'));

        $this->assertDatabaseMissing('csm_responses', ['id' => $csm->id]);
        $this->assertSame($before, AuditLog::where('auditable_type', CsmResponse::class)->count());
        $this->assertSame(0, AuditLog::where('auditable_type', CsmResponse::class)->where('action', 'deleted')->count());
    }

    public function test_csm_view_only_user_cannot_delete(): void
    {
        $user = $this->userWithRole('Evaluation Committee');
        $perm = Permission::firstOrCreate(['name' => 'csm.view'], ['module' => 'CSM', 'description' => 'v']);
        Role::where('name', 'Evaluation Committee')->first()->permissions()->syncWithoutDetaching($perm);
        $csm = $this->makeResponse();

        $this->actingAs($user)->delete(route('csm.destroy', $csm->id))->assertForbidden();

        $this->assertDatabaseHas('csm_responses', ['id' => $csm->id]);
    }
}
