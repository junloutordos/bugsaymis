<?php

namespace App\Models\Digest;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DigestEdition extends Model
{
    protected $fillable = [
        'digest_type_id', 'period_start', 'period_end', 'label', 'status', 'editors_note',
        'sent_count', 'failed_count', 'skipped_count', 'dispatched_at',
    ];

    protected $casts = [
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'dispatched_at' => 'datetime',
    ];

    public function type(): BelongsTo
    {
        return $this->belongsTo(DigestType::class, 'digest_type_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(DigestDelivery::class, 'edition_id');
    }
}
