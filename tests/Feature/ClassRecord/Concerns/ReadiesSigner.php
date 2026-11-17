<?php

namespace Tests\Feature\ClassRecord\Concerns;

use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Facades\Storage;

trait ReadiesSigner
{
    /** A signature PIN plus a signature image on (fake) S3 — what Character Rating signing requires. Returns the PIN. */
    protected function readyToSign(User $user, string $pin = '123456'): string
    {
        Storage::fake('s3');
        $path = 'signatures/'.$user->id.'.png';
        Storage::disk('s3')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        app(DigitalSignatureService::class)->setPin($user, $pin);
        $user->forceFill(['electronic_signature' => $path])->save();

        return $pin;
    }
}
