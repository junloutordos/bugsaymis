<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

class ItemStep extends Model
{
    protected $table = 'rc_item_steps';

    protected $guarded = ['id'];

    protected $casts = ['notified_at' => 'datetime', 'completed_at' => 'datetime'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
