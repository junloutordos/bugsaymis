<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DigitalSignatureServiceAssertPinTest extends TestCase
{
    use RefreshDatabase;

    private function user(?string $pin): User
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('signatures/test.png', 'png');

        return User::factory()->create(['signature_pin' => $pin ? Hash::make($pin) : null, 'electronic_signature' => 'signatures/test.png']);
    }

    public function test_throws_when_user_has_no_pin_set(): void
    {
        $user = $this->user(null);
        $this->expectException(ValidationException::class);
        (new DigitalSignatureService())->assertSigningPin($user, null);
    }

    public function test_throws_when_pin_set_but_none_given(): void
    {
        $user = $this->user('123456');
        $this->expectException(ValidationException::class);
        (new DigitalSignatureService())->assertSigningPin($user, null);
    }

    public function test_throws_when_pin_set_and_wrong_pin_given(): void
    {
        $user = $this->user('123456');
        $this->expectException(ValidationException::class);
        (new DigitalSignatureService())->assertSigningPin($user, '000000');
    }

    public function test_passes_when_correct_pin_given(): void
    {
        $user = $this->user('123456');
        (new DigitalSignatureService())->assertSigningPin($user, '123456');
        $this->assertTrue(true);
    }
}
