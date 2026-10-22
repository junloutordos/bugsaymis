<?php

namespace Tests\Feature\Mobile;

use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StudentEndpointsRejectParentTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
    }

    /** Student and parent_contact ids share one number space; a parent with the same id must not see the student. */
    private function studentAndParentWithSameId(): array
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Dela Cruz',
            'firstname' => 'Juan',
            'status' => 'active',
        ]);

        $parent = new ParentContact([
            'name' => 'Maria Santos',
            'email' => 'maria.santos.parent@gmail.com',
            'password' => Hash::make('password123'),
            'status' => 'active',
        ]);
        $parent->id = $id;
        $parent->save();

        return [Student::find($id), ParentContact::find($id)];
    }

    public function test_parent_token_is_rejected_on_student_self_endpoints(): void
    {
        [, $parent] = $this->studentAndParentWithSameId();
        $token = $parent->createToken('test')->plainTextToken;

        foreach (['profile', 'grades', 'schedule', 'attendance', 'portal/dashboard', 'portal/medical'] as $path) {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson("/api/mobile/student/{$path}")
                ->assertForbidden();
        }
    }

    public function test_student_token_still_reaches_student_self_endpoints(): void
    {
        [$student] = $this->studentAndParentWithSameId();
        $token = $student->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/mobile/student/profile')
            ->assertOk();
    }
}
