<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Accomplishment extends Model
{
    protected static function booted(): void
    {
        $reset = function (self $entry) {
            \App\Services\IPCRV2\Rating\EvidenceChange::on(
                [$entry->ipcr_v2_core_item_id, $entry->getOriginal('ipcr_v2_core_item_id')],
                [$entry->ipcr_v2_support_item_id, $entry->getOriginal('ipcr_v2_support_item_id')],
            );
        };
        static::created($reset);
        static::updated(function (self $entry) use ($reset) {
            if ($entry->wasChanged(['description', 'accomplishment_date', 'quantity', 'ipcr_v2_core_item_id', 'ipcr_v2_support_item_id'])) {
                $reset($entry);
            }
        });
        static::deleted($reset);
    }

    protected $fillable = [
        'user_id',
        'ipcr_plan_id',
        'ipcr_v2_core_item_id',
        'ipcr_v2_support_item_id',
        'committee_task_update_id',
        'accomplishment_date',
        'description',
        'quantity',
        'milestone_id',
        'pulled_at',
    ];

    protected $casts = [
        'accomplishment_date' => 'date:Y-m-d',
        'pulled_at' => 'datetime',
        'quantity' => 'decimal:2',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function ipcrPlan()
    {
        return $this->belongsTo(EmployeeIPCRPlan::class, 'ipcr_plan_id');
    }

    public function coreItem()
    {
        return $this->belongsTo(\App\Models\IPCRV2\IpcrV2CoreItem::class, 'ipcr_v2_core_item_id');
    }

    public function supportItem()
    {
        return $this->belongsTo(\App\Models\IPCRV2\IpcrV2SupportItem::class, 'ipcr_v2_support_item_id');
    }

    public function taskUpdate()
    {
        return $this->belongsTo(CommitteeTaskUpdate::class, 'committee_task_update_id');
    }

    public function milestone()
    {
        return $this->belongsTo(\App\Models\IPCRV2\IpcrV2Milestone::class, 'milestone_id');
    }

    /** The linked V2 item, whichever kind. */
    public function v2Item()
    {
        return $this->ipcr_v2_core_item_id ? $this->coreItem : $this->supportItem;
    }

    public function photos()
    {
        return $this->hasMany(AccomplishmentPhoto::class);
    }
}
