<?php

namespace Tests\Feature\StudentSignature;

use App\Mail\StudentSignatureChangedMail;
use App\Mail\StudentSignatureProofCodeMail;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class ProofCodeTest extends TestCase
{
    use MakesStudentSignatureFixtures, RefreshDatabase;

    private StudentSignatureCredentialService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Mail::fake();
        $this->svc = app(StudentSignatureCredentialService::class);
    }

    private function request(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);

        return $request;
    }

    private function sendAndCaptureCode($student): string
    {
        RateLimiter::clear('student-sigcred-send:'.$student->id);
        $this->svc->sendEmailCode($student);
        $code = null;
        Mail::assertSent(StudentSignatureProofCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    public function test_send_code_mails_the_school_address_only(): void
    {
        $student = $this->makeSigStudent(['student_email' => 'juan.sig@crc.pshs.edu.ph']);

        $code = $this->sendAndCaptureCode($student);

        Mail::assertSent(StudentSignatureProofCodeMail::class, fn ($m) => $m->hasTo('juan.sig@crc.pshs.edu.ph'));
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
    }

    public function test_no_student_email_refuses_and_sends_nothing(): void
    {
        $student = $this->makeSigStudent(['student_email' => '']);
        RateLimiter::clear('student-sigcred-send:'.$student->id);

        try {
            $this->svc->sendEmailCode($student);
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
            $this->assertStringContainsString('Registrar', $e->errors()['code'][0]);
        }
        Mail::assertNothingSent();
    }

    public function test_second_send_within_a_minute_is_refused(): void
    {
        $student = $this->makeSigStudent();
        RateLimiter::clear('student-sigcred-send:'.$student->id);
        $this->svc->sendEmailCode($student);

        $this->expectException(ValidationException::class);
        $this->svc->sendEmailCode($student);
    }

    public function test_correct_code_sets_fresh_proof_and_is_single_use(): void
    {
        $student = $this->makeSigStudent();
        $code = $this->sendAndCaptureCode($student);
        $request = $this->request();

        $this->assertFalse($this->svc->hasFreshProof($student, $request));
        $this->assertTrue($this->svc->verifyEmailCode($student, $code, $request));
        $this->assertTrue($this->svc->hasFreshProof($student, $request));
        $this->assertFalse($this->svc->verifyEmailCode($student, $code, $this->request()), 'a code works once');
    }

    public function test_five_wrong_codes_burn_the_code(): void
    {
        $student = $this->makeSigStudent();
        $code = $this->sendAndCaptureCode($student);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->svc->verifyEmailCode($student, $wrong, $this->request()));
        }

        $this->assertFalse($this->svc->verifyEmailCode($student, $code, $this->request()));
        $this->assertNull(Cache::get('student-sigcred.code.'.$student->id));
    }

    public function test_proof_expires_after_ten_minutes(): void
    {
        $student = $this->makeSigStudent();
        $code = $this->sendAndCaptureCode($student);
        $request = $this->request();
        $this->svc->verifyEmailCode($student, $code, $request);

        $this->travel(11)->minutes();

        $this->assertFalse($this->svc->hasFreshProof($student, $request));
    }

    public function test_pin_change_sends_a_notice_with_a_working_lock_link(): void
    {
        $student = $this->makeSigStudent();

        $this->svc->recordEvent($student, 'signature.pin_changed');

        $url = null;
        Mail::assertSent(StudentSignatureChangedMail::class, function ($m) use (&$url, $student) {
            $url = $m->lockUrl;

            return $m->hasTo($student->student_email) && $m->what === 'Signature PIN changed';
        });
        $this->assertNotNull($url);
        $this->assertTrue(Request::create($url)->hasValidSignature());
        $this->assertFalse(Request::create($url.'&tampered=1')->hasValidSignature());
    }

    public function test_lock_and_unlock_notices_carry_no_lock_link(): void
    {
        $student = $this->makeSigStudent();

        $this->svc->lock($student);

        Mail::assertSent(StudentSignatureChangedMail::class, fn ($m) => $m->what === 'Signing locked' && $m->lockUrl === null);
    }
}
