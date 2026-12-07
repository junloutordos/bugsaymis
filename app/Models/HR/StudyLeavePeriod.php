<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A period during which an employee is on Full-time or Partial study leave. Backed either by an approved
 * STUDY leave application (basis=system), a recorded paper approval (basis=manual), or an old toggle
 * still awaiting its details (basis=legacy, no dates, never plotted on the DTR).
 */
class StudyLeavePeriod extends Model
{
    public const TYPE_FULL    = 'full';
    public const TYPE_PARTIAL = 'partial';

    protected $fillable = [
        'user_id', 'type', 'date_from', 'date_to', 'basis', 'leave_application_id', 'reference',
        'approving_authority', 'approved_on', 'document_path', 'document_name', 'remarks',
        'created_by', 'updated_by',
    ];

    protected $casts = [
        'date_from'   => 'date:Y-m-d',
        'date_to'     => 'date:Y-m-d',
        'approved_on' => 'date:Y-m-d',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function leaveApplication(): BelongsTo
    {
        return $this->belongsTo(LeaveApplication::class);
    }

    /** Legacy rows have no dates yet and are never plotted. */
    public function needsDetails(): bool
    {
        return $this->date_from === null || $this->date_to === null;
    }

    /** Shape sent to the pages (List of Employees, Faculty List badges). */
    public function toTag(): array
    {
        return [
            'id' => $this->id, 'type' => $this->type, 'basis' => $this->basis,
            'date_from' => $this->date_from?->toDateString(), 'date_to' => $this->date_to?->toDateString(),
            'leave_application_id' => $this->leave_application_id, 'reference' => $this->reference,
            'approving_authority' => $this->approving_authority, 'approved_on' => $this->approved_on?->toDateString(),
            'remarks' => $this->remarks, 'has_document' => (bool) $this->document_path, 'document_name' => $this->document_name,
            'needs_details' => $this->needsDetails(),
        ];
    }

    public function covers(string $date): bool
    {
        return ! $this->needsDetails()
            && $date >= $this->date_from->toDateString()
            && $date <= $this->date_to->toDateString();
    }

    public function scopeCovering(Builder $q, string $date): Builder
    {
        return $q->whereDate('date_from', '<=', $date)->whereDate('date_to', '>=', $date);
    }
}
