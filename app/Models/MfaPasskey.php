<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A passkey (WebAuthn credential) a person registered as a second factor. */
class MfaPasskey extends Model
{
    protected $fillable = [
        'user_id', 'credential_id', 'source', 'sign_count', 'name', 'aaguid',
        'transports', 'backup_eligible', 'backed_up', 'last_used_at',
    ];

    /** The stored credential record holds the public key and must never reach a page or API response. */
    protected $hidden = ['source'];

    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'transports' => 'array',
            'backup_eligible' => 'boolean',
            'backed_up' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
