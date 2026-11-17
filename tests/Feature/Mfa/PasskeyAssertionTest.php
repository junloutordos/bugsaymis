<?php

namespace Tests\Feature\Mfa;

use App\Models\AuditLog;
use App\Models\MfaPasskey;
use App\Models\User;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyException;
use App\Services\Mfa\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

class PasskeyAssertionTest extends TestCase
{
    use RefreshDatabase;

    private PasskeyService $passkeys;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mfa.passkeys.enabled' => true, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
        $this->passkeys = app(PasskeyService::class);
    }

    private function user(): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        return $user->fresh();
    }

    private function device(?string $origin = null, ?string $rp = null): VirtualAuthenticator
    {
        return new VirtualAuthenticator($rp ?? 'mis.crc.pshs.edu.ph', $origin ?? 'https://mis.crc.pshs.edu.ph');
    }

    /** @return array{0: User, 1: VirtualAuthenticator, 2: MfaPasskey} */
    private function enrolled(): array
    {
        $user = $this->user();
        $auth = $this->device();
        $passkey = $this->passkeys->register($user, $auth->createCredential($this->passkeys->registrationOptions($user)), 'Laptop');

        return [$user, $auth, $passkey];
    }

    private function signIn(User $user, VirtualAuthenticator $auth, ?string $origin = null, ?int $count = null, ?callable $tamper = null)
    {
        $credential = $auth->getAssertion($this->passkeys->assertionOptions($user), $origin, $count);
        if ($tamper) {
            $credential = $tamper($credential);
        }

        return $this->passkeys->assert($user, $credential);
    }

    public function test_a_valid_assertion_passes_and_updates_the_counter_and_last_used(): void
    {
        [$user, $auth, $passkey] = $this->enrolled();

        $result = $this->signIn($user, $auth);

        $this->assertTrue($result->ok);
        $this->assertSame('ok', $result->reason);
        $fresh = $passkey->fresh();
        $this->assertSame(1, $fresh->sign_count);
        $this->assertNotNull($fresh->last_used_at);
        $this->assertTrue(AuditLog::where('action', 'mfa.passkey_used')->exists());
    }

    public function test_another_users_credential_is_rejected_and_counts_toward_the_limiter(): void
    {
        [$a, , ] = $this->enrolled();
        [, $bAuth] = $this->enrolled();

        $result = $this->signIn($a, $bAuth);

        $this->assertFalse($result->ok);
        $this->assertSame('invalid', $result->reason);
        $this->assertSame(1, RateLimiter::attempts('mfa:'.$a->id));
    }

    public function test_failures_are_shared_between_codes_and_passkeys_for_the_lockout(): void
    {
        [$user, $auth] = $this->enrolled();
        $mfa = app(MfaService::class);

        for ($i = 0; $i < 3; $i++) {
            $mfa->verify($user, '000000');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame('invalid', $this->signIn($user, $this->device())->reason);
        }

        $locked = $this->signIn($user, $auth);
        $this->assertSame('locked', $locked->reason);
        $this->assertGreaterThan(0, $locked->retryAfter);
        $this->assertSame('locked', $mfa->verify($user, '123456')->reason);
    }

    public function test_the_wrong_origin_and_the_wrong_relying_party_fail(): void
    {
        [$user, $auth] = $this->enrolled();

        $this->assertSame('invalid', $this->signIn($user, $auth, 'https://evil.example')->reason);
        $this->assertSame('invalid', $this->signIn($user, $this->device(null, 'evil.example'))->reason);
    }

    public function test_a_tampered_signature_fails(): void
    {
        [$user, $auth] = $this->enrolled();

        $result = $this->signIn($user, $auth, null, null, function (array $credential) {
            $sig = base64_decode(strtr($credential['response']['signature'], '-_', '+/'));
            $sig[10] = $sig[10] ^ "\xFF";
            $credential['response']['signature'] = rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');

            return $credential;
        });

        $this->assertSame('invalid', $result->reason);
    }

    public function test_a_registration_challenge_cannot_be_used_to_sign_in(): void
    {
        [$user, $auth] = $this->enrolled();
        $options = $this->passkeys->assertionOptions($user);
        $this->passkeys->registrationOptions($user); // replaces the stored challenge with a registration one

        $this->assertSame('expired', $this->passkeys->assert($user, $auth->getAssertion($options))->reason);
    }

    public function test_the_challenge_is_consumed_on_failure_and_on_success(): void
    {
        [$user, $auth] = $this->enrolled();

        $options = $this->passkeys->assertionOptions($user);
        $this->assertSame('invalid', $this->passkeys->assert($user, $this->device()->getAssertion($options))->reason);
        $this->assertSame('expired', $this->passkeys->assert($user, $auth->getAssertion($options))->reason);

        $options = $this->passkeys->assertionOptions($user);
        $credential = $auth->getAssertion($options);
        $this->assertTrue($this->passkeys->assert($user, $credential)->ok);
        $this->assertSame('expired', $this->passkeys->assert($user, $credential)->reason, 'a captured response cannot be replayed');
    }

    public function test_an_expired_challenge_fails(): void
    {
        [$user, $auth] = $this->enrolled();
        $options = $this->passkeys->assertionOptions($user);

        $this->travel(6)->minutes();

        $this->assertSame('expired', $this->passkeys->assert($user, $auth->getAssertion($options))->reason);
    }

    public function test_a_counter_rollback_fails_keeps_the_stored_counter_and_is_audited(): void
    {
        [$user, $auth, $passkey] = $this->enrolled();
        $this->assertTrue($this->signIn($user, $auth, null, 10)->ok);

        $result = $this->signIn($user, $auth, null, 5);

        $this->assertSame('invalid', $result->reason);
        $this->assertSame(10, $passkey->fresh()->sign_count);
        $this->assertTrue(AuditLog::where('action', 'mfa.passkey_clone_suspected')->exists());
        $this->assertTrue(AuditLog::where('action', 'mfa.passkey_failed')->exists());
    }

    public function test_an_equal_non_zero_counter_is_also_a_rollback(): void
    {
        [$user, $auth] = $this->enrolled();
        $this->assertTrue($this->signIn($user, $auth, null, 10)->ok);

        $this->assertSame('invalid', $this->signIn($user, $auth, null, 10)->reason);
    }

    public function test_authenticators_that_always_report_zero_are_accepted(): void
    {
        [$user, $auth, $passkey] = $this->enrolled();

        $this->assertTrue($this->signIn($user, $auth, null, 0)->ok);
        $this->assertTrue($this->signIn($user, $auth, null, 0)->ok);
        $this->assertSame(0, $passkey->fresh()->sign_count);
    }

    public function test_options_need_at_least_one_passkey(): void
    {
        $user = $this->user();

        try {
            $this->passkeys->assertionOptions($user);
            $this->fail('expected an exception');
        } catch (PasskeyException $e) {
            $this->assertSame('none_registered', $e->reason);
        }
    }

    public function test_options_list_only_the_users_own_credentials_and_require_verification(): void
    {
        [$a, $aAuth] = $this->enrolled();
        $this->enrolled();

        $options = $this->passkeys->assertionOptions($a);

        $this->assertSame([$aAuth->credentialId()], array_column($options['allowCredentials'], 'id'));
        $this->assertSame('required', $options['userVerification']);
        $this->assertSame('mis.crc.pshs.edu.ph', $options['rpId']);
        $this->assertSame(60000, $options['timeout']);
    }

    public function test_a_missing_user_verification_fails(): void
    {
        [$user, $auth] = $this->enrolled();

        $this->assertSame('invalid', $this->signIn($user, $auth->withUserVerification(false))->reason);
    }

    public function test_a_success_clears_the_failure_count(): void
    {
        [$user, $auth] = $this->enrolled();
        $this->signIn($user, $this->device());
        $this->assertSame(1, RateLimiter::attempts('mfa:'.$user->id));

        $this->assertTrue($this->signIn($user, $auth)->ok);

        $this->assertSame(0, RateLimiter::attempts('mfa:'.$user->id));
    }

    public function test_the_stored_public_key_is_not_in_any_audit_row(): void
    {
        [$user, $auth] = $this->enrolled();
        $this->actingAs($user);
        $this->signIn($user, $auth);
        $this->signIn($user, $this->device());

        $dump = json_encode(AuditLog::where('action', 'like', 'mfa.passkey_%')->get()->toArray());
        $this->assertStringNotContainsString('credentialPublicKey', $dump);
        $this->assertStringNotContainsString('signature', $dump);
    }
}
