<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;

class MeetingTranscriptSegment extends Model
{
    public $timestamps = false;

    protected $fillable = ['meeting_id', 'idx', 'speaker_label', 'start_ms', 'end_ms', 'text', 'original_text', 'confidence', 'language_code'];
}
