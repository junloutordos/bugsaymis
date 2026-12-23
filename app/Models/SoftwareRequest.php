<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SoftwareRequest extends Model
{
    // A deleted request leaves every list but stays on record, and its number is never reissued.
    use SoftDeletes;

    public const TYPES = ['new_module', 'enhancement', 'modification'];
    public const URGENCIES = ['low', 'normal', 'high'];
    public const STATUSES = ['submitted', 'triaged', 'needs_info', 'approved', 'declined', 'deferred', 'in_development', 'released'];

    /** Work that is being built or has shipped is a record, so it cannot be deleted. */
    public const UNDELETABLE = ['in_development', 'released'];

    /** Statuses from which the administrator may record a decision. */
    public const DECIDABLE = ['submitted', 'triaged', 'needs_info', 'deferred'];

    protected $fillable = [
        'request_no', 'user_id', 'type', 'title', 'description', 'module_key', 'justification', 'urgency',
        'affected_roles', 'status', 'triage_status', 'triage', 'triage_error', 'triaged_at', 'plan_md',
        'decision_note', 'decided_by', 'decided_at', 'agent_note',
    ];

    protected $casts = [
        'triage'     => 'array',
        'triaged_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    protected $attributes = [
        'status'        => 'submitted',
        'triage_status' => 'pending',
        'urgency'       => 'normal',
    ];

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(SoftwareRequestAttachment::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SoftwareRequestEvent::class)->orderBy('id');
    }
}
