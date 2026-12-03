<?php

namespace Tests\Feature\Security;

use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** A parent account reaches a child only after the student confirms by email; students never use the parent routes. */
class ParentLinkAccessTest extends TestCase
{
    use RefreshDatabase;

    private string $code;

    private string $code2;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Mail::fake();
        $this->code = 'A'.substr(uniqid(), -8);
        $this->code2 = 'B'.substr(uniqid(), -8);
    }

    private function student(string $barcode): int
    {
        return DB::table('students')->insertGetId([
            'lastname' => 'Cruz', 'firstname' => 'Ana', 'status' => 'active',
            'pisaysystemID' => $barcode, 'student_email' => strtolower($barcode).'@example.test',
        ]);
    }

    private function parent(?int $id = null): ParentContact
    {
        $parent = new ParentContact(['name' => 'Maria', 'email' => uniqid().'@example.test', 'password' => Hash::make('password123'), 'status' => 'active']);
        if ($id) {
            $parent->id = $id;
        }
        $parent->save();

        return $parent;
    }

    private function link(int $parentId, int $studentId): void
    {
        DB::table('student_parent_contact')->insert(['student_id' => $studentId, 'parent_contact_id' => $parentId, 'relationship' => 'mother']);
    }

    private function call_(object $who, string $method, string $path, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$who->createToken('t')->plainTextToken)
            ->json($method, '/api/mobile/'.$path, $body);
    }

    public function test_a_parent_cannot_link_a_child_without_the_students_confirmation(): void
    {
        $id = $this->student($this->code);
        $parent = $this->parent();

        $this->assertContains($this->call_($parent, 'POST', "students/{$this->code}/link")->status(), [404, 405]);

        $this->assertSame(0, DB::table('student_parent_contact')->count());
        $this->call_($parent, 'GET', "attendance/{$id}/today")->assertForbidden();
    }

    public function test_a_student_id_cannot_be_looked_up_for_the_childs_details(): void
    {
        $this->student($this->code);

        $this->call_($this->parent(), 'GET', "students/{$this->code}")->assertNotFound()->assertDontSee(strtolower($this->code).'@example.test');
    }

    public function test_a_student_token_is_rejected_on_every_parent_route(): void
    {
        $other = $this->student($this->code);
        $me = $this->student($this->code2);
        $this->parent($me); // a parent whose id equals this student's id
        $this->link($me, $other);

        foreach ([
            ['GET', 'students'], ['GET', 'attendance'], ['GET', "attendance/{$other}/today"],
            ['GET', "students/{$other}/grades"], ['GET', "students/{$other}/schedule"],
            ['GET', 'link-requests'], ['POST', 'link-requests'], ['DELETE', 'link-requests/1'],
            ['DELETE', "students/{$this->code}/link"],
        ] as [$method, $path]) {
            $this->call_(Student::find($me), $method, $path, ['student_id' => $this->code])->assertForbidden();
        }

        $this->assertSame(1, DB::table('student_parent_contact')->count());
        $this->assertSame(0, DB::table('student_link_requests')->count());
    }

    public function test_a_linked_parent_still_sees_and_can_unlink_their_child(): void
    {
        $id = $this->student($this->code);
        $parent = $this->parent();
        $this->link($parent->id, $id);

        $this->call_($parent, 'GET', 'students')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->call_($parent, 'GET', "attendance/{$id}/today")->assertOk();
        $this->call_($parent, 'GET', "students/{$id}/grades")->assertOk();
        $this->call_($parent, 'DELETE', "students/{$this->code}/link")->assertOk();
        $this->assertSame(0, DB::table('student_parent_contact')->count());
    }

    public function test_link_requests_are_limited_per_parent(): void
    {
        $this->student($this->code);
        $parent = $this->parent();

        for ($i = 0; $i < 5; $i++) {
            $this->call_($parent, 'POST', 'link-requests', ['student_id' => $this->code])->assertOk();
        }
        $this->call_($parent, 'POST', 'link-requests', ['student_id' => $this->code])->assertStatus(429);
    }
}
