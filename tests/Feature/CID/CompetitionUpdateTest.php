<?php

namespace Tests\Feature\CID;

use App\Models\CID\Competition;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ERR-2026-0169: the edit modal always submits `employees` and `students`;
 * the inactive type's placeholder rows must not be validated.
 */
class CompetitionUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coach = User::factory()->create();
        $permission  = Permission::firstOrCreate(['name' => 'cid.competitions.view'], ['module' => 'CID', 'description' => 'cid.competitions.view']);
        $role        = Role::create(['name' => 'Role_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $this->coach->roles()->attach($role->id);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title'            => 'Regional Quiz Bee',
            'competition_type' => 'student',
            'organizer'        => '',
            'venue'            => '',
            'level'            => 'regional',
            'date_from'        => '2026-10-01',
            'date_to'          => '',
            'represents_pshs'  => true,
            'remarks'          => '',
            'file_itjr'        => false,
            // What the edit modal sends for a student record: a null placeholder employee row.
            'employees'        => [['user_id' => null, 'award' => '']],
            'students'         => [],
            'co_coaches'       => [],
        ], $overrides);
    }

    private function studentId(): int
    {
        return DB::table('students')->insertGetId([
            'lastname' => 'Cruz', 'firstname' => 'Juan', 'middlename' => '', 'sex' => 'M', 'batch' => '2026',
        ]);
    }

    public function test_updating_a_student_competition_ignores_the_placeholder_employee_row(): void
    {
        $studentId = $this->studentId();
        $competition = Competition::create([
            'title' => 'Regional Quiz Bee', 'competition_type' => 'student', 'level' => 'regional',
            'date_from' => '2026-10-01', 'created_by' => $this->coach->id,
        ]);

        $response = $this->actingAs($this->coach)->put(
            route('cid.competitions.update', $competition),
            $this->payload(['students' => [['student_id' => $studentId, 'award' => '1st Place']]]),
        );

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('competition_participants', [
            'competition_id' => $competition->id, 'student_id' => $studentId, 'role' => 'participant', 'award' => '1st Place',
        ]);
    }

    public function test_updating_an_employee_competition_ignores_the_empty_student_list(): void
    {
        $competition = Competition::create([
            'title' => 'Teachers Fair', 'competition_type' => 'employee', 'level' => 'campus',
            'date_from' => '2026-10-01', 'created_by' => $this->coach->id,
        ]);

        $response = $this->actingAs($this->coach)->put(
            route('cid.competitions.update', $competition),
            $this->payload([
                'competition_type' => 'employee',
                'employees'        => [['user_id' => $this->coach->id, 'award' => 'Gold']],
            ]),
        );

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('competition_participants', [
            'competition_id' => $competition->id, 'user_id' => $this->coach->id, 'award' => 'Gold',
        ]);
    }

    public function test_a_student_competition_still_requires_a_student(): void
    {
        $competition = Competition::create([
            'title' => 'Regional Quiz Bee', 'competition_type' => 'student', 'level' => 'regional',
            'date_from' => '2026-10-01', 'created_by' => $this->coach->id,
        ]);

        $this->actingAs($this->coach)
            ->put(route('cid.competitions.update', $competition), $this->payload())
            ->assertSessionHasErrors('students');
    }
}
