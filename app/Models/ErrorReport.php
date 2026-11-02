<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErrorReport extends Model
{
    protected $table = 'error_reports';

    protected $fillable = [
        'report_no',
        'user_id',
        'title',
        'description',
        'page_url',
        'browser_info',
        'screenshot_path',
        'status',
        'priority',
        'assigned_to',
        'action_taken',
        'resolved_at',
        'reporter_notified_at',
        'kind', 'evidence_level', 'classification', 'fingerprint', 'occurrence_id', 'duplicate_of_id',
        'affected_count', 'triage', 'triage_status', 'triage_error', 'triaged_at', 'plan_md', 'activity', 'resolution',
    ];

    protected $casts = [
        'browser_info' => 'array',
        'resolved_at'  => 'datetime',
        'reporter_notified_at' => 'datetime',
        'triage' => 'array',
        'activity' => 'array',
        'triaged_at' => 'datetime',
    ];

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ErrorReportEvent::class)->orderBy('id');
    }

    public function subscribers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'error_report_subscribers', 'error_report_id', 'user_id');
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'open'        => 'Open',
            'in_progress' => 'In Progress',
            'resolved'    => 'Resolved',
            default       => ucfirst($this->status),
        };
    }

    public function priorityLabel(): string
    {
        return ucfirst($this->priority);
    }
}
