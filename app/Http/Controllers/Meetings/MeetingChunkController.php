<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Services\Meetings\MeetingRecordingException;
use App\Services\Meetings\MeetingRecordingService;
use Illuminate\Http\Request;

class MeetingChunkController extends Controller
{
    public function store(Request $request, Meeting $meeting, MeetingRecordingService $service)
    {
        $this->authorize('manage', $meeting);

        $data = $request->validate([
            'seq' => 'required|integer|min:0|max:100000',
            'duration_ms' => 'required|integer|min:0|max:600000',
            'audio_base64' => 'required|string|max:7000000',
        ]);

        try {
            $service->storeChunk($meeting, $data['seq'], $data['audio_base64'], $data['duration_ms']);
        } catch (MeetingRecordingException $e) {
            $status = match ($e->reason) {
                'not_recording', 'active_exists' => 409,
                'storage_failed' => 503,          // transient: the client keeps the chunk and retries
                default => 422,
            };

            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], $status);
        }

        return response()->json(['ok' => true, 'seq' => $data['seq']]);
    }

    public function heartbeat(Request $request, Meeting $meeting, MeetingRecordingService $service)
    {
        $this->authorize('manage', $meeting);

        try {
            $service->touch($meeting);
        } catch (MeetingRecordingException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 409);
        }

        return response()->json(['ok' => true]);
    }

    public function finish(Request $request, Meeting $meeting, MeetingRecordingService $service)
    {
        $this->authorize('manage', $meeting);

        $data = $request->validate(['expected_chunks' => 'nullable|integer|min:0|max:100000']);
        $meeting = $service->finish($meeting, $data['expected_chunks'] ?? null);

        return response()->json(['id' => $meeting->id, 'status' => $meeting->status]);
    }
}
