<?php

namespace App\Models\Administration;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CoaVisit extends Model
{
    protected $table = 'coa_visits';

    protected $fillable = [
        'purpose',
        'office_visited',
        'date_from',
        'date_to',
        'remarks',
        'status',
        'origin',
        'issued_at',
        'decided_by',
        'decided_at',
        'decision_remarks',
        'created_by',
    ];

    protected $casts = [
        'date_from' => 'date:Y-m-d',
        'date_to'   => 'date:Y-m-d',
        'issued_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    // ── Relationships ─────────────────────────────────────────────────────────

    public function certificates(): HasMany
    {
        return $this->hasMany(CoaCertificate::class, 'coa_visit_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The employee who filed the request (created_by) for origin=employee visits. */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopeAdminEncoded($query)
    {
        return $query->where('origin', 'admin');
    }

    public function scopeEmployeeRequests($query)
    {
        return $query->where('origin', 'employee');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    public function isEditable(): bool
    {
        return $this->status === 'draft';
    }
}
