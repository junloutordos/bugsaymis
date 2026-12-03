<?php

namespace App\Models\ALP;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlpCertificate extends Model
{
    protected $table = 'alp_certificates';

    protected $fillable = ['alp_program_cycle_id', 'alp_membership_id', 'certificate_no', 'status', 'data', 'prepared_by', 'submitted_at', 'given_on'];

    protected $casts = ['data' => 'array', 'submitted_at' => 'datetime', 'given_on' => 'date:Y-m-d'];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AlpProgramCycle::class, 'alp_program_cycle_id');
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(AlpMembership::class, 'alp_membership_id');
    }
}
