<?php

namespace Tests\Feature\Signature;

use App\Models\MfaPasskey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SigningPasskeySchemaTest extends TestCase
{
    use RefreshDatabase;

    private function addPasskey(User $user): void
    {
        MfaPasskey::create([
            'user_id' => $user->id, 'credential_id' => 'cred-'.uniqid(), 'source' => '{}', 'sign_count' => 0,
            'name' => 'Laptop', 'aaguid' => '00000000-0000-0000-0000-000000000000', 'transports' => ['internal'],
            'backup_eligible' => true, 'backed_up' => false,
        ]);
    }

    public function test_flag_defaults_false_and_helper_requires_flag_and_passkey(): void
    {
        config(['mfa.passkeys.enabled' => true]);
        $user = User::factory()->create(['signature_pin' => '123456', 'two_factor_confirmed_at' => now()]);
        $this->assertFalse((bool) $user->fresh()->signature_passkey_enabled);
        $this->assertFalse($user->fresh()->usesSigningPasskey());

        $user->forceFill(['signature_passkey_enabled' => true])->save();
        $this->assertFalse($user->fresh()->usesSigningPasskey(), 'no passkey registered');

        $this->addPasskey($user);
        $this->assertTrue($user->fresh()->usesSigningPasskey());

        config(['mfa.passkeys.enabled' => false]);
        $this->assertFalse($user->fresh()->usesSigningPasskey(), 'passkeys flag off');

        config(['mfa.passkeys.enabled' => true]);
        $user->forceFill(['signature_pin' => null])->save();
        $this->assertFalse($user->fresh()->usesSigningPasskey(), 'no PIN');
    }
}
