<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;

class MeetingAccessLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['meeting_id', 'user_id', 'action'];
}
