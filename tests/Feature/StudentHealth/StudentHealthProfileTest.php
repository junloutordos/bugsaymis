<?php

namespace Tests\Feature\StudentHealth;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Covers the "View Full Profile" addition to Student Medical Records
 * (students.health.show) — reuses StudentProfilePresenter (see
 * MyAdvisoryTest for the adviser-side coverage of the same presenter) behind
 * the module's own existing students.health.view permission. No new
 * permission, no new scoping — Health Services already has campus-wide,
 * non-section-scoped student lookup here.
 */
class StudentHealthProfileTest extends TestCase
{
    use RefreshDatabase;

    private function makeStudent(array $overrides = []): Student
    {
        $id = DB::table('students')->insertGetId(array_merge([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F',
            'batch' => '2026', 'pisaysystemID' => 'P'.substr(uniqid(), -9),
        ], $overrides));

        return Student::find($id);
    }

    private function nurse(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'students.health.view'],
            ['module' => 'Student Health', 'description' => 'View student medical records'],
        );
        $role = Role::create(['name' => 'Nurse_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_nurse_sees_the_students_full_profile_on_the_medical_record_page(): void
    {
        $nurse = $this->nurse();
        $student = $this->makeStudent([
            'mother_name' => 'Maria Doe', 'father_name' => 'Jose Doe',
            'lrn' => '123456789012', 'nickname' => 'Jan',
        ]);

        $response = $this->actingAs($nurse)->get(route('students.health.show', $student->pisaysystemID));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('StudentHealth/Show')
            ->where('profile.student_id', $student->id)
            ->where('profile.nickname', 'Jan')
            ->where('profile.lrn', '123456789012')
            ->where('profile.mother.name', 'Maria Doe')
            ->where('profile.father.name', 'Jose Doe')
        );
    }

    public function test_user_without_health_permission_cannot_view_the_medical_record_page(): void
    {
        $user = User::factory()->create();
        $student = $this->makeStudent();

        $response = $this->actingAs($user)->get(route('students.health.show', $student->pisaysystemID));

        $response->assertForbidden();
    }
}
