<?php

namespace Tests\Feature\Signature;

use App\Mail\SignatureCredentialChangedMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogPresenter;
use App\Services\DigitalSignatureService;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

class SigningPasskeyEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->flag(true);
    }

    private function flag(bool $on): void
    {
        config(['mfa.passkeys.enabled' => $on, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
    }

    private function device(): VirtualAuthenticator
    {
        return new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
    }

    private function mfaUser(bool $pin = true): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        if ($pin) {
            app(DigitalSignatureService::class)->setPin($user, '123456');
        }

        return $user->fresh();
    }

    private function addPasskey(User $user, string $name = 'Laptop'): VirtualAuthenticator
    {
        $auth = $this->device();
        $svc = app(PasskeyService::class);
        $svc->register($user, $auth->createCredential($svc->registrationOptions($user)), $name);

        return $auth;
    }

    private function fresh(User $user, bool $stale = false): self
    {
        return $this->actingAs($user)->withSession([
            'mfa_verified_at' => now()->toIso8601String(),
            'mfa_fresh_at' => ($stale ? now()->subHour() : now())->toIso8601String(),
        ]);
    }

    private function tapBody(User $user, VirtualAuthenticator $auth, array $extra = []): array
    {
        $options = $this->postJson(route('profile.signature.passkey.options'))->assertOk()->json();

        return array_merge(['credential' => $auth->getAssertion($options)], $extra);
    }

    public function test_every_route_is_404_while_the_flag_is_off(): void
    {
        $u = $this->mfaUser();
        $this->flag(false);
        foreach (['options', 'verify', 'enable', 'disable'] as $r) {
            $this->fresh($u)->postJson(route("profile.signature.passkey.$r"))->assertNotFound();
        }
    }

    public function test_enable_needs_a_pin_and_a_passkey(): void
    {
        $noPin = $this->mfaUser(false);
        $auth = $this->addPasskey($noPin);
        $this->fresh($noPin);
        $this->postJson(route('profile.signature.passkey.enable'), $this->tapBody($noPin, $auth, ['current_pin' => '123456']))->assertStatus(422);

        $noKey = $this->mfaUser();
        $this->fresh($noKey)->postJson(route('profile.signature.passkey.enable'), ['credential' => ['x' => 1]])->assertStatus(409);
        $this->assertFalse((bool) $noKey->fresh()->signature_passkey_enabled);
    }

    public function test_enable_without_fresh_proof_asks_for_it(): void
    {
        $u = $this->mfaUser();
        $this->addPasskey($u);
        $this->fresh($u, stale: true)->postJson(route('profile.signature.passkey.enable'), ['credential' => ['x' => 1]])
            ->assertStatus(428)->assertJsonPath('mfa_step_up', true);
    }

    public function test_enable_with_a_good_tap_sets_the_flag_audits_and_emails_the_owner(): void
    {
        $u = $this->mfaUser();
        $auth = $this->addPasskey($u);
        $this->fresh($u);

        $this->postJson(route('profile.signature.passkey.enable'), $this->tapBody($u, $auth, ['current_pin' => '123456']))->assertOk()->assertJson(['ok' => true]);

        $this->assertTrue((bool) $u->fresh()->signature_passkey_enabled);
        $this->assertTrue(AuditLog::where('action', 'signature.passkey_enabled')->exists());
        Mail::assertSent(SignatureCredentialChangedMail::class);
    }

    public function test_enable_with_a_failed_tap_leaves_it_off(): void
    {
        $u = $this->mfaUser();
        $this->addPasskey($u);
        $this->fresh($u);

        $this->postJson(route('profile.signature.passkey.enable'), $this->tapBody($u, $this->device(), ['current_pin' => '123456']))->assertStatus(422);

        $this->assertFalse((bool) $u->fresh()->signature_passkey_enabled);
    }

    public function test_disable_clears_it_and_audits(): void
    {
        $u = $this->mfaUser();
        $this->addPasskey($u);
        $u->forceFill(['signature_passkey_enabled' => true])->save();

        $this->fresh($u)->postJson(route('profile.signature.passkey.disable'))->assertOk();

        $this->assertFalse((bool) $u->fresh()->signature_passkey_enabled);
        $this->assertTrue(AuditLog::where('action', 'signature.passkey_disabled')->exists());
    }

    public function test_verify_issues_a_grant_the_service_spends_and_caps_uses(): void
    {
        $u = $this->mfaUser();
        $auth = $this->addPasskey($u);
        $u->forceFill(['signature_passkey_enabled' => true])->save();
        $this->fresh($u);

        $this->postJson(route('profile.signature.passkey.verify'), $this->tapBody($u, $auth, ['uses' => 3]))->assertOk()->assertJson(['ok' => true]);

        $sig = app(DigitalSignatureService::class);
        $this->assertTrue($sig->verifyPin($u->fresh(), 'passkey'));
        $this->postJson(route('profile.signature.passkey.options'))->assertOk();
        $this->postJson(route('profile.signature.passkey.verify'), ['credential' => ['bad' => 1], 'uses' => 99])->assertStatus(422);
    }

    public function test_verify_with_a_bad_tap_is_422_with_a_reason(): void
    {
        $u = $this->mfaUser();
        $this->addPasskey($u);
        $this->fresh($u);

        $this->postJson(route('profile.signature.passkey.verify'), $this->tapBody($u, $this->device()))
            ->assertStatus(422)->assertJsonPath('ok', false)->assertJsonStructure(['reason', 'message']);
    }

    public function test_removing_the_last_passkey_switches_it_off_but_one_of_two_keeps_it(): void
    {
        $u = $this->mfaUser();
        $this->addPasskey($u, 'A');
        $this->addPasskey($u, 'B');
        $u->forceFill(['signature_passkey_enabled' => true])->save();
        $ids = $u->passkeys()->pluck('id');

        $this->fresh($u)->deleteJson(route('mfa.passkeys.destroy', $ids[0]))->assertOk();
        $this->assertTrue((bool) $u->fresh()->signature_passkey_enabled);

        $this->deleteJson(route('mfa.passkeys.destroy', $ids[1]))->assertOk();
        $this->assertFalse((bool) $u->fresh()->signature_passkey_enabled);
        $this->assertTrue(AuditLog::where('action', 'signature.passkey_disabled')->exists());
    }

    public function test_the_signature_page_reports_the_passkey_state(): void
    {
        $u = $this->mfaUser();
        $this->addPasskey($u);
        $u->forceFill(['signature_passkey_enabled' => true])->save();

        $this->fresh($u)->get(route('profile.signature'))->assertInertia(fn (Assert $p) => $p
            ->where('passkey.available', true)->where('passkey.enabled', true)->where('passkey.hasPasskey', true));

        $this->flag(false);
        $this->get(route('profile.signature'))->assertInertia(fn (Assert $p) => $p->where('passkey.available', false)->where('passkey.enabled', false));
    }

    public function test_both_new_actions_have_plain_language_phrases(): void
    {
        foreach (['signature.passkey_enabled', 'signature.passkey_disabled'] as $code) {
            $this->assertArrayHasKey($code, AuditLogPresenter::PHRASES);
        }
    }

    public function test_enable_needs_the_current_pin(): void
    {
        $u = $this->mfaUser();
        $auth = $this->addPasskey($u);
        $this->fresh($u);

        $this->postJson(route('profile.signature.passkey.enable'), $this->tapBody($u, $auth))->assertStatus(422)->assertJsonValidationErrors('current_pin');
        $this->assertFalse((bool) $u->fresh()->signature_passkey_enabled);

        $this->postJson(route('profile.signature.passkey.enable'), $this->tapBody($u, $auth, ['current_pin' => '000000']))->assertStatus(422)->assertJsonValidationErrors('current_pin');
        $this->assertFalse((bool) $u->fresh()->signature_passkey_enabled);
    }

    public function test_preflight_checks_proof_and_prerequisites_without_a_tap(): void
    {
        $u = $this->mfaUser();
        $this->addPasskey($u);

        $this->fresh($u, stale: true)->postJson(route('profile.signature.passkey.enable'), ['preflight' => true])->assertStatus(428);
        $this->fresh($u)->postJson(route('profile.signature.passkey.enable'), ['preflight' => true])->assertOk()->assertJson(['ok' => true, 'preflight' => true]);
        $this->assertFalse((bool) $u->fresh()->signature_passkey_enabled, 'a preflight never turns it on');
    }

    public function test_a_signature_admin_reset_and_an_mfa_reset_switch_it_off(): void
    {
        $u = $this->mfaUser();
        $this->addPasskey($u);
        $u->forceFill(['signature_passkey_enabled' => true])->save();
        $admin = User::factory()->create();

        app(\App\Services\SignatureCredentialService::class)->adminReset($u->fresh(), $admin);
        $this->assertFalse((bool) $u->fresh()->signature_passkey_enabled);

        $u->forceFill(['signature_passkey_enabled' => true])->save();
        app(\App\Services\Mfa\MfaResetService::class)->reset($u->fresh(), 'test', $admin);
        $this->assertFalse((bool) $u->fresh()->signature_passkey_enabled);
    }
}
