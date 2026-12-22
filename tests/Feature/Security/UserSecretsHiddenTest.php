<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A user record is sent to the browser on many pages (the leave page sends the applicant and every approver), so
 * nothing that helps someone act as that user may be part of it. A 6-digit PIN hash can be cracked offline.
 */
class UserSecretsHiddenTest extends TestCase
{
    public function test_secrets_are_never_serialised_but_stay_usable_in_php(): void
    {
        $user = (new User)->forceFill([
            'name' => 'Ana', 'password' => 'secret-password', 'signature_pin' => '123456',
            'two_factor_secret' => 'totp', 'remember_token' => 'token',
        ]);

        $sent = $user->toArray();

        foreach (['password', 'signature_pin', 'two_factor_secret', 'remember_token'] as $secret) {
            $this->assertArrayNotHasKey($secret, $sent, $secret);
        }
        $this->assertStringNotContainsString($user->signature_pin, $user->toJson());
        $this->assertTrue(Hash::check('123456', $user->signature_pin));
    }
}
