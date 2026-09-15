<?php

namespace Tests\Feature\Guidance;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Covers the "View Full Profile" addition to the EGCU Cumulative Record page
 * (guidance.cumulative.show) — reuses StudentProfilePresenter (see
 * MyAdvisoryTest for the adviser-side coverage of the same presenter) behind
 * the module's own existing guidance.cumulative.view permission. No new
 * permission, no new scoping — Guidance already has campus-wide,
 * non-section-scoped student lookup here.
 */
class CumulativeRecordProfileTest extends TestCase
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

    private function guidanceCounselor(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'guidance.cumulative.view'],
            ['module' => 'Guidance', 'description' => 'View EGCU cumulative records'],
        );
        $role = Role::create(['name' => 'Guidance_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_guidance_counselor_sees_the_students_full_profile_on_the_cumulative_record_page(): void
    {
        $counselor = $this->guidanceCounselor();
        $student = $this->makeStudent([
            'mother_name' => 'Maria Doe', 'father_name' => 'Jose Doe',
            'lrn' => '123456789012', 'nickname' => 'Jan',
        ]);

        $response = $this->actingAs($counselor)->get(route('guidance.cumulative.show', $student->pisaysystemID));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Guidance/CumulativeRecords/Show')
            ->where('studentProfile.student_id', $student->id)
            ->where('studentProfile.nickname', 'Jan')
            ->where('studentProfile.lrn', '123456789012')
            ->where('studentProfile.mother.name', 'Maria Doe')
            ->where('studentProfile.father.name', 'Jose Doe')
        );
    }

    public function test_user_without_guidance_permission_cannot_view_the_cumulative_record_page(): void
    {
        $user = User::factory()->create();
        $student = $this->makeStudent();

        $response = $this->actingAs($user)->get(route('guidance.cumulative.show', $student->pisaysystemID));

        $response->assertForbidden();
    }
}
