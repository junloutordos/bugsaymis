<?php

namespace App\Models\IPCRV2;

use App\Models\Accomplishment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A planned, dated deliverable of one IPCR V2 core or support item. Status "overdue" is computed, not stored. */
class IpcrV2Milestone extends Model
{
    public const STATUSES = ['not_started', 'in_progress', 'done', 'blocked'];

    protected $table = 'ipcr_v2_milestones';

    protected $fillable = [
        'ipcr_v2_core_item_id', 'ipcr_v2_support_item_id', 'title', 'due_date', 'quantity',
        'status', 'completed_at', 'sort_order', 'created_by',
    ];

    protected $casts = [
        'due_date'     => 'date:Y-m-d',
        'quantity'     => 'decimal:2',
        'completed_at' => 'datetime',
    ];

    protected $appends = ['is_overdue'];

    public function coreItem(): BelongsTo
    {
        return $this->belongsTo(IpcrV2CoreItem::class, 'ipcr_v2_core_item_id');
    }

    public function supportItem(): BelongsTo
    {
        return $this->belongsTo(IpcrV2SupportItem::class, 'ipcr_v2_support_item_id');
    }

    public function accomplishments(): HasMany
    {
        return $this->hasMany(Accomplishment::class, 'milestone_id');
    }

    /** The owning item, whichever kind. */
    public function item(): IpcrV2CoreItem|IpcrV2SupportItem|null
    {
        return $this->ipcr_v2_core_item_id ? $this->coreItem : $this->supportItem;
    }

    public function getIsOverdueAttribute(): bool
    {
        return $this->status !== 'done' && $this->due_date !== null && $this->due_date->lt(today());
    }
}
