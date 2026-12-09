<?php

namespace Tests\Feature\Signature;

use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** A signer with a PIN but no saved signature image must not file or approve anything. */
class SignatureImageRequiredTest extends TestCase
{
    use RefreshDatabase;

    private function signer(?string $imageKey): User
    {
        Storage::fake('s3');
        $u = User::factory()->create();
        $u->forceFill(['signature_pin' => Hash::make('123456'), 'electronic_signature' => $imageKey])->save();
        if ($imageKey && $imageKey !== 'signatures/missing.png') {
            Storage::disk('s3')->put($imageKey, 'png');
        }

        return $u->fresh();
    }

    private function assertNeedsImage(User $u, ?string $pin): void
    {
        try {
            app(DigitalSignatureService::class)->assertSigningPin($u, $pin);
            $this->fail('Expected the signing to be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('signature image', $e->errors()['pin'][0]);
        }
    }

    public function test_correct_pin_without_an_image_is_refused(): void
    {
        $this->assertNeedsImage($this->signer(null), '123456');
    }

    public function test_legacy_zero_and_empty_values_count_as_no_image(): void
    {
        $this->assertNeedsImage($this->signer('0'), '123456');
        $this->assertNeedsImage($this->signer(''), '123456');
    }

    public function test_a_key_whose_file_is_gone_counts_as_no_image(): void
    {
        $this->assertNeedsImage($this->signer('signatures/missing.png'), '123456');
    }

    public function test_passkey_cannot_skip_the_image_rule(): void
    {
        $this->assertNeedsImage($this->signer(null), DigitalSignatureService::PASSKEY_SENTINEL);
    }

    public function test_with_an_image_and_the_right_pin_signing_is_allowed(): void
    {
        $u = $this->signer('signatures/user_1.png');
        app(DigitalSignatureService::class)->assertSigningPin($u, '123456');
        $this->assertTrue(app(DigitalSignatureService::class)->hasSignatureImage($u));
    }
}
