<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentSignatureEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'student_signature_events';

    protected $fillable = ['student_id', 'action', 'meta', 'ip', 'user_agent'];

    protected $casts = ['meta' => 'array'];
}
