<?php

namespace App\Models\Planning;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarDateChangeRequest extends Model
{
    protected $table = 'calendar_date_change_requests';

    public const STATUSES = ['pending', 'accepted', 'rejected', 'escalated', 'expired'];

    /** Still waiting on the holder (or on the Planning Officer after escalation). */
    public const OPEN = ['pending', 'escalated'];

    protected $fillable = [
        'proposal_id', 'affected_activity_id', 'holder_id', 'requested_dates', 'new_dates',
        'status', 'parent_id', 'depth', 'due_at', 'responded_at',
    ];

    protected $casts = [
        'requested_dates' => 'array',
        'new_dates'       => 'array',
        'due_at'          => 'datetime',
        'responded_at'    => 'datetime',
    ];

    /** Requests waiting on this person: their own, plus escalated ones for whoever may override. */
    public function scopeVisibleTo($query, User $user)
    {
        return $query->whereIn('status', self::OPEN)->where(function ($q) use ($user) {
            $q->where('holder_id', $user->id)
                ->orWhereHas('affectedActivity.coProponents', fn ($c) => $c->where('users.id', $user->id));
            if ($user->hasPermission('planning.calendar.override')) {
                $q->orWhere('status', 'escalated');
            }
        });
    }

    /** The holder or a co-proponent of the activity whose dates are wanted. */
    public function isHolderOrCo(User $user): bool
    {
        $this->loadMissing('affectedActivity.coProponents');

        return $this->holder_id === $user->id || (bool) $this->affectedActivity?->coProponents->contains('id', $user->id);
    }

    public function canBeAnsweredBy(User $user): bool
    {
        return $this->isHolderOrCo($user) || ($this->status === 'escalated' && $user->hasPermission('planning.calendar.override'));
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(CalendarProposal::class, 'proposal_id');
    }

    public function affectedActivity(): BelongsTo
    {
        return $this->belongsTo(CalendarActivity::class, 'affected_activity_id');
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
