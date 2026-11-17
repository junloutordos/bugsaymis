<?php

namespace Tests\Feature\Mfa;

use App\Models\User;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

class ChallengePasskeyPropTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mfa.passkeys.enabled' => true, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
    }

    private function enrolled(bool $withPasskey): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        $user = $user->fresh();

        if ($withPasskey) {
            $service = app(PasskeyService::class);
            $auth = new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
            $service->register($user, $auth->createCredential($service->registrationOptions($user)), 'Laptop');
        }

        return $user;
    }

    public function test_the_challenge_page_offers_a_passkey_only_when_enabled_and_registered(): void
    {
        $with = $this->enrolled(true);
        $without = $this->enrolled(false);

        $this->actingAs($with)->get(route('mfa.challenge'))
            ->assertInertia(fn (Assert $p) => $p->component('Auth/MfaChallenge')->where('passkeys.enabled', true)->where('passkeys.has', true));

        $this->actingAs($without)->get(route('mfa.challenge'))
            ->assertInertia(fn (Assert $p) => $p->where('passkeys.enabled', true)->where('passkeys.has', false));

        config(['mfa.passkeys.enabled' => false]);
        $this->actingAs($with)->get(route('mfa.challenge'))
            ->assertInertia(fn (Assert $p) => $p->where('passkeys.enabled', false)->where('passkeys.has', false));
    }

    public function test_the_step_up_page_gets_the_same_prop(): void
    {
        $with = $this->enrolled(true);

        $this->actingAs($with)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->subHour()->toIso8601String()])
            ->get(route('mfa.step-up'))
            ->assertInertia(fn (Assert $p) => $p->where('stepUp', true)->where('passkeys.has', true));
    }

    public function test_the_shared_status_tells_the_step_up_modal_whether_a_passkey_can_be_used(): void
    {
        $with = $this->enrolled(true);
        $without = $this->enrolled(false);

        $this->actingAs($with)->withSession(['mfa_verified_at' => now()->toIso8601String()])->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('mfaStatus.passkey', true));
        $this->actingAs($without)->withSession(['mfa_verified_at' => now()->toIso8601String()])->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('mfaStatus.passkey', false));

        config(['mfa.passkeys.enabled' => false]);
        $this->actingAs($with)->withSession(['mfa_verified_at' => now()->toIso8601String()])->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('mfaStatus.passkey', false));
    }

    public function test_the_setup_guide_only_mentions_passkeys_when_they_are_on(): void
    {
        $user = $this->enrolled(false);

        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String()])->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('passkeysEnabled', true));

        config(['mfa.passkeys.enabled' => false]);
        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String()])->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('passkeysEnabled', false));
    }
}
