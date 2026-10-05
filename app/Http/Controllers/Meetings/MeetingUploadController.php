<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Services\Meetings\MeetingRecordingException;
use App\Services\Meetings\MeetingUploadService;
use Illuminate\Http\Request;

class MeetingUploadController extends Controller
{
    private const EXT = '/\.(mp3|wav|m4a|aac|mp4|mov|webm|ogg|flac|mkv)$/i';

    public function store(Request $request, MeetingUploadService $service)
    {
        $this->authorize('record', Meeting::class);

        $data = $request->validate([
            'title' => 'required|string|max:200',
            'agenda' => 'nullable|string|max:5000',
            'venue' => 'nullable|string|max:200',
            'language_mode' => 'nullable|in:multi3,multi,en-US,tl-PH',
            'held_at' => 'nullable|date',
            'participant_ids' => 'nullable|array|max:100',
            'participant_ids.*' => 'integer|exists:users,id',
            'consent' => 'accepted',
            'files' => 'required|array|min:1|max:20',
            'files.*.name' => ['required', 'string', 'max:255', 'regex:'.self::EXT],
            'files.*.size' => 'required|integer|min:1|max:'.MeetingUploadService::MAX_TOTAL_BYTES,
            'files.*.recorded_at' => 'required|date',
        ]);

        try {
            $meeting = $service->start($request->user(), $data);
        } catch (MeetingRecordingException $e) {
            return $this->error($e);
        }

        return response()->json(['id' => $meeting->id], 201);
    }

    public function storePart(Request $request, Meeting $meeting, MeetingUploadService $service)
    {
        $this->authorize('manage', $meeting);

        $data = $request->validate([
            'file_index' => 'required|integer|min:0|max:19',
            'seq' => 'required|integer|min:0|max:100000',
            'audio_base64' => 'required|string|max:6000000',
        ]);

        try {
            $service->storePart($meeting, $data['file_index'], $data['seq'], $data['audio_base64']);
        } catch (MeetingRecordingException $e) {
            return $this->error($e);
        }

        return response()->json(['ok' => true]);
    }

    private function error(MeetingRecordingException $e)
    {
        $status = match ($e->reason) {
            'not_recording', 'active_exists', 'quota_exhausted' => 409,
            'storage_failed' => 503,          // transient: the client retries
            default => 422,
        };

        return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], $status);
    }
}
