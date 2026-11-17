<?php

namespace Tests\Feature\Mfa;

use App\Models\AuditLog;
use App\Models\MfaPasskey;
use App\Models\User;
use App\Services\Mfa\PasskeyException;
use App\Services\Mfa\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

class PasskeyRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private PasskeyService $passkeys;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mfa.passkeys.enabled' => true, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
        $this->passkeys = app(PasskeyService::class);
    }

    private function user(bool $totp = true): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        if ($totp) {
            $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        }

        return $user->fresh();
    }

    private function device(): VirtualAuthenticator
    {
        return new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
    }

    private function register(User $user, VirtualAuthenticator $auth, string $name = 'Laptop passkey', ?string $origin = null): MfaPasskey
    {
        $options = $this->passkeys->registrationOptions($user);

        return $this->passkeys->register($user, $auth->createCredential($options, $origin), $name);
    }

    private function fails(callable $fn, ?string $reason = null): PasskeyException
    {
        try {
            $fn();
        } catch (PasskeyException $e) {
            if ($reason !== null) {
                $this->assertSame($reason, $e->reason);
            }

            return $e;
        }
        $this->fail('Expected a PasskeyException');
    }

    public function test_the_flag_is_read_from_config(): void
    {
        $this->assertTrue($this->passkeys->enabled());
        config(['mfa.passkeys.enabled' => false]);
        $this->assertFalse(app(PasskeyService::class)->enabled());
    }

    public function test_it_registers_a_passkey_and_stores_what_the_authenticator_reports(): void
    {
        $user = $this->user();
        $auth = $this->device()->withBackupFlags(true, true);

        $passkey = $this->register($user, $auth, 'My MacBook');

        $this->assertSame('My MacBook', $passkey->name);
        $this->assertSame($auth->credentialId(), $passkey->credential_id);
        $this->assertSame(0, $passkey->sign_count);
        $this->assertSame(['internal'], $passkey->transports);
        $this->assertTrue($passkey->backup_eligible);
        $this->assertTrue($passkey->backed_up);
        $this->assertSame('synced', $this->passkeys->deviceType($passkey));
        $this->assertTrue($this->passkeys->has($user));
        $this->assertJson($passkey->source);
        $this->assertArrayNotHasKey('source', $passkey->toArray());
    }

    public function test_a_device_bound_passkey_is_labelled_that_way(): void
    {
        $passkey = $this->register($this->user(), $this->device()->withBackupFlags(false, false));

        $this->assertSame('device', $this->passkeys->deviceType($passkey));
    }

    public function test_a_usb_or_nfc_key_is_a_security_key(): void
    {
        $passkey = new MfaPasskey(['transports' => ['usb'], 'backed_up' => false, 'backup_eligible' => false]);

        $this->assertSame('security_key', $this->passkeys->deviceType($passkey));
    }

    public function test_it_needs_totp_set_up_first(): void
    {
        $user = $this->user(false);

        $this->fails(fn () => $this->passkeys->registrationOptions($user), 'totp_required');
    }

    public function test_the_wrong_origin_is_rejected_and_nothing_is_saved(): void
    {
        $user = $this->user();

        $this->fails(fn () => $this->register($user, $this->device(), 'x', 'https://evil.example'), 'invalid');

        $this->assertSame(0, MfaPasskey::count());
    }

    public function test_the_wrong_relying_party_is_rejected(): void
    {
        $this->fails(fn () => $this->register($this->user(), new VirtualAuthenticator('evil.example', 'https://mis.crc.pshs.edu.ph')), 'invalid');
    }

    public function test_a_tampered_challenge_is_rejected(): void
    {
        $this->fails(fn () => $this->register($this->user(), $this->device()->tamperChallenge()), 'invalid');
    }

    public function test_a_sign_in_challenge_cannot_be_used_to_register(): void
    {
        $user = $this->user();
        $options = $this->passkeys->registrationOptions($user);
        session()->put('mfa_webauthn_challenge.type', 'assertion');

        $this->fails(fn () => $this->passkeys->register($user, $this->device()->createCredential($options), 'x'), 'expired');
    }

    public function test_the_challenge_is_single_use_even_after_a_failure(): void
    {
        $user = $this->user();
        $options = $this->passkeys->registrationOptions($user);

        $this->fails(fn () => $this->passkeys->register($user, $this->device()->tamperChallenge()->createCredential($options), 'x'), 'invalid');
        $this->fails(fn () => $this->passkeys->register($user, $this->device()->createCredential($options), 'x'), 'expired');

        $this->assertSame(0, MfaPasskey::count());
    }

    public function test_the_challenge_expires_after_five_minutes(): void
    {
        $user = $this->user();
        $options = $this->passkeys->registrationOptions($user);

        $this->travel(6)->minutes();

        $this->fails(fn () => $this->passkeys->register($user, $this->device()->createCredential($options), 'x'), 'expired');
    }

    public function test_a_challenge_issued_to_one_user_is_not_valid_for_another(): void
    {
        $a = $this->user();
        $b = $this->user();
        $options = $this->passkeys->registrationOptions($a);

        $this->fails(fn () => $this->passkeys->register($b, $this->device()->createCredential($options), 'x'), 'expired');
    }

    public function test_a_missing_user_verification_is_rejected(): void
    {
        $this->fails(fn () => $this->register($this->user(), $this->device()->withUserVerification(false)), 'invalid');
    }

    public function test_the_same_credential_cannot_be_registered_twice(): void
    {
        $user = $this->user();
        $auth = $this->device();
        $this->register($user, $auth);

        $this->fails(fn () => $this->register($user, $auth, 'again'), 'duplicate');
        $this->assertSame(1, MfaPasskey::count());
    }

    public function test_existing_credentials_are_excluded_in_new_options(): void
    {
        $user = $this->user();
        $auth = $this->device();
        $this->register($user, $auth);

        $options = $this->passkeys->registrationOptions($user);

        $this->assertSame([$auth->credentialId()], array_column($options['excludeCredentials'], 'id'));
    }

    public function test_options_ask_for_the_agreed_settings(): void
    {
        $options = $this->passkeys->registrationOptions($this->user());

        $this->assertSame('mis.crc.pshs.edu.ph', $options['rp']['id']);
        $this->assertSame('none', $options['attestation']);
        $this->assertSame('required', $options['authenticatorSelection']['userVerification']);
        $this->assertSame('preferred', $options['authenticatorSelection']['residentKey']);
        $this->assertSame(60000, $options['timeout']);
        $this->assertSame([-7, -257, -8], array_column($options['pubKeyCredParams'], 'alg'));
        $this->assertSame(32, strlen(base64_decode(strtr($options['challenge'], '-_', '+/'))));
    }

    public function test_the_user_handle_is_stable_opaque_and_per_user(): void
    {
        $a = $this->user();
        $b = $this->user();
        $first = $this->passkeys->registrationOptions($a)['user']['id'];
        $second = $this->passkeys->registrationOptions($a)['user']['id'];
        $other = $this->passkeys->registrationOptions($b)['user']['id'];

        $this->assertSame($first, $second);
        $this->assertNotSame($first, $other);
        $raw = base64_decode(strtr($first, '-_', '+/'));
        $this->assertSame(hash_hmac('sha256', "webauthn-user:{$a->id}", config('app.key'), true), $raw);
        $this->assertStringNotContainsString($a->email, $raw);
    }

    public function test_names_are_trimmed_and_length_limited(): void
    {
        $user = $this->user();

        $this->assertSame('Pixel', $this->register($user, $this->device(), '  Pixel  ')->name);
        $this->fails(fn () => $this->register($user, $this->device(), '   '), 'name');
        $this->fails(fn () => $this->register($user, $this->device(), str_repeat('a', 101)), 'name');
    }

    public function test_rename_and_remove_only_touch_the_owners_credentials(): void
    {
        $owner = $this->user();
        $other = $this->user();
        $passkey = $this->register($owner, $this->device(), 'Old name');

        $this->fails(fn () => $this->passkeys->rename($other, $passkey->id, 'Hijacked'), 'not_found');
        $this->fails(fn () => $this->passkeys->remove($other, $passkey->id), 'not_found');
        $this->assertSame('Old name', $passkey->fresh()->name);

        $this->passkeys->rename($owner, $passkey->id, '  New name ');
        $this->assertSame('New name', $passkey->fresh()->name);

        $this->passkeys->remove($owner, $passkey->id);
        $this->assertSame(0, MfaPasskey::count());
        $this->assertFalse($this->passkeys->has($owner));
    }

    public function test_audit_rows_exist_and_hold_no_key_material(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $passkey = $this->register($user, $this->device(), 'Audited');
        $this->passkeys->rename($user, $passkey->id, 'Renamed');
        $this->passkeys->remove($user, $passkey->id);

        $actions = AuditLog::where('action', 'like', 'mfa.passkey_%')->pluck('action')->all();
        $this->assertEqualsCanonicalizing(['mfa.passkey_added', 'mfa.passkey_renamed', 'mfa.passkey_removed'], $actions);

        $dump = json_encode(AuditLog::where('action', 'like', 'mfa.passkey_%')->get()->toArray());
        $this->assertStringNotContainsString('credentialPublicKey', $dump);
        $this->assertStringNotContainsString($passkey->credential_id, $dump);
        $this->assertStringNotContainsString('publicKey', $dump);
    }
}
