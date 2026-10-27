<?php

namespace App\Models\Planning;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CalendarProposal extends Model
{
    protected $table = 'calendar_proposals';

    public const STATUSES = ['draft', 'awaiting_confirmation', 'settled', 'logged', 'reverted'];

    protected $fillable = [
        'proponent_id', 'calendar_activity_id', 'kind', 'title', 'proposed_budget', 'proposed_dates', 'status', 'document_id',
    ];

    protected $casts = [
        'proposed_budget' => 'decimal:2',
        'proposed_dates'  => 'array',
    ];

    public function proponent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proponent_id');
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(CalendarActivity::class, 'calendar_activity_id');
    }

    public function cancellations(): HasMany
    {
        return $this->hasMany(CalendarProposalCancellation::class, 'proposal_id');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(CalendarDateChangeRequest::class, 'proposal_id');
    }
}
