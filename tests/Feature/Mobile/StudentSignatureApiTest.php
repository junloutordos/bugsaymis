<?php

namespace Tests\Feature\Mobile;

use App\Mail\StudentSignatureProofCodeMail;
use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class StudentSignatureApiTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]); // see StudentSosTriggerTest
        Storage::fake('s3');
        Mail::fake();
    }

    /** The auth guard caches the first request's user for the whole test, so reset it before each call. */
    private function api(?string $auth = null): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $auth ? $this->withHeader('Authorization', $auth) : $this;
    }

    private function bearer(Student $student): string
    {
        return 'Bearer '.$student->createToken('t'.uniqid())->plainTextToken;
    }

    private function codeFor(Student $student, string $auth): string
    {
        RateLimiter::clear('student-sigcred-send:'.$student->id);
        $this->api($auth)->postJson('/api/mobile/student/signature/code')->assertOk();
        $code = null;
        Mail::assertSent(StudentSignatureProofCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    private function prove(Student $student, string $auth): void
    {
        $code = $this->codeFor($student, $auth);
        $this->api($auth)->postJson('/api/mobile/student/signature/code/verify', ['code' => $code])->assertOk();
    }

    public function test_every_endpoint_rejects_a_parent_token_and_no_token(): void
    {
        $student = $this->makeSigStudent();
        $membershipId = $this->alpMember($this->alpCycle(), $student)->id; // a real id: route binding runs before the guard check
        $parent = new ParentContact(['name' => 'Maria Santos', 'email' => 'maria.sig.parent@gmail.com', 'password' => Hash::make('password123'), 'status' => 'active']);
        $parent->id = $student->id;
        $parent->save();
        $parentToken = 'Bearer '.ParentContact::find($student->id)->createToken('t')->plainTextToken;

        $calls = [
            ['getJson', '/signature'], ['postJson', '/signature'], ['deleteJson', '/signature'], ['postJson', '/signature/pin'],
            ['postJson', '/signature/code'], ['postJson', '/signature/code/verify'], ['postJson', '/signature/unlock'],
            ['postJson', '/signature/verify-pin'], ['getJson', '/alp'], ['postJson', "/alp/memberships/{$membershipId}/sign"],
        ];
        foreach ($calls as [$method, $path]) {
            $this->api($parentToken)->{$method}('/api/mobile/student'.$path)->assertForbidden();
            $this->api()->{$method}('/api/mobile/student'.$path)->assertUnauthorized();
        }
    }

    public function test_status_describes_the_setup_state(): void
    {
        $student = $this->makeSigStudent();

        $this->api($this->bearer($student))->getJson('/api/mobile/student/signature')
            ->assertOk()
            ->assertJson(['hasSignature' => false, 'hasPin' => false, 'locked' => false, 'hasSchoolEmail' => true, 'activity' => []]);
    }

    public function test_full_setup_flow_with_a_student_token(): void
    {
        $student = $this->makeSigStudent();
        $auth = $this->bearer($student);
        $payload = ['signature_base64' => $this->strokePng(), 'source' => 'drawn'];

        $this->api($auth)->postJson('/api/mobile/student/signature', $payload)
            ->assertStatus(409)->assertJson(['proof_required' => 'email']);

        $this->prove($student, $auth);
        $this->api($auth)->postJson('/api/mobile/student/signature', $payload)->assertOk()->assertJsonStructure(['ok', 'signatureUri']);
        $this->api($auth)->postJson('/api/mobile/student/signature/pin', ['pin' => '123456', 'pin_confirmation' => '123456'])->assertOk();

        $this->api($auth)->getJson('/api/mobile/student/signature')
            ->assertOk()->assertJson(['hasSignature' => true, 'hasPin' => true]);
        $this->api($auth)->postJson('/api/mobile/student/signature/verify-pin', ['pin' => '123456'])->assertOk()->assertJson(['ok' => true]);
        $this->api($auth)->postJson('/api/mobile/student/signature/verify-pin', ['pin' => '000000'])->assertOk()->assertJson(['ok' => false]);
    }

    public function test_a_proof_on_one_token_does_not_count_for_another_token(): void
    {
        $student = $this->makeSigStudent();
        $one = $this->bearer($student);
        $two = $this->bearer($student);
        $this->prove($student, $one);

        $this->api($one)->postJson('/api/mobile/student/signature/pin', ['pin' => '123456', 'pin_confirmation' => '123456'])->assertOk();
        $this->api($two)->postJson('/api/mobile/student/signature/pin', ['pin' => '654321', 'pin_confirmation' => '654321'])
            ->assertStatus(409);
    }

    public function test_a_locked_student_gets_423_and_unlocking_needs_a_proof_after_the_lock(): void
    {
        $student = $this->makeSigStudent();
        $auth = $this->bearer($student);
        $this->prove($student, $auth);
        $this->travel(2)->seconds();
        app(StudentSignatureCredentialService::class)->lock($student);

        $this->api($auth)->postJson('/api/mobile/student/signature/pin', ['pin' => '123456', 'pin_confirmation' => '123456'])
            ->assertStatus(423)->assertJson(['locked' => true]);
        $this->api($auth)->postJson('/api/mobile/student/signature/unlock')->assertStatus(409);

        $this->travel(2)->seconds();
        $this->prove($student, $auth);
        $this->api($auth)->postJson('/api/mobile/student/signature/unlock')->assertOk();
        $this->assertFalse(app(StudentSignatureCredentialService::class)->isLocked($student));
    }

    public function test_sending_a_code_without_a_school_email_is_a_422(): void
    {
        $student = $this->makeSigStudent(['student_email' => '']);

        $this->api($this->bearer($student))->postJson('/api/mobile/student/signature/code')
            ->assertStatus(422)->assertJsonValidationErrors('code');
    }
}
