<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Events\Meetings\MeetingStatusChanged;
use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Jobs\Meetings\GenerateMinutesJob;
use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAccessLog;
use App\Models\User;
use App\Services\Meetings\MeetingRecordingException;
use App\Services\Meetings\MeetingQuotaException;
use App\Services\Meetings\MeetingQuotaService;
use App\Services\Meetings\MeetingRecordingService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class MeetingController extends Controller
{
    public function index(Request $request)
    {
        $meetings = Meeting::visibleTo($request->user())
            ->when($request->boolean('archived'), fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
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
                'archived_at' => $m->archived_at?->toIso8601String(),
            ]);

        return Inertia::render('Meetings/Index', ['meetings' => $meetings, 'can_record' => $request->user()->can('record', Meeting::class), 'showing_archived' => $request->boolean('archived')]);
    }

    public function active(Request $request)
    {
        $m = Meeting::where('organizer_id', $request->user()->id)
            ->where('source', 'recording')->where('status', Meeting::STATUS_RECORDING)->latest('id')->first();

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
            'language_mode' => 'nullable|in:multi3,multi,en-US,tl-PH',
            'participant_ids' => 'nullable|array|max:100',
            'participant_ids.*' => 'integer|exists:users,id',
            'consent' => 'accepted',
        ]);

        try {
            $meeting = $service->start($request->user(), $data);
        } catch (MeetingRecordingException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 409);
        }

        return response()->json(['id' => $meeting->id, 'max_duration_ms' => $meeting->max_duration_ms], 201);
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
                'audio_format' => $meeting->audio_format,
                'archived_at' => $meeting->archived_at?->toIso8601String(),
                'billable_minutes' => $meeting->billable_minutes,
                'estimated_cost_php' => (int) round(max(0, (int) $meeting->billable_minutes) * config('meetings.usd_per_minute') * config('meetings.php_per_usd')),
                'can_confirm' => $this->canConfirm($request->user(), $meeting, $quotaNote),
                'quota_note' => $quotaNote,
                'source' => $meeting->source,
                'upload_files' => $meeting->upload_files ?? [],
                'upload_order_warning' => $meeting->uploadOrderDiffers(),
                'audio_purge_after' => $meeting->audio_purge_after?->toDateString(),
                'speaker_names' => $meeting->speaker_names ?? (object) [],
                'speaker_suggestions' => collect($meeting->speaker_suggestions ?? [])->reject(fn ($s) => ! empty(($meeting->speaker_names ?? [])[$s['label']]))->values(),
                'organizer' => ['id' => $meeting->organizer_id, 'name' => $meeting->organizer?->name],
                'participants' => $meeting->attendees->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
                'can_manage' => $request->user()->can('manage', $meeting),
            ],
            'segments' => $meeting->segments()->get()->map(fn ($s) => [
                'id' => $s->id, 'idx' => $s->idx, 'speaker_label' => $s->speaker_label,
                'speaker' => $meeting->speakerLabel($s->speaker_label),
                'start_ms' => $s->start_ms, 'end_ms' => $s->end_ms, 'text' => $s->text,
                'original_text' => $s->original_text, 'confidence' => $s->confidence,
            ])->values(),
            'minutes' => ($latest = $meeting->minutes()->with(['actionItems.owner:id,name'])->first()) ? [
                'id' => $latest->id,
                'revision' => $latest->revision,
                'status' => $latest->status,
                'content' => $latest->content,
                'generated_by' => $latest->generated_by,
                'approved_at' => $latest->approved_at?->toIso8601String(),
                'approved_by_name' => $latest->approved_by ? User::whereKey($latest->approved_by)->value('name') : null,
                'action_items' => $latest->actionItems->map(fn ($a) => [
                    'id' => $a->id, 'task' => $a->task, 'owner_id' => $a->owner_id, 'owner_name' => $a->owner_name,
                    'owner' => $a->owner?->name ?? $a->owner_name, 'due_date' => $a->due_date?->toDateString(),
                    'done' => (bool) $a->done_at, 'source_ms' => $a->source_ms,
                ])->values(),
            ] : null,
            'revisions' => $meeting->minutes()->get(['revision', 'status', 'approved_at'])->values(),
        ]);
    }

    public function retry(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        abort_unless($meeting->status === Meeting::STATUS_FAILED, 409, 'Only failed meetings can be retried.');
        // An upload whose pieces never all arrived must not be processed as if it were complete.
        abort_if($meeting->isUpload() && ! $meeting->audio_s3_key && ! app(MeetingRecordingService::class)->uploadIsComplete($meeting), 409, 'The upload was incomplete. Please upload the files again.');

        if ($meeting->audio_s3_key && $meeting->segments()->exists()) {
            // The transcript was already paid for: only the minutes draft is missing.
            $meeting->update(['status' => Meeting::STATUS_PROCESSING, 'stage' => 'minutes', 'error_message' => null]);
            GenerateMinutesJob::dispatch($meeting->id);
        } elseif ($meeting->audio_s3_key) {
            $quota = app(MeetingQuotaService::class);
            try {
                $quota->charge($meeting, $quota->overrides($request->user()));
            } catch (MeetingQuotaException $e) {
                abort(409, $e->getMessage());
            }
            $won = Meeting::whereKey($meeting->id)->where('status', Meeting::STATUS_FAILED)->update([
                'status' => Meeting::STATUS_PROCESSING, 'stage' => 'transcribing', 'error_message' => null, 'transcribe_job_name' => null, 'updated_at' => now(),
            ]);
            abort_unless($won === 1, 409, 'This meeting is already being processed.');
            TranscribeMeetingJob::dispatch($meeting->id);
        } elseif ($meeting->chunks()->exists()) {
            $meeting->update(['status' => Meeting::STATUS_PROCESSING, 'stage' => 'stitching', 'error_message' => null]);
            FinalizeMeetingJob::dispatch($meeting->id);
        } else {
            abort(409, 'There is no audio to process.');
        }

        return back()->with('success', 'Processing restarted.');
    }

    public function archive(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        abort_unless(in_array($meeting->status, [Meeting::STATUS_READY, Meeting::STATUS_FAILED, Meeting::STATUS_PENDING], true), 409, 'A meeting that is recording or processing cannot be deleted yet.');
        abort_if($meeting->isArchived(), 409, 'This meeting is already deleted.');

        $meeting->update(['archived_at' => now(), 'archived_by' => $request->user()->id]);
        MeetingAccessLog::create(['meeting_id' => $meeting->id, 'user_id' => $request->user()->id, 'action' => 'archive']);

        return redirect()->route('meetings.index')->with('success', 'Meeting moved to the archive.');
    }

    public function restore(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        abort_unless($meeting->isArchived(), 409, 'This meeting is not in the archive.');

        $meeting->update(['archived_at' => null, 'archived_by' => null]);
        MeetingAccessLog::create(['meeting_id' => $meeting->id, 'user_id' => $request->user()->id, 'action' => 'restore']);

        return back()->with('success', 'Meeting restored.');
    }

    public function transcribe(Request $request, Meeting $meeting, MeetingQuotaService $quota)
    {
        $this->authorize('manage', $meeting);
        abort_unless($meeting->status === Meeting::STATUS_PENDING && $meeting->audio_s3_key, 409, 'This meeting is not waiting for confirmation.');

        try {
            $quota->charge($meeting, $quota->overrides($request->user()));
        } catch (MeetingQuotaException $e) {
            abort(409, $e->getMessage());
        }

        // Claim the meeting with a conditional update so a double click (or two tabs) starts exactly one job.
        $won = Meeting::whereKey($meeting->id)->where('status', Meeting::STATUS_PENDING)->update([
            'status' => Meeting::STATUS_PROCESSING, 'stage' => 'transcribing', 'audio_purge_after' => null,
            'error_message' => null, 'transcribe_job_name' => null, 'updated_at' => now(),
        ]);
        abort_unless($won === 1, 409, 'This meeting is already being transcribed.');
        TranscribeMeetingJob::dispatch($meeting->id);
        MeetingStatusChanged::safely($meeting->fresh());

        return back()->with('success', 'Transcription started.');
    }

    private function canConfirm(User $user, Meeting $meeting, ?string &$note): bool
    {
        $note = null;
        if ($meeting->status !== Meeting::STATUS_PENDING || ! $user->can('manage', $meeting)) {
            return false;
        }
        $quota = app(MeetingQuotaService::class);
        try {
            $quota->check($meeting, $quota->overrides($user));

            return true;
        } catch (MeetingQuotaException $e) {
            $note = $e->getMessage();

            return false;
        }
    }

    public function updateSpeaker(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        $data = $request->validate([
            'label' => ['required', 'regex:/^spk_\d{1,2}$/'],
            'name' => 'nullable|string|max:100',
        ]);

        $names = $meeting->speaker_names ?? [];
        if (trim((string) ($data['name'] ?? '')) === '') {
            unset($names[$data['label']]);
        } else {
            $names[$data['label']] = trim($data['name']);
        }
        $meeting->update(['speaker_names' => $names ?: null]);

        return back()->with('success', 'Speaker updated.');
    }
}
