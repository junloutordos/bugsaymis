<?php

namespace App\Models\Policy;

use Illuminate\Database\Eloquent\Model;

class PolicyConsent extends Model
{
    public $timestamps = false;

    protected $fillable = ['policy_version_id', 'subject_type', 'subject_key', 'purpose', 'granted', 'ip_address', 'decided_at'];

    protected $casts = ['granted' => 'boolean', 'decided_at' => 'datetime'];
}
