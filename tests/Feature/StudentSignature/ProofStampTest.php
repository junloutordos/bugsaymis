<?php

namespace Tests\Feature\StudentSignature;

use App\Models\Student;
use App\Services\StudentSignature\StudentProofStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class ProofStampTest extends TestCase
{
    use MakesStudentSignatureFixtures, RefreshDatabase;

    private StudentProofStamp $stamp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        $this->stamp = app(StudentProofStamp::class);
    }

    private function webRequest(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);

        return $request;
    }

    /** A stateless (bearer token) request for $student carrying the token with $name. */
    private function tokenRequest(Student $student, string $name): Request
    {
        $token = $student->createToken($name);
        $request = Request::create('/');
        $request->setUserResolver(fn () => Student::find($student->id)->withAccessToken($token->accessToken));

        return $request;
    }

    public function test_web_proof_for_one_student_is_not_seen_for_another_in_the_same_session(): void
    {
        $a = $this->makeSigStudent();
        $b = $this->makeSigStudent(['student_email' => 'b.stamp@crc.pshs.edu.ph']);
        $request = $this->webRequest();

        $this->stamp->put($request, $a);

        $this->assertNotNull($this->stamp->get($request, $a));
        $this->assertNull($this->stamp->get($request, $b), 'a shared-computer account switch must not inherit proof');
    }

    public function test_web_proof_can_be_forgotten_and_goes_stale_after_ten_minutes(): void
    {
        $a = $this->makeSigStudent();
        $request = $this->webRequest();
        $this->stamp->put($request, $a);

        $this->stamp->forget($request, $a);
        $this->assertNull($this->stamp->get($request, $a));

        $this->stamp->put($request, $a);
        $this->travel(11)->minutes();
        $this->assertNull($this->stamp->fresh($request, $a));
    }

    public function test_mobile_proof_on_one_token_is_not_fresh_for_another_token(): void
    {
        $student = $this->makeSigStudent();
        $one = $this->tokenRequest($student, 'one');
        $two = $this->tokenRequest($student, 'two');

        $this->stamp->put($one, $student);

        $this->assertNotNull($this->stamp->get($one, $student));
        $this->assertNull($this->stamp->get($two, $student));
    }

    public function test_mobile_proof_is_isolated_per_student_and_expires(): void
    {
        $a = $this->makeSigStudent();
        $b = $this->makeSigStudent(['student_email' => 'b2.stamp@crc.pshs.edu.ph']);
        $request = $this->tokenRequest($a, 'one');

        $this->stamp->put($request, $a);
        $this->assertNull($this->stamp->get($request, $b));

        $this->stamp->forget($request, $a);
        $this->assertNull($this->stamp->get($request, $a));

        $this->stamp->put($request, $a);
        $this->travel(11)->minutes();
        $this->assertNull($this->stamp->fresh($request, $a));
    }
}
