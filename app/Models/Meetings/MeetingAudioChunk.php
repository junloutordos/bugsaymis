<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;

class MeetingAudioChunk extends Model
{
    protected $fillable = ['meeting_id', 'seq', 's3_key', 'bytes', 'duration_ms'];
}
