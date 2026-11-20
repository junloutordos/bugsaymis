<?php

namespace Tests\Feature\StudentSignature;

use App\Mail\StudentSignatureProofCodeMail;
use App\Models\Student;
use App\Models\StudentSignatureCredential;
use App\Models\StudentSignatureEvent;
use App\Models\StudentSignatureImage;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class SignatureControllerTest extends TestCase
{
    use MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
    }

    /** A request signed in to the portal as $student; $proof adds a fresh emailed-code proof. */
    private function as(Student $student, bool $proof = false, array $extra = [])
    {
        $session = ['student_pisaysystemID' => $student->pisaysystemID] + $extra;
        if ($proof) {
            $session[StudentSignatureCredentialService::SESSION_PROOF] = $student->id.'|'.now()->toIso8601String();
        }

        return $this->withSession($session);
    }

    public function test_requires_a_student_portal_session(): void
    {
        $this->get(route('student-portal.signature'))->assertRedirect(route('student-portal.login'));
    }

    public function test_show_returns_the_setup_state(): void
    {
        $student = $this->makeSigStudent();

        $page = $this->as($student)->get(route('student-portal.signature'))->assertOk()->viewData('page');

        $this->assertSame('StudentPortal/Signature', $page['component']);
        $props = $page['props'];
        $this->assertFalse($props['hasSignature']);
        $this->assertFalse($props['hasPin']);
        $this->assertFalse($props['locked']);
        $this->assertTrue($props['hasSchoolEmail']);
        $this->assertSame([], $props['activity']);
    }

    public function test_save_needs_fresh_proof_then_succeeds_for_drawn_and_uploaded(): void
    {
        $student = $this->makeSigStudent();
        $payload = ['signature_base64' => $this->strokePng(), 'source' => 'drawn'];

        $this->as($student)->postJson(route('student-portal.signature.save'), $payload)
            ->assertStatus(409)->assertJson(['proof_required' => 'email']);

        $this->as($student, true)->postJson(route('student-portal.signature.save'), $payload)
            ->assertOk()->assertJsonStructure(['ok', 'signatureUri']);
        $this->as($student, true)->postJson(route('student-portal.signature.save'), ['signature_base64' => $this->strokePng(), 'source' => 'uploaded'])
            ->assertOk();

        $sources = StudentSignatureImage::where('student_id', $student->id)->orderBy('id')->pluck('source')->all();
        $this->assertSame(['drawn', 'uploaded'], $sources);
    }

    public function test_save_rejects_a_bad_image_with_a_field_error(): void
    {
        $student = $this->makeSigStudent();

        $this->as($student, true)->postJson(route('student-portal.signature.save'), ['signature_base64' => 'data:image/png;base64,AAAA', 'source' => 'uploaded'])
            ->assertStatus(422)->assertJsonValidationErrors('signature_base64');
    }

    public function test_pin_set_requires_proof_confirmation_and_six_digits(): void
    {
        $student = $this->makeSigStudent();

        $this->as($student)->postJson(route('student-portal.signature.pin'), ['pin' => '123456', 'pin_confirmation' => '123456'])
            ->assertStatus(409);
        $this->as($student, true)->postJson(route('student-portal.signature.pin'), ['pin' => '12345', 'pin_confirmation' => '12345'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->as($student, true)->postJson(route('student-portal.signature.pin'), ['pin' => '123456', 'pin_confirmation' => '999999'])
            ->assertStatus(422);

        $this->as($student, true)->postJson(route('student-portal.signature.pin'), ['pin' => '123456', 'pin_confirmation' => '123456'])
            ->assertOk();
        $hash = StudentSignatureCredential::where('student_id', $student->id)->value('pin_hash');
        $this->assertTrue(Hash::check('123456', $hash));
        $this->assertTrue(StudentSignatureEvent::where('student_id', $student->id)->where('action', 'signature.pin_set')->exists());
    }

    public function test_change_pin_needs_the_current_pin_unless_forgot_with_proof(): void
    {
        $student = $this->makeSigStudent();
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        $new = ['pin' => '654321', 'pin_confirmation' => '654321'];

        $this->as($student, true)->postJson(route('student-portal.signature.pin'), $new + ['current_pin' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('current_pin');
        $this->as($student, true)->postJson(route('student-portal.signature.pin'), $new + ['current_pin' => '123456'])
            ->assertOk();
        $this->assertTrue(StudentSignatureEvent::where('student_id', $student->id)->where('action', 'signature.pin_changed')->exists());

        $this->as($student, true)->postJson(route('student-portal.signature.pin'), ['pin' => '111111', 'pin_confirmation' => '111111', 'forgot' => true])
            ->assertOk();
        $this->assertTrue(Hash::check('111111', StudentSignatureCredential::where('student_id', $student->id)->value('pin_hash')));
    }

    public function test_locked_blocks_changes_with_423(): void
    {
        $student = $this->makeSigStudent();
        app(StudentSignatureCredentialService::class)->lock($student);

        $this->as($student, true)->postJson(route('student-portal.signature.pin'), ['pin' => '123456', 'pin_confirmation' => '123456'])
            ->assertStatus(423)->assertJson(['locked' => true]);
        $this->as($student, true)->postJson(route('student-portal.signature.save'), ['signature_base64' => $this->strokePng(), 'source' => 'drawn'])
            ->assertStatus(423);
    }

    public function test_unlock_needs_fresh_proof(): void
    {
        $student = $this->makeSigStudent();
        app(StudentSignatureCredentialService::class)->lock($student);
        $this->travel(2)->seconds(); // a proof must postdate the lock

        $this->as($student)->postJson(route('student-portal.signature.unlock'))->assertStatus(409);
        $this->assertTrue(app(StudentSignatureCredentialService::class)->isLocked($student));

        $this->as($student, true)->postJson(route('student-portal.signature.unlock'))->assertOk();
        $this->assertFalse(app(StudentSignatureCredentialService::class)->isLocked($student));
    }

    public function test_code_endpoints_send_then_verify_and_refuse_without_a_school_email(): void
    {
        $student = $this->makeSigStudent();
        $this->as($student)->postJson(route('student-portal.signature.code'))->assertOk();
        $code = null;
        Mail::assertSent(StudentSignatureProofCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });
        $this->as($student)->postJson(route('student-portal.signature.code.verify'), ['code' => $code])->assertOk();
        $this->as($student)->postJson(route('student-portal.signature.code.verify'), ['code' => '12345'])->assertStatus(422);

        $noEmail = $this->makeSigStudent(['student_email' => '']);
        $this->as($noEmail)->postJson(route('student-portal.signature.code'))
            ->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_lock_link_locks_once_and_a_tampered_link_is_403(): void
    {
        $student = $this->makeSigStudent();
        $url = URL::temporarySignedRoute('student-portal.signature.lock', now()->addDay(), ['student' => $student->id]);

        $this->get($url)->assertRedirect();
        $this->get($url)->assertRedirect();
        $this->assertTrue(app(StudentSignatureCredentialService::class)->isLocked($student));
        $this->assertSame(1, StudentSignatureEvent::where('student_id', $student->id)->where('action', 'signature.locked')->count());

        $other = $this->makeSigStudent();
        $this->get(str_replace('/'.$student->id.'?', '/'.$other->id.'?', $url))->assertForbidden();
        $this->assertFalse(app(StudentSignatureCredentialService::class)->isLocked($other));
    }

    public function test_impersonating_admin_gets_403_on_every_mutation_and_nothing_is_written(): void
    {
        $student = $this->makeSigStudent();
        $imp = ['student_impersonated_by' => 1];
        $calls = [
            ['postJson', 'student-portal.signature.pin', ['pin' => '123456', 'pin_confirmation' => '123456']],
            ['postJson', 'student-portal.signature.save', ['signature_base64' => $this->strokePng(), 'source' => 'drawn']],
            ['deleteJson', 'student-portal.signature.remove', []],
            ['postJson', 'student-portal.signature.code', []],
            ['postJson', 'student-portal.signature.code.verify', ['code' => '123456']],
            ['postJson', 'student-portal.signature.unlock', []],
        ];

        foreach ($calls as [$method, $route, $data]) {
            $this->as($student, true, $imp)->{$method}(route($route), $data)->assertForbidden();
        }

        $this->assertSame(0, StudentSignatureCredential::where('student_id', $student->id)->count());
        $this->assertSame(0, StudentSignatureImage::where('student_id', $student->id)->count());
        Mail::assertNothingSent();
    }

    public function test_one_students_session_cannot_touch_another_students_credentials(): void
    {
        $a = $this->makeSigStudent();
        $b = $this->makeSigStudent(['student_email' => 'b.sig@crc.pshs.edu.ph']);

        $this->as($a, true)->postJson(route('student-portal.signature.pin'), ['pin' => '123456', 'pin_confirmation' => '123456'])->assertOk();

        $this->assertTrue(app(StudentSignatureCredentialService::class)->hasPin($a));
        $this->assertFalse(app(StudentSignatureCredentialService::class)->hasPin($b));
    }

    public function test_verify_pin_endpoint_returns_an_ok_flag(): void
    {
        $student = $this->makeSigStudent();
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');

        $this->as($student)->postJson(route('student-portal.signature.verify-pin'), ['pin' => '123456'])->assertOk()->assertJson(['ok' => true]);
        $this->as($student)->postJson(route('student-portal.signature.verify-pin'), ['pin' => '000000'])->assertOk()->assertJson(['ok' => false]);
    }

    public function test_throttle_is_per_student_not_per_campus_ip(): void
    {
        $a = $this->makeSigStudent();
        $b = $this->makeSigStudent(['student_email' => 'b2.sig@crc.pshs.edu.ph']);

        for ($i = 0; $i < 12; $i++) {
            $this->as($a)->postJson(route('student-portal.signature.verify-pin'), ['pin' => '000000'])->assertOk();
        }
        $this->as($a)->postJson(route('student-portal.signature.verify-pin'), ['pin' => '000000'])->assertStatus(429);

        $this->as($b)->postJson(route('student-portal.signature.verify-pin'), ['pin' => '000000'])->assertOk();
    }

    public function test_a_proof_given_before_the_lock_cannot_unlock(): void
    {
        $student = $this->makeSigStudent();
        $svc = app(StudentSignatureCredentialService::class);

        // A proof is given at T0 (e.g. a code seen on a hijacked session) ...
        $oldProof = now()->toIso8601String();
        $this->travel(3)->minutes();
        // ... the real student then locks signing at T0+3 ("This wasn't me") ...
        $svc->lock($student);
        $this->travel(2)->minutes();

        // ... the old proof is still under 10 minutes old, but it predates the lock.
        $this->withSession(['student_pisaysystemID' => $student->pisaysystemID, StudentSignatureCredentialService::SESSION_PROOF => $student->id.'|'.$oldProof])
            ->postJson(route('student-portal.signature.unlock'))->assertStatus(409);
        $this->assertTrue($svc->isLocked($student));

        // A proof given after the lock does unlock.
        $this->as($student, true)->postJson(route('student-portal.signature.unlock'))->assertOk();
        $this->assertFalse($svc->isLocked($student));
    }
}
