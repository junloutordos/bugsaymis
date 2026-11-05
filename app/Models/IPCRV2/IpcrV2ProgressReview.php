<?php

namespace App\Models\IPCRV2;

use Illuminate\Database\Eloquent\Model;

/** The rater's flag and comment on one item within one progress report. */
class IpcrV2ProgressReview extends Model
{
    public const FLAGS = ['on_track', 'at_risk', 'behind'];

    protected $table = 'ipcr_v2_progress_reviews';

    protected $fillable = ['progress_report_id', 'ipcr_v2_core_item_id', 'ipcr_v2_support_item_id', 'flag', 'comment', 'reviewed_by_id'];

    public function report()
    {
        return $this->belongsTo(IpcrV2ProgressReport::class, 'progress_report_id');
    }
}
