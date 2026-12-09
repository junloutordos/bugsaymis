<?php

namespace Tests\Support;

use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\DigitalSignatureService;

/**
 * For workflow tests that are not about the PIN gate: a signer given no PIN is treated as having confirmed one, and
 * direct sign() calls count as confirmed. A signer who HAS a PIN is still checked for real. The gate itself is
 * covered, with the real service, by tests/Feature/Signature/PinRequiredTest.
 */
trait AssumesSignerPin
{
    protected function setUpAssumesSignerPin(): void
    {
        $this->app->bind(DigitalSignatureService::class, fn () => new class extends DigitalSignatureService
        {
            public function verifyPin(User $user, string $pin): bool
            {
                return empty($user->signature_pin) ? $this->markVerified($user) : parent::verifyPin($user, $pin);
            }

            public function hasSignatureImage(User $user): bool
            {
                return true;
            }

            public function assertSigningPin(User $user, ?string $pin): void
            {
                empty($user->signature_pin) ? $this->markVerified($user) : parent::assertSigningPin($user, $pin);
            }

            public function sign(User $signer, string $signableType, int $signableId, string $documentTitle, string $contentToHash, array $metadata = []): DigitalSignature
            {
                $this->markVerified($signer);

                return parent::sign($signer, $signableType, $signableId, $documentTitle, $contentToHash, $metadata);
            }
        });
    }
}
