<?php

namespace App\Models\Digest;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DigestDelivery extends Model
{
    protected $fillable = ['edition_id', 'user_id', 'status', 'skip_reason', 'error', 'blocks_rendered', 'sent_at'];

    protected $casts = [
        'blocks_rendered' => 'array',
        'sent_at' => 'datetime',
    ];

    public function edition(): BelongsTo
    {
        return $this->belongsTo(DigestEdition::class, 'edition_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
