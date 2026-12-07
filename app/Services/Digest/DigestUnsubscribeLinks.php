<?php

namespace App\Services\Digest;

use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestType;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/** Signed links that work without signing in. The signature is the credential, so they expire. */
class DigestUnsubscribeLinks
{
    public const VALID_DAYS = 90;

    public function unsubscribeUrl(User $user, DigestType $type): string
    {
        return URL::temporarySignedRoute('digest.unsubscribe.show', now()->addDays(self::VALID_DAYS), [
            'user' => $user->id,
            'type' => $type->id,
        ]);
    }

    public function browserUrl(DigestDelivery $delivery): string
    {
        return URL::temporarySignedRoute('digest.view', now()->addDays(self::VALID_DAYS), ['delivery' => $delivery->id]);
    }
}
