<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\DigitalSignatureService;

/**
 * For workflow tests that are not about the signature-image rule: every signer is treated as having a saved
 * signature image. The rule itself is covered, with the real service, by Signature\SignatureImageRequiredTest.
 */
trait AssumesSignatureImage
{
    protected function setUpAssumesSignatureImage(): void
    {
        $this->app->bind(DigitalSignatureService::class, fn () => new class extends DigitalSignatureService
        {
            public function hasSignatureImage(User $user): bool
            {
                return true;
            }
        });
    }
}
