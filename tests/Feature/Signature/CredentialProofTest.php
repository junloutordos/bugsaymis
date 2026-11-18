<?php

namespace Tests\Feature\Signature;

use App\Mail\SignatureProofCodeMail;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\SignatureCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CredentialProofTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): SignatureCredentialService
    {
        return app(SignatureCredentialService::class);
    }

    private function req(): Request
    {
        $r = Request::create('/');
        $r->setLaravelSession(app('session.store'));

        return $r;
    }

    private function plain(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    private function mfaUser(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'two_factor_confirmed_at' => now()]);
    }

    public function test_proof_kind_follows_mfa_enrolment(): void
    {
        $this->assertSame('email', $this->svc()->proofKind($this->plain()));
        $this->assertSame('mfa', $this->svc()->proofKind($this->mfaUser()));
    }

    public function test_no_proof_by_default(): void
    {
        $this->assertFalse($this->svc()->hasFreshProof($this->plain(), $this->req()));
        $this->assertFalse($this->svc()->hasFreshProof($this->mfaUser(), $this->req()));
    }

    public function test_mfa_user_needs_a_fresh_step_up_stamp(): void
    {
        $u = $this->mfaUser();
        $r = $this->req();

        session(['mfa_fresh_at' => now()->subHour()->toIso8601String()]);
        $this->assertFalse($this->svc()->hasFreshProof($u, $r));

        session(['mfa_fresh_at' => now()->toIso8601String()]);
        $this->assertTrue($this->svc()->hasFreshProof($u, $r));
    }

    public function test_email_code_grants_proof_once_and_is_single_use(): void
    {
        Mail::fake();
        $u = $this->plain();
        $r = $this->req();

        $this->svc()->sendEmailCode($u);
        $code = null;
        Mail::assertSent(SignatureProofCodeMail::class, function ($m) use (&$code, $u) {
            $code = $m->code;

            return $m->hasTo($u->email);
        });

        $this->assertTrue($this->svc()->verifyEmailCode($u, $code, $r));
        $this->assertTrue($this->svc()->hasFreshProof($u, $r));
        $this->assertFalse($this->svc()->verifyEmailCode($u, $code, $r)); // consumed
    }

    public function test_five_wrong_codes_kill_the_code(): void
    {
        Mail::fake();
        $u = $this->plain();
        $this->svc()->sendEmailCode($u);
        $code = null;
        Mail::assertSent(SignatureProofCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });

        foreach (range(1, 5) as $i) {
            $this->assertFalse($this->svc()->verifyEmailCode($u, '000000', $this->req()));
        }

        $this->assertFalse($this->svc()->verifyEmailCode($u, $code, $this->req())); // even the right one is dead now
    }

    public function test_expired_code_is_rejected(): void
    {
        Mail::fake();
        $u = $this->plain();
        $this->svc()->sendEmailCode($u);
        $code = null;
        Mail::assertSent(SignatureProofCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });

        Cache::forget('sigcred.code.'.$u->id);

        $this->assertFalse($this->svc()->verifyEmailCode($u, $code, $this->req()));
    }

    public function test_sending_codes_is_throttled_to_one_per_minute(): void
    {
        Mail::fake();
        $u = $this->plain();

        $this->svc()->sendEmailCode($u);

        $this->expectException(ValidationException::class);
        $this->svc()->sendEmailCode($u);
    }

    public function test_wrong_current_pin_fails_and_shares_the_signing_lockout(): void
    {
        $u = $this->plain();
        app(DigitalSignatureService::class)->setPin($u, '123456');

        foreach (range(1, 5) as $i) {
            try {
                $this->svc()->assertCurrentPin($u, '000000');
                $this->fail('expected a validation error');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('current_pin', $e->errors());
            }
        }

        $this->expectException(ValidationException::class); // 6th attempt: locked out even with the right PIN
        $this->svc()->assertCurrentPin($u, '123456');
    }

    public function test_current_pin_is_not_asked_when_none_is_set(): void
    {
        $this->svc()->assertCurrentPin($this->plain(), null);

        $this->addToAssertionCount(1);
    }

    public function test_is_locked_follows_the_column(): void
    {
        $u = $this->plain();
        $this->assertFalse($this->svc()->isLocked($u));

        $u->forceFill(['signature_locked_at' => now()])->save();
        $this->assertTrue($this->svc()->isLocked($u->fresh()));
    }
}
