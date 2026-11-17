<?php

namespace Tests\Feature\Mfa;

use App\Models\MfaPasskey;
use App\Models\MfaTrustedDevice;
use App\Models\User;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

class PasskeyEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->flag(true);
    }

    private function flag(bool $on): void
    {
        config(['mfa.passkeys.enabled' => $on, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
    }

    private function user(bool $totp = true, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
        if ($totp) {
            $mfa = app(MfaService::class);
            $setup = $mfa->beginEnrollment($user);
            $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        }

        return $user->fresh();
    }

    private function device(): VirtualAuthenticator
    {
        return new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
    }

    private function withPasskey(User $user, ?VirtualAuthenticator $auth = null, string $name = 'Laptop'): array
    {
        $auth ??= $this->device();
        $service = app(PasskeyService::class);
        $passkey = $service->register($user, $auth->createCredential($service->registrationOptions($user)), $name);

        return [$auth, $passkey];
    }

    private function fresh(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
    }

    private function stale(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->subHour()->toIso8601String(), 'mfa_fresh_at' => now()->subMinutes(30)->toIso8601String()]);
    }

    private function unverified(User $user): self
    {
        return $this->actingAs($user);
    }

    private function totp(User $user): string
    {
        $g = new Google2FA();

        return $g->oathTotp($user->two_factor_secret, $g->getTimestamp() + 1);
    }

    public function test_every_passkey_route_is_a_404_while_the_flag_is_off(): void
    {
        $this->flag(false);
        $user = $this->user();
        $this->fresh($user);

        foreach ([
            ['post', route('mfa.passkeys.options')], ['post', route('mfa.passkeys.store')],
            ['patch', route('mfa.passkeys.update', 1)], ['delete', route('mfa.passkeys.destroy', 1)],
            ['post', route('mfa.challenge.passkey.options')], ['post', route('mfa.challenge.passkey.verify')],
            ['post', route('mfa.step-up.passkey.options')], ['post', route('mfa.step-up.passkey.verify')],
        ] as [$method, $url]) {
            $this->{$method.'Json'}($url)->assertNotFound();
        }
    }

    public function test_registering_through_the_endpoints_works_with_a_fresh_session(): void
    {
        $user = $this->user();
        $auth = $this->device();
        $this->fresh($user);

        $options = $this->postJson(route('mfa.passkeys.options'))->assertOk()->json();
        $response = $this->postJson(route('mfa.passkeys.store'), ['credential' => $auth->createCredential($options), 'name' => 'My laptop'])
            ->assertOk()
            ->assertJsonPath('passkey.name', 'My laptop')
            ->assertJsonPath('passkey.device_type', 'device')
            ->assertJsonMissingPath('passkey.source');

        $this->assertStringNotContainsString('credential_id', $response->getContent());
        $this->assertSame(1, $user->passkeys()->count());
    }

    public function test_registering_needs_a_fresh_code_first(): void
    {
        $user = $this->user();
        $this->stale($user)->postJson(route('mfa.passkeys.options'))->assertStatus(428)->assertJson(['mfa_step_up' => true]);

        $this->postJson(route('mfa.step-up.verify'), ['code' => $this->totp($user)])->assertOk();

        $this->postJson(route('mfa.passkeys.options'))->assertOk();
    }

    public function test_registering_needs_totp_set_up_first(): void
    {
        $user = $this->user(false);

        $this->actingAs($user)->postJson(route('mfa.passkeys.options'))->assertStatus(409)->assertJsonStructure(['message']);
    }

    public function test_a_bad_attestation_is_422_and_saves_nothing(): void
    {
        $user = $this->user();
        $this->fresh($user);
        $options = $this->postJson(route('mfa.passkeys.options'))->json();

        $this->postJson(route('mfa.passkeys.store'), ['credential' => $this->device()->tamperChallenge()->createCredential($options), 'name' => 'x'])
            ->assertStatus(422)->assertJsonStructure(['message']);

        $this->assertSame(0, MfaPasskey::count());
    }

    public function test_a_duplicate_is_409(): void
    {
        $user = $this->user();
        [$auth] = $this->withPasskey($user);
        $this->fresh($user);
        $options = $this->postJson(route('mfa.passkeys.options'))->json();

        $this->postJson(route('mfa.passkeys.store'), ['credential' => $auth->createCredential($options), 'name' => 'again'])->assertStatus(409);
    }

    public function test_management_needs_a_verified_session(): void
    {
        $user = $this->user();

        $this->unverified($user)->postJson(route('mfa.passkeys.options'))->assertStatus(401)->assertJson(['mfa_required' => true]);
    }

    public function test_rename_and_remove_work_for_the_owner_and_need_a_fresh_code(): void
    {
        $user = $this->user();
        [, $passkey] = $this->withPasskey($user);

        $this->stale($user)->deleteJson(route('mfa.passkeys.destroy', $passkey->id))->assertStatus(428);
        $this->assertSame(1, MfaPasskey::count());

        $this->fresh($user)->patchJson(route('mfa.passkeys.update', $passkey->id), ['name' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $passkey->fresh()->name);

        $this->deleteJson(route('mfa.passkeys.destroy', $passkey->id))->assertOk();
        $this->assertSame(0, MfaPasskey::count());
    }

    public function test_nobody_can_touch_someone_elses_passkey(): void
    {
        $owner = $this->user();
        [, $passkey] = $this->withPasskey($owner);
        $intruder = $this->user();

        $this->fresh($intruder)->patchJson(route('mfa.passkeys.update', $passkey->id), ['name' => 'Hijacked'])->assertNotFound();
        $this->deleteJson(route('mfa.passkeys.destroy', $passkey->id))->assertNotFound();
        $this->assertSame('Laptop', $passkey->fresh()->name);
    }

    public function test_sign_in_options_list_only_the_users_own_credentials(): void
    {
        $user = $this->user();
        [$auth] = $this->withPasskey($user);
        $this->withPasskey($this->user());

        $options = $this->unverified($user)->postJson(route('mfa.challenge.passkey.options'))->assertOk()->json();

        $this->assertSame([$auth->credentialId()], array_column($options['allowCredentials'], 'id'));
    }

    public function test_sign_in_options_without_a_passkey_is_409(): void
    {
        $this->unverified($this->user())->postJson(route('mfa.challenge.passkey.options'))->assertStatus(409);
    }

    public function test_signing_in_with_a_passkey_verifies_the_session_and_returns_to_the_intended_page(): void
    {
        $user = $this->user();
        [$auth] = $this->withPasskey($user);
        $this->unverified($user)->withSession(['url.intended' => url('/somewhere')]);

        $options = $this->postJson(route('mfa.challenge.passkey.options'))->json();
        $this->postJson(route('mfa.challenge.passkey.verify'), ['credential' => $auth->getAssertion($options)])
            ->assertOk()->assertJson(['ok' => true, 'redirect' => route('mfa.trust')]);

        $this->postJson(route('mfa.trust.skip'))->assertOk()->assertJson(['redirect' => url('/somewhere')]);
        $this->assertNotNull(session('mfa_verified_at'));
        $this->assertNotNull(session('mfa_fresh_at'));
    }

    public function test_a_passkey_sign_in_leads_to_the_trust_screen_and_trusting_sets_the_cookie(): void
    {
        $user = $this->user();
        [$auth] = $this->withPasskey($user);
        $this->unverified($user);

        $options = $this->postJson(route('mfa.challenge.passkey.options'))->json();
        $this->postJson(route('mfa.challenge.passkey.verify'), ['credential' => $auth->getAssertion($options)])
            ->assertOk()->assertJson(['redirect' => route('mfa.trust')])->assertCookieMissing('atlas_mfa_td');

        $this->postJson(route('mfa.trust.store'))->assertOk()->assertCookie('atlas_mfa_td');
        $this->assertSame(1, MfaTrustedDevice::where('user_id', $user->id)->count());
    }

    public function test_another_persons_passkey_is_422_and_leaves_the_session_unverified(): void
    {
        $a = $this->user();
        $this->withPasskey($a);
        [$bAuth] = $this->withPasskey($this->user());
        $this->unverified($a);

        $options = $this->postJson(route('mfa.challenge.passkey.options'))->json();
        $this->postJson(route('mfa.challenge.passkey.verify'), ['credential' => $bAuth->getAssertion($options)])
            ->assertStatus(422)->assertJsonPath('reason', 'invalid')->assertJsonStructure(['message']);

        $this->assertNull(session('mfa_verified_at'));
    }

    public function test_an_expired_request_says_so(): void
    {
        $user = $this->user();
        [$auth] = $this->withPasskey($user);
        $this->unverified($user);
        $options = $this->postJson(route('mfa.challenge.passkey.options'))->json();

        $this->travel(6)->minutes();

        $this->postJson(route('mfa.challenge.passkey.verify'), ['credential' => $auth->getAssertion($options)])
            ->assertStatus(422)->assertJsonPath('reason', 'expired');
    }

    public function test_a_locked_user_gets_429_with_retry_after(): void
    {
        $user = $this->user();
        [$auth] = $this->withPasskey($user);
        $this->unverified($user);

        for ($i = 0; $i < 5; $i++) {
            $options = $this->postJson(route('mfa.challenge.passkey.options'))->json();
            $this->postJson(route('mfa.challenge.passkey.verify'), ['credential' => $this->device()->getAssertion($options)])->assertStatus(422);
        }

        $options = $this->postJson(route('mfa.challenge.passkey.options'))->json();
        $this->postJson(route('mfa.challenge.passkey.verify'), ['credential' => $auth->getAssertion($options)])
            ->assertStatus(429)->assertJsonPath('reason', 'locked')->assertJsonStructure(['retry_after']);
    }

    public function test_a_deactivated_account_cannot_finish_and_is_signed_out(): void
    {
        $user = $this->user(true, ['status' => 'inactive']);
        [$auth] = $this->withPasskey($user);
        $this->unverified($user);
        $options = $this->postJson(route('mfa.challenge.passkey.options'))->json();

        $this->postJson(route('mfa.challenge.passkey.verify'), ['credential' => $auth->getAssertion($options)])->assertStatus(403);

        $this->assertGuest();
    }

    public function test_a_passkey_can_be_used_for_step_up(): void
    {
        $user = $this->user();
        [$auth] = $this->withPasskey($user);
        $this->stale($user);

        $options = $this->postJson(route('mfa.step-up.passkey.options'))->assertOk()->json();
        $this->postJson(route('mfa.step-up.passkey.verify'), ['credential' => $auth->getAssertion($options)])->assertOk()->assertJson(['ok' => true]);

        $this->postJson(route('mfa.passkeys.options'))->assertOk();
    }

    public function test_an_unverified_session_cannot_use_step_up_to_skip_the_challenge(): void
    {
        $user = $this->user();
        $this->withPasskey($user);

        $this->unverified($user)->postJson(route('mfa.step-up.passkey.options'))->assertStatus(401)->assertJson(['mfa_required' => true]);
    }
}
