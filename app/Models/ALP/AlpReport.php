<?php

namespace App\Models\ALP;

use App\Models\User;
use App\Traits\HasApprovalSnapshots;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlpReport extends Model
{
    use HasApprovalSnapshots;

    protected $table = 'alp_reports';

    /** The Remark/s choices of the Accomplishment Report's activity table (SWR-2026-0082). */
    public const ACTIVITY_REMARKS = [
        'Fully Implemented', 'Partially Implemented', 'Implemented with Modifications', 'Implemented Beyond Targets',
        'Ongoing', 'Rescheduled', 'Cancelled', 'Not Implemented',
    ];

    protected $fillable = ['alp_program_cycle_id', 'alp_activity_id', 'form_no', 'report_type', 'period', 'form_code', 'version_no', 'revision_no', 'data', 'status', 'pdf_file_id', 'prepared_by', 'reviewed_by', 'submitted_at', 'approved_at'];

    protected $casts = ['data' => 'array', 'submitted_at' => 'datetime', 'approved_at' => 'datetime'];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AlpProgramCycle::class, 'alp_program_cycle_id');
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(AlpActivity::class, 'alp_activity_id');
    }

    /** The Activity Proposal (DSA-01) and Activity Report (DSA-06) belong to one activity (SWR-2026-0086/0087). */
    public function isActivityForm(): bool
    {
        return in_array($this->report_type, ['activity_proposal', 'activity_report'], true);
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
