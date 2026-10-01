<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;

class MeetingUsageAlert extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['period', 'threshold'];
}
