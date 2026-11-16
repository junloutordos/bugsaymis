<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Services\Atlas\Dyna\StudentFinder;
use App\Services\Atlas\Dyna\Tools\GetStudentInfoTool;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentFinderTest extends TestCase
{
    use RefreshDatabase;

    // students is a legacy table the test DB cannot roll back, so every name carries a token unique to this run.
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = 'Zq'.substr(md5(uniqid('', true)), 0, 8);
    }

    private function student(string $first, string $last, ?string $middle = null, array $extra = []): int
    {
        return \DB::table('students')->insertGetId(array_merge(['firstname' => $first, 'lastname' => $last, 'middlename' => $middle], $extra));
    }

    public function test_it_finds_a_student_in_any_name_order(): void
    {
        $id = $this->student('Lyndon', "Bermoy{$this->tag}", 'Reyes');

        foreach (["Lyndon R. Bermoy{$this->tag}", "Bermoy{$this->tag}, Lyndon", "bermoy{$this->tag} lyndon reyes", "Lyndon Bermoy{$this->tag}", "Bermoy{$this->tag}"] as $typed) {
            $r = app(StudentFinder::class)->find($typed);
            $this->assertSame('found', $r['status'], "typed: {$typed}");
            $this->assertSame($id, (int) $r['student']->id, "typed: {$typed}");
        }
    }

    public function test_a_system_id_or_lrn_is_exact(): void
    {
        $id = $this->student('Ana', "Reyes{$this->tag}", null, ['pisaysystemID' => $sid = substr($this->tag, 2), 'lrn' => $lrn = '9'.substr($this->tag, 3)]);

        $this->assertSame($id, (int) app(StudentFinder::class)->find($sid)['student']->id);
        $this->assertSame($id, (int) app(StudentFinder::class)->find($lrn)['student']->id);
    }

    public function test_two_students_with_the_same_name_return_a_choice_with_only_name_and_grade(): void
    {
        $this->student("Mark{$this->tag}", 'Cruz', 'A');
        $this->student("Mark{$this->tag}", 'Cruz', 'B');

        $r = app(StudentFinder::class)->find("Mark{$this->tag} Cruz");

        $this->assertSame('ambiguous', $r['status']);
        $this->assertCount(2, $r['candidates']);
        $this->assertSame(['grade_level', 'name'], collect($r['candidates'][0])->keys()->sort()->values()->all());
    }

    public function test_an_unknown_name_is_none(): void
    {
        $this->assertSame('none', app(StudentFinder::class)->find("Nobody{$this->tag}")['status']);
    }

    public function test_the_student_tool_asks_which_one_instead_of_guessing(): void
    {
        $this->student("Lia{$this->tag}", 'Santos', 'A');
        $this->student("Lia{$this->tag}", 'Santos', 'B');
        $role = Role::create(['name' => 'Dyna Test '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'students.enrollment.view'], ['module' => 'Atlas', 'description' => 'x']));
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $result = (new GetStudentInfoTool())->execute($user, ['identifier' => "Santos, Lia{$this->tag}"]);

        $this->assertArrayHasKey('clarify', $result);
        $this->assertCount(2, $result['candidates']);
    }
}
