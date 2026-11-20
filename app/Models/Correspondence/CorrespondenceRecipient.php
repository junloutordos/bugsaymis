<?php

namespace App\Models\Correspondence;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CorrespondenceRecipient extends Model
{
    protected $table = 'correspondence_recipients';

    public const MAX_FAILED_ATTEMPTS = 5;
    public const LINK_LIFETIME_DAYS  = 30;

    protected $fillable = [
        'correspondence_id', 'relationship', 'email', 'email_source',
        'token_hash', 'expires_at', 'revoked_at', 'locked_at', 'failed_attempts',
        'email_status', 'emailed_at', 'email_error',
        'first_accessed_at', 'last_accessed_at', 'access_count', 'acknowledged_at',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at'        => 'datetime',
        'revoked_at'        => 'datetime',
        'locked_at'         => 'datetime',
        'emailed_at'        => 'datetime',
        'first_accessed_at' => 'datetime',
        'last_accessed_at'  => 'datetime',
        'acknowledged_at'   => 'datetime',
    ];

    public function correspondence(): BelongsTo
    {
        return $this->belongsTo(Correspondence::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function newToken(): string
    {
        return Str::random(48);
    }

    public static function findByToken(?string $token): ?self
    {
        if (! is_string($token) || strlen($token) !== 48) {
            return null;
        }

        return static::where('token_hash', static::hashToken($token))->first();
    }

    /** A link only works while released, not revoked, not locked and not expired. */
    public function isUsable(): bool
    {
        return $this->token_hash !== null
            && $this->revoked_at === null
            && $this->locked_at === null
            && $this->expires_at !== null
            && $this->expires_at->isFuture()
            && $this->correspondence?->status === 'released';
    }

    /** a***@gmail.com style mask for logs and screens after release. */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 2) . str_repeat('*', max(1, mb_strlen($local) - 2)) . '@' . $domain;
    }
}
