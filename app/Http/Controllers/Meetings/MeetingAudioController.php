<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAccessLog;
use App\Services\Meetings\MeetingAudioStreamer;
use Illuminate\Http\Request;

class MeetingAudioController extends Controller
{
    public function show(Request $request, Meeting $meeting, MeetingAudioStreamer $streamer)
    {
        $this->authorize('view', $meeting);
        abort_unless($meeting->audio_s3_key, 404, 'The audio for this meeting is no longer available.');

        $range = $request->header('Range');
        // Log the listen once per playback start, not for every seek/Range request.
        if (! $range || str_starts_with($range, 'bytes=0-')) {
            MeetingAccessLog::create(['meeting_id' => $meeting->id, 'user_id' => $request->user()->id, 'action' => 'audio']);
        }

        return $streamer->respond($meeting->audio_s3_key, $range, $meeting->audioMime());
    }
}
