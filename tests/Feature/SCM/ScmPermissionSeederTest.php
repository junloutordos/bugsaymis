<?php

namespace Tests\Feature\SCM;

use App\Models\Role;
use Database\Seeders\SCMPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmPermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_workflow_roles_get_the_permissions_the_spec_assigns(): void
    {
        foreach (['Faculty', 'Registrar', 'CID Chief', 'OCD', 'SSD Chief', 'Administrator'] as $name) {
            Role::create(['name' => $name]);
        }

        (new SCMPermissionSeeder())->run();

        $has = fn (string $role, string $perm) => Role::where('name', $role)->first()->permissions()->where('name', $perm)->exists();
        $this->assertTrue($has('SSD Chief', 'scm.packet.view-all'));
        $this->assertTrue($has('SSD Chief', 'scm.packet.lock'));
        $this->assertTrue($has('OCD', 'scm.packet.view-all'));
        $this->assertTrue($has('CID Chief', 'scm.packet.check'));
        $this->assertTrue($has('Registrar', 'scm.packet.check'));
        $this->assertFalse($has('Faculty', 'scm.packet.lock'));
        $this->assertFalse($has('SSD Chief', 'scm.packet.unlock'));
    }
}
