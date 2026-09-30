<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAccessLog;
use App\Models\User;
use App\Services\Meetings\MeetingRecordingException;
use App\Services\Meetings\MeetingRecordingService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class MeetingController extends Controller
{
    public function index(Request $request)
    {
        $meetings = Meeting::visibleTo($request->user())
            ->with('organizer:id,name')
            ->withCount('participants')
            ->orderByDesc('started_at')
            ->limit(200)
            ->get()
            ->map(fn (Meeting $m) => [
                'id' => $m->id,
                'title' => $m->title,
                'status' => $m->status,
                'stage' => $m->stage,
                'started_at' => $m->started_at?->toIso8601String(),
                'duration_ms' => $m->duration_ms,
                'organizer' => $m->organizer?->name,
                'participants_count' => $m->participants_count,
                'is_mine' => $m->organizer_id === $request->user()->id,
            ]);

        return Inertia::render('Meetings/Index', ['meetings' => $meetings]);
    }

    public function active(Request $request)
    {
        $m = Meeting::where('organizer_id', $request->user()->id)
            ->where('status', Meeting::STATUS_RECORDING)->latest('id')->first();

        return response()->json(['meeting' => $m ? [
            'id' => $m->id, 'title' => $m->title, 'chunk_count' => $m->chunk_count,
        ] : null]);
    }

    public function searchParticipants(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        return response()->json(
            User::employees()->where('status', '<>', 'inactive')
                ->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orderBy('name')->limit(15)->get(['id', 'name'])
        );
    }

    public function store(Request $request, MeetingRecordingService $service)
    {
        $this->authorize('record', Meeting::class);

        $data = $request->validate([
            'title' => 'required|string|max:200',
            'agenda' => 'nullable|string|max:5000',
            'venue' => 'nullable|string|max:200',
            'language_mode' => 'nullable|in:multi,en-US,tl-PH',
            'participant_ids' => 'nullable|array|max:100',
            'participant_ids.*' => 'integer|exists:users,id',
            'consent' => 'accepted',
        ]);

        try {
            $meeting = $service->start($request->user(), $data);
        } catch (MeetingRecordingException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 409);
        }

        return response()->json(['id' => $meeting->id], 201);
    }

    public function show(Request $request, Meeting $meeting)
    {
        $this->authorize('view', $meeting);
        MeetingAccessLog::create(['meeting_id' => $meeting->id, 'user_id' => $request->user()->id, 'action' => 'view']);

        $meeting->load(['organizer:id,name', 'attendees:id,name']);

        return Inertia::render('Meetings/Show', [
            'meeting' => [
                'id' => $meeting->id,
                'title' => $meeting->title,
                'agenda' => $meeting->agenda,
                'venue' => $meeting->venue,
                'status' => $meeting->status,
                'stage' => $meeting->stage,
                'language_mode' => $meeting->language_mode,
                'started_at' => $meeting->started_at?->toIso8601String(),
                'ended_at' => $meeting->ended_at?->toIso8601String(),
                'ended_reason' => $meeting->ended_reason,
                'duration_ms' => $meeting->duration_ms,
                'gaps' => $meeting->gaps,
                'error_message' => $meeting->error_message,
                'has_audio' => (bool) $meeting->audio_s3_key,
                'audio_purge_after' => $meeting->audio_purge_after?->toDateString(),
                'speaker_names' => $meeting->speaker_names ?? (object) [],
                'organizer' => ['id' => $meeting->organizer_id, 'name' => $meeting->organizer?->name],
                'participants' => $meeting->attendees->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
                'can_manage' => $request->user()->can('manage', $meeting),
            ],
        ]);
    }
}
