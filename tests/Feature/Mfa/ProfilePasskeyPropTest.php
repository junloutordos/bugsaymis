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

class ProfilePasskeyPropTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mfa.passkeys.enabled' => true, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
    }

    private function enrolled(): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        return $user->fresh();
    }

    private function addPasskey(User $user, string $name): void
    {
        $service = app(PasskeyService::class);
        $auth = new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
        $service->register($user, $auth->createCredential($service->registrationOptions($user)), $name);
    }

    private function verified(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
    }

    public function test_the_profile_has_no_passkey_data_while_the_flag_is_off(): void
    {
        config(['mfa.passkeys.enabled' => false]);
        $user = $this->enrolled();

        $this->verified($user)->get(route('profile.edit'))
            ->assertInertia(fn (Assert $p) => $p->where('mfa.enabled', true)->missing('mfa.passkeys'));
    }

    public function test_with_the_flag_on_the_profile_lists_only_the_users_own_passkeys(): void
    {
        $user = $this->enrolled();
        $this->addPasskey($user, 'My MacBook');
        $this->addPasskey($user, 'Work phone');
        $this->addPasskey($this->enrolled(), 'Someone else');

        $response = $this->verified($user)->get(route('profile.edit'));

        $response->assertInertia(fn (Assert $p) => $p
            ->has('mfa.passkeys.items', 2)
            ->where('mfa.passkeys.items.0.name', 'My MacBook')
            ->where('mfa.passkeys.items.0.device_type', 'device')
            ->has('mfa.passkeys.items.0.id')
            ->has('mfa.passkeys.items.0.created_at'));

        $json = json_encode($response->viewData('page')['props']);
        foreach (['Someone else', 'credential_id', 'credentialPublicKey', '"source"'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_someone_without_totp_gets_no_passkey_section(): void
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn (Assert $p) => $p->where('mfa.enabled', false)->missing('mfa.passkeys'));
    }

    public function test_the_setup_wizard_learns_whether_passkeys_are_on(): void
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);

        $this->actingAs($user)->get(route('mfa.setup'))->assertInertia(fn (Assert $p) => $p->where('passkeysEnabled', true));

        config(['mfa.passkeys.enabled' => false]);
        $this->actingAs($user)->get(route('mfa.setup'))->assertInertia(fn (Assert $p) => $p->where('passkeysEnabled', false));
    }
}
