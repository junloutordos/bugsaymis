<?php

namespace Tests\Feature\Signature;

use App\Models\MfaPasskey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SigningPasskeySharedPropTest extends TestCase
{
    use RefreshDatabase;

    private function page(User $u)
    {
        return $this->actingAs($u)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()])
            ->get(route('profile.signature'));
    }

    private function user(bool $toggle, bool $passkey): User
    {
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'signature_passkey_enabled' => $toggle, 'signature_pin' => '123456', 'two_factor_confirmed_at' => now()]);
        if ($passkey) {
            MfaPasskey::create(['user_id' => $u->id, 'credential_id' => 'c'.uniqid(), 'source' => '{}', 'sign_count' => 0, 'name' => 'L',
                'aaguid' => '00000000-0000-0000-0000-000000000000', 'transports' => ['internal'], 'backup_eligible' => true, 'backed_up' => false]);
        }

        return $u;
    }

    public function test_true_only_with_toggle_flag_and_a_passkey(): void
    {
        config(['mfa.passkeys.enabled' => true]);
        $this->page($this->user(true, true))->assertInertia(fn (Assert $p) => $p->where('signingPasskey', true));
        $this->page($this->user(false, true))->assertInertia(fn (Assert $p) => $p->where('signingPasskey', false));
        $this->page($this->user(true, false))->assertInertia(fn (Assert $p) => $p->where('signingPasskey', false));

        config(['mfa.passkeys.enabled' => false]);
        $this->page($this->user(true, true))->assertInertia(fn (Assert $p) => $p->where('signingPasskey', false));
    }
}
