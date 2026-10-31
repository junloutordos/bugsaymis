<?php

namespace App\Models\SubmissionRating;

use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Links a submission to the IPCR V2 core/support item it is evidence for. */
class SubmissionRatingIpcrTag extends Model
{
    public const CORE = 'core';
    public const SUPPORT = 'support';

    protected $table = 'submission_rating_ipcr_tags';

    protected $guarded = [];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(SubmissionRatingEntry::class, 'entry_id');
    }

    public function ipcr(): BelongsTo
    {
        return $this->belongsTo(IpcrV2Record::class, 'ipcr_v2_id');
    }

    public function taggedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tagged_by_id');
    }

    /** The core or support row this tag points at. */
    public function item(): ?Model
    {
        return $this->item_type === self::CORE
            ? IpcrV2CoreItem::find($this->item_id)
            : IpcrV2SupportItem::find($this->item_id);
    }
}
