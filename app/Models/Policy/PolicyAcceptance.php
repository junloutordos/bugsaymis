<?php

namespace App\Models\Policy;

use Illuminate\Database\Eloquent\Model;

class PolicyAcceptance extends Model
{
    public $timestamps = false;

    protected $fillable = ['policy_version_id', 'subject_type', 'subject_key', 'ip_address', 'user_agent', 'accepted_at'];

    protected $casts = ['accepted_at' => 'datetime'];

    public function version()
    {
        return $this->belongsTo(PolicyVersion::class, 'policy_version_id');
    }
}
