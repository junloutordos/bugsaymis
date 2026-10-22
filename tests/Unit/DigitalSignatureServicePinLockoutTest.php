<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class DigitalSignatureServicePinLockoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_locks_out_after_five_wrong_pins_even_for_the_correct_pin(): void
    {
        $user = User::factory()->create(['signature_pin' => Hash::make('123456')]);
        $svc = new DigitalSignatureService();

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($svc->verifyPin($user, '000000'));
        }

        $this->assertFalse($svc->verifyPin($user, '123456'));
    }

    public function test_correct_pin_resets_the_failure_counter(): void
    {
        $user = User::factory()->create(['signature_pin' => Hash::make('123456')]);
        $svc = new DigitalSignatureService();

        for ($i = 0; $i < 4; $i++) {
            $svc->verifyPin($user, '000000');
        }
        $this->assertTrue($svc->verifyPin($user, '123456'));

        for ($i = 0; $i < 4; $i++) {
            $svc->verifyPin($user, '000000');
        }
        $this->assertTrue($svc->verifyPin($user, '123456'));
    }

    public function test_lockout_is_per_user(): void
    {
        $a = User::factory()->create(['signature_pin' => Hash::make('123456')]);
        $b = User::factory()->create(['signature_pin' => Hash::make('123456')]);
        $svc = new DigitalSignatureService();

        for ($i = 0; $i < 5; $i++) {
            $svc->verifyPin($a, '000000');
        }

        $this->assertTrue($svc->verifyPin($b, '123456'));
    }
}
