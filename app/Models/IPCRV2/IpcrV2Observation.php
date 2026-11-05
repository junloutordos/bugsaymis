<?php

namespace App\Models\IPCRV2;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** A rater's note about a ratee. Private to its author unless shared_with_ratee. */
class IpcrV2Observation extends Model
{
    protected $table = 'ipcr_v2_observations';

    protected $fillable = [
        'ipcr_v2_id', 'ipcr_v2_core_item_id', 'ipcr_v2_support_item_id', 'observed_on', 'body', 'shared_with_ratee', 'created_by',
    ];

    protected $casts = [
        'observed_on'       => 'date:Y-m-d',
        'shared_with_ratee' => 'boolean',
    ];

    public function record()
    {
        return $this->belongsTo(IpcrV2Record::class, 'ipcr_v2_id');
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The author sees their own notes; everyone else (including the ratee) sees only shared ones. */
    public function scopeVisibleTo($query, User $viewer)
    {
        return $query->where(fn ($q) => $q->where('created_by', $viewer->id)->orWhere('shared_with_ratee', true));
    }
}
