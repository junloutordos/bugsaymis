<?php

namespace App\Models\Planning;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarProposalCancellation extends Model
{
    protected $table = 'calendar_proposal_cancellations';

    protected $fillable = ['proposal_id', 'cancelled_activity_id', 'budget_released'];

    protected $casts = ['budget_released' => 'decimal:2'];

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(CalendarProposal::class, 'proposal_id');
    }

    public function cancelledActivity(): BelongsTo
    {
        return $this->belongsTo(CalendarActivity::class, 'cancelled_activity_id');
    }
}
