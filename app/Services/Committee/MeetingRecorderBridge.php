<?php

namespace App\Services\Committee;

use App\Models\CommitteeMeeting;

/**
 * Reserved seam for the Meeting Recorder (app/Models/Meetings). Recording and transcription carry a per-minute
 * cost, so it is deliberately OFF: nothing calls the recorder until `committees.meeting_recorder_enabled` is true
 * AND `attach()` is implemented. When it is switched on, attach() should create/link a Meeting, store its id in
 * committee_meetings.recorder_meeting_id, and pull the generated minutes into minutes_text.
 */
class MeetingRecorderBridge
{
    public function enabled(): bool
    {
        return (bool) config('committees.meeting_recorder_enabled', false);
    }

    public function attach(CommitteeMeeting $meeting): void
    {
        throw new \LogicException('The Meeting Recorder integration for committees is not enabled yet.');
    }
}
