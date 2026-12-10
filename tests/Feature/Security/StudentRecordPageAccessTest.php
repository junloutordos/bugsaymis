<?php

namespace Tests\Feature\Security;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The student profile and ID card carry the same limit as the student list that links to them. */
class StudentRecordPageAccessTest extends TestCase
{
    use RefreshDatabase;

    private function studentId(): int
    {
        return (int) DB::table('students')->insertGetId(['lastname' => 'Aguilera', 'firstname' => 'Nicole']);
    }

    private function userWithRole(?string $role): User
    {
        $user = User::factory()->create();
        if ($role) {
            $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);
        }

        return $user->fresh();
    }

    public function test_other_staff_cannot_open_a_student_profile_or_id_card(): void
    {
        $id = $this->studentId();
        $staff = $this->userWithRole('Faculty');

        $this->actingAs($staff)->get("/students/{$id}")->assertForbidden();
        $this->actingAs($staff)->get("/students/{$id}/id-card")->assertForbidden();
    }

    public function test_registrar_and_administrator_still_can(): void
    {
        $id = $this->studentId();

        foreach (['Registrar', 'Administrator'] as $role) {
            $user = $this->userWithRole($role);
            $this->actingAs($user)->get("/students/{$id}")->assertOk();
            $this->actingAs($user)->get("/students/{$id}/id-card")->assertOk();
        }
    }
}
