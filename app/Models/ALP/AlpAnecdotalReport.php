<?php

namespace App\Models\ALP;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlpAnecdotalReport extends Model
{
    protected $table = 'alp_anecdotal_reports';

    protected $fillable = [
        'alp_program_cycle_id', 'alp_membership_id', 'quarter', 'narrative', 'status', 'prepared_by', 'adviser_signed_at',
        'token_hash', 'token_expires_at', 'failed_attempts', 'parent_name', 'parent_relationship', 'parent_signed_at', 'parent_ip',
        'cid_remarks', 'noted_at',
    ];

    protected $hidden = ['token_hash', 'parent_ip'];

    protected $casts = ['adviser_signed_at' => 'datetime', 'token_expires_at' => 'datetime', 'parent_signed_at' => 'datetime', 'noted_at' => 'datetime'];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AlpProgramCycle::class, 'alp_program_cycle_id');
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(AlpMembership::class, 'alp_membership_id');
    }
}
