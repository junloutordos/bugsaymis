<?php

namespace Tests\Feature\Security;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Security audit 2026-11-15: any employee could list/export every student's PII; only the sidebar hid it. */
class StudentDirectoryAccessTest extends TestCase
{
    use RefreshDatabase;

    private function withRole(string $role): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => $role])->id);

        return $u->fresh();
    }

    public function test_plain_employee_cannot_list_export_or_open_the_raw_student_row(): void
    {
        $plain = User::factory()->create();

        foreach (['/students', '/students/export', '/students/export/count', '/students/1/edit'] as $url) {
            $this->actingAs($plain)->getJson($url)->assertForbidden();
        }
    }

    public function test_registrar_and_administrator_can_still_list_and_count(): void
    {
        foreach (['Registrar', 'Administrator'] as $role) {
            $u = $this->withRole($role);
            $this->actingAs($u)->getJson('/students/export/count')->assertOk();
        }
    }
}
