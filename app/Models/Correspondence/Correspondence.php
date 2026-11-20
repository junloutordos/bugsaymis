<?php

namespace App\Models\Correspondence;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Correspondence extends Model
{
    protected $table = 'correspondences';

    public const TYPES = ['academic', 'behavioral', 'both'];

    protected $fillable = [
        'reference_no', 'type', 'subject', 'remarks', 'student_id', 'requested_by',
        'status', 'file_path', 'file_name',
        'return_reason', 'returned_by', 'returned_at',
        'released_by', 'released_at', 'withdrawn_at',
    ];

    protected $casts = [
        'returned_at'  => 'datetime',
        'released_at'  => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CorrespondenceRecipient::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CorrespondenceEvent::class)->orderBy('id');
    }

    /**
     * RMU's tracking label. Pending/Returned/Withdrawn come straight from status;
     * a released letter advances Released → Notification Sent → Accessed → Acknowledged
     * based on its best-progressed recipient.
     */
    public function trackingStatus(): string
    {
        if ($this->status !== 'released') {
            return ucfirst($this->status);
        }

        $recipients = $this->relationLoaded('recipients') ? $this->recipients : $this->recipients()->get();

        if ($recipients->contains(fn ($r) => $r->acknowledged_at)) return 'Acknowledged';
        if ($recipients->contains(fn ($r) => $r->first_accessed_at)) return 'Accessed';
        if ($recipients->contains(fn ($r) => $r->email_status === 'sent')) return 'Notification Sent';
        if ($recipients->isNotEmpty() && $recipients->every(fn ($r) => $r->email_status === 'failed')) return 'Delivery Failed';

        return 'Released';
    }
}
