<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;

class MeetingAudioChunk extends Model
{
    protected $fillable = ['meeting_id', 'seq', 'file_index', 's3_key', 'bytes', 'duration_ms'];
}
