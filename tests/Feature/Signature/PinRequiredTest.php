<?php

namespace Tests\Feature\Signature;

use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PinRequiredTest extends TestCase
{
    use RefreshDatabase;

    private function signer(?string $pin = '123456'): User
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('signatures/test.png', 'png');
        $u = User::factory()->create();
        $u->forceFill(['signature_pin' => $pin ? Hash::make($pin) : null, 'electronic_signature' => 'signatures/test.png'])->save();

        return $u;
    }

    private function sign(User $u, array $metadata = []): void
    {
        app(DigitalSignatureService::class)->sign($u, 'App\\Models\\GatePass', 1, 'GP', 'x', $metadata);
    }

    private function assertRefused(\Closure $work): void
    {
        try {
            $work();
            $this->fail('Expected the signing to be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_a_signer_without_a_pin_is_told_to_set_one(): void
    {
        $u = $this->signer(null);
        $this->assertRefused(fn () => app(DigitalSignatureService::class)->assertSigningPin($u, null));
    }

    public function test_no_signature_is_made_without_a_pin_check(): void
    {
        $u = $this->signer();
        $this->actingAs($u);
        $this->assertRefused(fn () => $this->sign($u));
    }

    public function test_one_persons_pin_check_does_not_cover_another_signer(): void
    {
        $other = $this->signer();
        app(DigitalSignatureService::class)->assertSigningPin($this->signer(), '123456');
        $this->assertRefused(fn () => $this->sign($other));
    }

    public function test_a_checked_pin_allows_signing(): void
    {
        $u = $this->signer();
        app(DigitalSignatureService::class)->assertSigningPin($u, '123456');
        $this->sign($u);
        $this->assertSame(1, DigitalSignature::count());
    }

    public function test_a_system_auto_approval_still_signs(): void
    {
        $this->sign($this->signer(null), ['auto_approved' => true]);
        $this->assertSame(1, DigitalSignature::count());
    }
}
