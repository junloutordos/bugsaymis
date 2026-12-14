<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $table = 'rc_items';

    protected $guarded = ['id'];

    protected $casts = [
        'due_date' => 'date:Y-m-d', 'ready_at' => 'datetime', 'paused_at' => 'datetime', 'disapproved_at' => 'datetime',
        'fee' => 'decimal:2', 'pages' => 'integer', 'processing_days' => 'integer',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(RecordRequest::class, 'request_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ItemStep::class)->orderBy('position');
    }

    public function currentStep(): ?ItemStep
    {
        return $this->steps->firstWhere('status', 'current');
    }

    public function total(): float
    {
        return (float) $this->fee * ($this->fee_unit === 'per_page' ? $this->pages : 1);
    }
}
