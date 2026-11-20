<?php

namespace Tests\Feature\Mobile;

use App\Models\DigitalSignature;
use App\Models\Student;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class StudentAlpApiTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
    }

    private function readyStudent(array $attrs = []): Student
    {
        $student = $this->makeSigStudent($attrs);
        app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);

        return $student;
    }

    /** Resets the auth guard's cached user (it lives for the whole test) and returns fresh headers for $student. */
    private function auth(Student $student): array
    {
        $this->app['auth']->forgetGuards();

        return $this->bearerHeaders($student);
    }

    private function bearerHeaders(Student $student): array
    {
        return ['Authorization' => 'Bearer '.$student->createToken('t')->plainTextToken];
    }

    public function test_index_lists_the_active_membership_with_the_same_shape_as_the_web(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle('Robotics Club'), $student);

        $json = $this->withHeaders($this->auth($student))->getJson('/api/mobile/student/alp')->assertOk()->json();

        $this->assertTrue($json['setupComplete']);
        $this->assertFalse($json['locked']);
        $this->assertSame($member->id, $json['memberships'][0]['id']);
        $this->assertSame('Robotics Club', $json['memberships'][0]['program']);
        $this->assertTrue($json['memberships'][0]['can_sign']);
        $this->assertFalse($json['memberships'][0]['signed']);
    }

    public function test_sign_is_idempotent_and_refuses_wrong_pin_and_other_students(): void
    {
        $student = $this->readyStudent();
        $other = $this->readyStudent(['student_email' => 'o.alpapi@crc.pshs.edu.ph']);
        $mine = $this->alpMember($this->alpCycle(), $student);
        $theirs = $this->alpMember($this->alpCycle('Math Club'), $other);
        $headers = $this->auth($student);

        $this->withHeaders($headers)->postJson("/api/mobile/student/alp/memberships/{$mine->id}/sign", ['pin' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->withHeaders($headers)->postJson("/api/mobile/student/alp/memberships/{$theirs->id}/sign", ['pin' => '123456'])->assertForbidden();
        $this->withHeaders($headers)->postJson("/api/mobile/student/alp/memberships/{$mine->id}/sign", ['pin' => '123456'])
            ->assertOk()->assertJsonStructure(['ok', 'signed_at']);
        $this->withHeaders($headers)->postJson("/api/mobile/student/alp/memberships/{$mine->id}/sign", ['pin' => 'ignored'])->assertOk();

        $this->assertSame(1, DigitalSignature::count());
        $row = $this->withHeaders($headers)->getJson('/api/mobile/student/alp')->json('memberships.0');
        $this->assertTrue($row['signed']);
        $this->assertFalse($row['can_sign']);
    }

    public function test_the_passkey_sentinel_is_refused_on_mobile_too(): void
    {
        $student = $this->readyStudent();
        $mine = $this->alpMember($this->alpCycle(), $student);

        $this->withHeaders($this->auth($student))->postJson("/api/mobile/student/alp/memberships/{$mine->id}/sign", ['pin' => 'passkey'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
    }

    public function test_page_loads_are_not_part_of_the_signing_throttle(): void
    {
        $student = $this->readyStudent();
        $this->alpMember($this->alpCycle(), $student);
        $headers = $this->auth($student);

        for ($i = 0; $i < 20; $i++) {
            $this->withHeaders($headers)->getJson('/api/mobile/student/alp')->assertOk();
            $this->withHeaders($headers)->getJson('/api/mobile/student/signature')->assertOk();
        }
    }
}
