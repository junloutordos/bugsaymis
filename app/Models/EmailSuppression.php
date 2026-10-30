<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Addresses SES told us are undeliverable (permanent bounce) or that
 * complained. SkipSuppressedRecipients drops them before every send so the
 * SES account's bounce/complaint rates stay healthy.
 */
class EmailSuppression extends Model
{
    protected $fillable = ['email', 'reason', 'detail', 'suppressed_at'];

    protected $casts = ['suppressed_at' => 'datetime'];

    public static function suppress(string $email, string $reason, ?string $detail = null): void
    {
        static::updateOrCreate(
            ['email' => mb_strtolower(trim($email))],
            ['reason' => $reason, 'detail' => $detail, 'suppressed_at' => now()],
        );
    }
}
