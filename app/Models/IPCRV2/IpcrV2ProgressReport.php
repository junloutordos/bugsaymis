<?php

namespace App\Models\IPCRV2;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** One ratee-submitted progress report for a cycle (a month or quarter) of an IPCR V2 record. */
class IpcrV2ProgressReport extends Model
{
    public const STATUS_SUBMITTED    = 'submitted';
    public const STATUS_REVIEWED     = 'reviewed';
    public const STATUS_NEEDS_ACTION = 'needs_action';

    protected $table = 'ipcr_v2_progress_reports';

    protected $fillable = [
        'ipcr_v2_id', 'cycle_key', 'cycle_start', 'cycle_end', 'narrative', 'snapshot', 'status',
        'submitted_at', 'submitted_by', 'reviewed_at', 'reviewed_by_id', 'reviewer_comment',
    ];

    protected $casts = [
        'cycle_start'  => 'date:Y-m-d',
        'cycle_end'    => 'date:Y-m-d',
        'snapshot'     => 'array',
        'submitted_at' => 'datetime',
        'reviewed_at'  => 'datetime',
    ];

    public function record()
    {
        return $this->belongsTo(IpcrV2Record::class, 'ipcr_v2_id');
    }

    public function reviews()
    {
        return $this->hasMany(IpcrV2ProgressReview::class, 'progress_report_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }
}
