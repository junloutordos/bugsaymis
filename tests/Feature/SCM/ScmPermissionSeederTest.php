<?php

namespace Tests\Feature\SCM;

use App\Models\Role;
use Database\Seeders\SCMPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmPermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_lock_and_coordinator_check_are_designation_based_not_role_based(): void
    {
        foreach (['Faculty', 'Registrar', 'CID Chief', 'OCD', 'Administrator'] as $name) {
            Role::create(['name' => $name]);
        }

        // Residence Hall migrations create an SSD Chief role; remove it so only this seeder's own work is checked.
        Role::where('name', 'SSD Chief')->delete();

        (new SCMPermissionSeeder())->run();

        // SSD Chief and the grade coordinators are designations: no role is seeded for them and Faculty gets neither power.
        $this->assertNull(Role::where('name', 'SSD Chief')->first());
        $faculty = Role::where('name', 'Faculty')->first()->permissions()->pluck('name')->all();
        $this->assertNotContains('scm.packet.lock', $faculty);
        $this->assertNotContains('scm.packet.check', $faculty);
    }

    public function test_workflow_roles_get_the_permissions_the_spec_assigns(): void
    {
        foreach (['Faculty', 'Registrar', 'CID Chief', 'OCD', 'Administrator'] as $name) {
            Role::create(['name' => $name]);
        }

        (new SCMPermissionSeeder())->run();

        $has = fn (string $role, string $perm) => Role::where('name', $role)->first()->permissions()->where('name', $perm)->exists();
        $this->assertTrue($has('OCD', 'scm.packet.view-all'));
        $this->assertTrue($has('CID Chief', 'scm.packet.check'));
        $this->assertTrue($has('Registrar', 'scm.packet.check'));
        $this->assertFalse($has('Faculty', 'scm.packet.lock'));
    }
}
