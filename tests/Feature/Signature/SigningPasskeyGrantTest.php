<?php

namespace Tests\Feature\Signature;

use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyService;
use App\Services\SigningPasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\VirtualAuthenticator;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SigningPasskeyGrantTest extends TestCase
{
    use RefreshDatabase;

    private SigningPasskeyService $signing;
    private DigitalSignatureService $sig;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mfa.passkeys.enabled' => true, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
        $this->signing = app(SigningPasskeyService::class);
        $this->sig = app(DigitalSignatureService::class);
    }

    /** @return array{0: User, 1: VirtualAuthenticator} user with MFA, a passkey, a PIN, and passkey signing ON */
    private function signer(bool $toggle = true): array
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        $user = $user->fresh();
        $auth = new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
        $passkeys = app(PasskeyService::class);
        $passkeys->register($user, $auth->createCredential($passkeys->registrationOptions($user)), 'Laptop');
        Storage::fake('s3');
        Storage::disk('s3')->put('signatures/test.png', 'png');
        $this->sig->setPin($user, '123456');
        $user->forceFill(['signature_passkey_enabled' => $toggle, 'electronic_signature' => 'signatures/test.png'])->save();

        return [$user->fresh(), $auth];
    }

    /** A tap is good for ONE HTTP request (a controller may check the PIN twice inside it); simulate the next request. */
    private function nextRequest(): void
    {
        app()->instance('request', Request::create('/'));
    }

    private function nextRequestThen(callable $f)
    {
        $this->nextRequest();

        return $f();
    }

    private function tap(User $user, VirtualAuthenticator $auth, int $uses = 1)
    {
        return $this->signing->verify($user, $auth->getAssertion($this->signing->options($user)), $uses);
    }

    public function test_grant_is_single_use_per_request_and_repeat_checks_inside_it_pass(): void
    {
        [$u, $auth] = $this->signer();
        $this->assertTrue($this->tap($u, $auth)->ok);

        $this->assertTrue($this->sig->verifyPin($u, 'passkey'));
        $this->assertTrue($this->sig->verifyPin($u, 'passkey'), 'controllers check twice (canSign + performSign) inside one request');
        $this->nextRequest();
        $this->assertFalse($this->sig->verifyPin($u, 'passkey'), 'the next request needs a new tap');
    }

    public function test_bulk_grant_allows_n_uses_then_fails_and_clamps_to_20(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth, 3);
        foreach (range(1, 3) as $i) {
            $this->nextRequest();
            $this->assertTrue($this->sig->verifyPin($u, 'passkey'), "use $i");
        }
        $this->nextRequest();
        $this->assertFalse($this->sig->verifyPin($u, 'passkey'));

        $this->tap($u, $auth, 50);
        $granted = 0;
        while ($this->nextRequestThen(fn () => $this->sig->verifyPin($u, 'passkey'))) {
            $granted++;
        }
        $this->assertSame(20, $granted);
    }

    public function test_grant_expires(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth);
        $this->travel(91)->seconds();
        $this->assertFalse($this->sig->verifyPin($u, 'passkey'));
    }

    public function test_bulk_grant_lives_three_minutes(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth, 5);
        $this->travel(170)->seconds();
        $this->assertTrue($this->sig->verifyPin($u, 'passkey'));
        $this->travel(20)->seconds();
        $this->nextRequest();
        $this->assertFalse($this->sig->verifyPin($u, 'passkey'));
    }

    public function test_grant_is_not_valid_for_another_user_or_another_session(): void
    {
        [$a, $authA] = $this->signer();
        [$b] = $this->signer();
        $this->tap($a, $authA);

        $this->assertFalse($this->sig->verifyPin($b, 'passkey'));

        session()->put('sigpk.bind', 'another-session');
        $this->assertFalse($this->sig->verifyPin($a, 'passkey'));
    }

    public function test_toggle_off_user_cannot_use_the_sentinel_even_with_a_forced_grant(): void
    {
        [$u] = $this->signer(false);
        session()->put('sigpk.bind', 'forced');
        Cache::put('sigpk.grant.'.$u->id.'.forced', ['uses' => 5, 'exp' => now()->addMinute()->getTimestamp()], 90);

        $this->assertFalse($this->sig->verifyPin($u, 'passkey'));
    }

    public function test_passkeys_flag_off_refuses_the_sentinel(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth);
        config(['mfa.passkeys.enabled' => false]);

        $this->assertFalse($this->sig->verifyPin($u->fresh(), 'passkey'));
    }

    public function test_locked_signature_refuses_even_with_a_grant(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth);
        $u->forceFill(['signature_locked_at' => now()])->save();

        $this->assertFalse($this->sig->verifyPin($u->fresh(), 'passkey'));
    }

    public function test_rehearsal_precedes_the_grant(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth);
        $this->mock(ImpersonationService::class, function ($m) {
            $m->shouldReceive('rehearsalApplies')->andReturn(true);
            $m->shouldReceive('enterRehearsal')->andReturn(false);
        });

        $this->assertFalse($this->sig->verifyPin($u, 'passkey'));
    }

    public function test_assert_signing_pin_accepts_the_sentinel_and_the_pin_still_works(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth);
        $this->sig->assertSigningPin($u, 'passkey');
        $this->assertTrue(true);

        $this->sig->assertSigningPin($u, '123456');
        $this->nextRequest();

        try {
            $this->sig->assertSigningPin($u, 'passkey');
            $this->fail('expected a refusal without a grant');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Passkey confirmation expired', $e->errors()['pin'][0]);
        }
    }

    public function test_sentinel_does_not_burn_the_pin_lockout(): void
    {
        [$u] = $this->signer();
        for ($i = 0; $i < 10; $i++) {
            $this->assertFalse($this->sig->verifyPin($u, 'passkey'));
        }
        $this->assertTrue($this->sig->verifyPin($u, '123456'));
    }

    public function test_failed_assertion_issues_no_grant(): void
    {
        [$u] = $this->signer();
        $other = new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
        $result = $this->signing->verify($u, $other->getAssertion($this->signing->options($u)));

        $this->assertFalse($result->ok);
        $this->assertFalse($this->sig->verifyPin($u, 'passkey'));
    }

    public function test_a_user_without_a_pin_cannot_use_passkey_signing(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth);
        $u->forceFill(['signature_pin' => null])->save();

        $this->assertFalse($this->sig->verifyPin($u->fresh(), 'passkey'), 'after an admin reset the PIN is gone: the passkey is not a substitute');
    }

    public function test_passkey_signing_needs_two_step_sign_in_to_still_be_on(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth);
        $u->forceFill(['two_factor_confirmed_at' => null])->save();

        $this->assertFalse($this->sig->verifyPin($u->fresh(), 'passkey'));
    }

    public function test_a_lock_timeout_refuses_instead_of_erroring(): void
    {
        [$u, $auth] = $this->signer();
        $this->tap($u, $auth);
        $lock = Cache::lock('sigpk.grant.'.$u->id.'.'.session('sigpk.bind').'.lock', 30);
        $this->assertTrue($lock->get());
        $this->nextRequest();

        $this->assertFalse($this->sig->verifyPin($u, 'passkey'));
    }
}
