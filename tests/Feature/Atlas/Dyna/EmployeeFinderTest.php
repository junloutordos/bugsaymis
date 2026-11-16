<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Division;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\EmployeeFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeFinderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->person('Admin Person', 'admin@pshs.test', 'Administrator');
    }

    private function person(string $name, ?string $email = null, string $role = 'Staff', ?Division $div = null, array $extra = []): User
    {
        $u = User::factory()->create(array_merge(['name' => $name, 'email' => $email ?? strtolower(str_replace(' ', '.', preg_replace('/[^A-Za-z ]/', '', $name))).'@pshs.test', 'status' => 'active', 'account_type' => 'employee', 'division_id' => $div?->id], $extra));
        $u->roles()->attach(Role::firstOrCreate(['name' => $role]));

        return $u->fresh();
    }

    private function find(string $q, ?User $as = null): array
    {
        return app(EmployeeFinder::class)->find($as ?? $this->admin, $q);
    }

    public function test_it_finds_a_person_whatever_order_commas_titles_and_middle_initials_are_typed(): void
    {
        $juan = $this->person('Juan Miguel Dela Cruz');

        foreach (['Juan Dela Cruz', 'Dela Cruz, Juan', 'Dela Cruz Juan M.', 'Dr. Juan M. Dela Cruz', 'juan delacruz ', 'JUAN DELA CRUZ'] as $typed) {
            $r = $this->find($typed);
            $this->assertSame('found', $r['status'], "typed: {$typed}");
            $this->assertSame($juan->id, $r['user']->id, "typed: {$typed}");
        }
    }

    public function test_it_ignores_accents_and_tolerates_a_small_typo(): void
    {
        $nino = $this->person('Niño Peñalosa');

        $this->assertSame($nino->id, $this->find('Nino Penalosa')['user']->id);
        $this->assertSame($nino->id, $this->find('Ninyo Penalosa')['user']->id ?? null);
        $this->assertSame($nino->id, $this->find('Nino Penalosa ')['user']->id);
        $this->assertSame($nino->id, $this->find('Penalosaa')['user']->id);
    }

    public function test_a_nickname_an_email_and_an_employee_number_also_work(): void
    {
        $r = $this->person('Roberto Santos Villanueva', 'rvillanueva@pshs.test', 'Staff', null, ['nickname' => 'Bobby', 'employee_no' => 'E-1042']);

        $this->assertSame($r->id, $this->find('Bobby')['user']->id);
        $this->assertSame($r->id, $this->find('rvillanueva@pshs.test')['user']->id);
        $this->assertSame($r->id, $this->find('E-1042')['user']->id);
    }

    public function test_two_people_with_the_same_name_are_never_guessed_between(): void
    {
        $a = $this->person('Maria Santos', 'm.santos1@pshs.test');
        $b = $this->person('Maria Santos', 'm.santos2@pshs.test');

        $r = $this->find('Maria Santos');

        $this->assertSame('ambiguous', $r['status']);
        $this->assertCount(2, $r['candidates']);
        $this->assertSame($a->id, $this->find('m.santos1@pshs.test')['user']->id); // an email settles it
    }

    public function test_a_first_name_shared_by_several_people_asks_which_one_and_none_is_none(): void
    {
        $this->person('Ana Reyes');
        $this->person('Ana Cruz');

        $this->assertSame('ambiguous', $this->find('Ana')['status']);
        $this->assertSame('none', $this->find('Zzzz Nobody')['status']);
        $this->assertSame('none', $this->find('  ')['status']);
    }

    public function test_the_search_stays_inside_the_askers_scope(): void
    {
        $cid = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $other = Division::create(['division_name' => 'Admin Division', 'status' => 'active']);
        $chief = $this->person('Chief Person', null, 'DivisionChief', $cid);
        $mine = $this->person('Lea Mendoza', null, 'Staff', $cid);
        $this->person('Lea Mendez', null, 'Staff', $other);
        $staff = $this->person('Plain Staff', null, 'Staff', $cid);

        $this->assertSame($mine->id, $this->find('Lea Mendoza', $chief)['user']->id);
        $this->assertSame('none', $this->find('Lea Mendez', $chief)['status']); // outside the division
        $this->assertSame('none', $this->find('Lea Mendoza', $staff)['status']); // staff only see themselves
        $this->assertSame('found', $this->find('Plain Staff', $staff)['status']);
    }

    public function test_inactive_people_and_non_employees_are_not_found(): void
    {
        $this->person('Gone Person', null, 'Staff', null, ['status' => 'inactive']);
        $this->person('Student Person', null, 'Staff', null, ['account_type' => 'student']);

        $this->assertSame('none', $this->find('Gone Person')['status']);
        $this->assertSame('none', $this->find('Student Person')['status']);
    }
}
