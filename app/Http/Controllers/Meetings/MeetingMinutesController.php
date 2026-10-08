<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Jobs\Meetings\GenerateMinutesJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingActionItem;
use App\Models\Meetings\MeetingMinutes;
use App\Services\Meetings\MeetingMinutesService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MeetingMinutesController extends Controller
{
    private function latest(Meeting $meeting): MeetingMinutes
    {
        return $meeting->minutes()->firstOrFail();
    }

    private function notProcessing(Meeting $meeting): void
    {
        abort_if($meeting->status === Meeting::STATUS_PROCESSING, 409, 'The minutes are being drafted. Try again when processing finishes.');
    }

    private function draftOrFail(Meeting $meeting): MeetingMinutes
    {
        $minutes = $this->latest($meeting);
        abort_if($minutes->isApproved(), 409, 'These minutes are approved. Start a new revision to change them.');

        return $minutes;
    }

    public function update(Request $request, Meeting $meeting, MeetingMinutesService $svc)
    {
        $this->authorize('manage', $meeting);
        $this->notProcessing($meeting);
        $minutes = $this->draftOrFail($meeting);

        $data = $request->validate([
            'summary' => 'nullable|string|max:5000',
            'opening' => 'nullable|string|max:5000',
            'adjournment' => 'nullable|string|max:3000',
            'announcements' => 'nullable|array|max:50',
            'announcements.*' => 'nullable|string|max:1000',
            'review_flags' => 'nullable|array|max:30',
            'review_flags.*' => 'nullable|string|max:500',
            'agenda_items' => 'nullable|array|max:60',
            'agenda_items.*.title' => 'nullable|string|max:300',
            'agenda_items.*.discussion' => 'nullable|string|max:30000',
            'agenda_items.*.key_points' => 'nullable|array|max:60',
            'agenda_items.*.key_points.*' => 'nullable|string|max:1500',
            'agenda_items.*.concerns' => 'nullable|array|max:60',
            'agenda_items.*.concerns.*' => 'nullable|string|max:1500',
            'agenda_items.*.decision' => 'nullable|string|max:3000',
            'agenda_items.*.start_ms' => 'nullable|integer|min:0',
            'agenda_items.*.end_ms' => 'nullable|integer|min:0',
            'decisions' => 'nullable|array|max:100',
            'decisions.*.text' => 'nullable|string|max:1000',
            'decisions.*.source_ms' => 'nullable|integer|min:0',
            'next_meeting' => 'nullable|string|max:500',
            'action_items' => 'nullable|array|max:100',
            'action_items.*.task' => 'required|string|max:1000',
            'action_items.*.owner_id' => 'nullable|integer|exists:users,id',
            'action_items.*.owner_name' => 'nullable|string|max:150',
            'action_items.*.due_date' => 'nullable|date_format:Y-m-d',
            'action_items.*.source_ms' => 'nullable|integer|min:0',
        ]);

        $content = collect($svc->normalize($data))->except('action_items')->all();

        DB::transaction(function () use ($minutes, $meeting, $content, $data) {
            $minutes->update(['content' => $content, 'generated_by' => 'user']);

            $previousDone = $minutes->actionItems()->whereNotNull('done_at')->pluck('done_at', 'task');
            $minutes->actionItems()->delete();
            foreach ($data['action_items'] ?? [] as $a) {
                $minutes->actionItems()->create([
                    'meeting_id' => $meeting->id,
                    'task' => $a['task'],
                    'owner_id' => $a['owner_id'] ?? null,
                    'owner_name' => ! empty($a['owner_id']) ? null : ($a['owner_name'] ?? null),
                    'due_date' => $a['due_date'] ?? null,
                    'source_ms' => $a['source_ms'] ?? null,
                    'done_at' => $previousDone[$a['task']] ?? null,
                ]);
            }
        });

        return response()->json(['ok' => true]);
    }

    public function regenerate(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        if ($meeting->minutes()->exists()) {
            $this->draftOrFail($meeting);
        }
        abort_unless($meeting->segments()->exists(), 409, 'There is no transcript to draft minutes from.');
        abort_if($meeting->status === Meeting::STATUS_PROCESSING, 409, 'This meeting is still processing.');

        $level = $request->validate(['level' => 'nullable|in:'.implode(',', MeetingMinutesService::LEVELS)])['level'] ?? 'detailed';

        $meeting->update(['status' => Meeting::STATUS_PROCESSING, 'stage' => 'minutes', 'error_message' => null]);
        GenerateMinutesJob::dispatch($meeting->id, $level);

        return response()->json(['ok' => true]);
    }

    /** Re-draft one agenda item from the transcript range it covers (synchronous: one model call). */
    public function regenerateItem(Request $request, Meeting $meeting, int $index, MeetingMinutesService $svc)
    {
        $this->authorize('manage', $meeting);
        $this->notProcessing($meeting);
        $minutes = $this->draftOrFail($meeting);
        $level = $request->validate(['level' => 'nullable|in:'.implode(',', MeetingMinutesService::LEVELS)])['level'] ?? 'detailed';

        $item = $svc->regenerateItem($meeting, $minutes, $index, $level);
        abort_if($item === [], 422, 'This section has no transcript range to redraft from.');

        return response()->json(['item' => $item, 'review_flags' => $minutes->fresh()->content['review_flags'] ?? []]);
    }

    public function approve(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        $this->notProcessing($meeting);
        $minutes = $this->draftOrFail($meeting);

        $minutes->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
        if ($meeting->audio_s3_key) {
            $meeting->update(['audio_purge_after' => now()->addDays(config('meetings.audio_retention_days_after_approval'))->toDateString()]);
        }

        return response()->json(['ok' => true]);
    }

    public function revise(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        $this->notProcessing($meeting);
        $current = $this->latest($meeting);
        abort_unless($current->isApproved(), 409, 'Only approved minutes can be revised.');

        DB::transaction(function () use ($meeting, $current) {
            $new = MeetingMinutes::create([
                'meeting_id' => $meeting->id, 'revision' => $current->revision + 1, 'status' => 'draft',
                'content' => $current->content, 'generated_by' => 'user',
            ]);
            foreach ($current->actionItems as $item) {
                $new->actionItems()->create($item->only(['meeting_id', 'task', 'owner_id', 'owner_name', 'due_date', 'done_at', 'source_ms']));
            }
        });

        return response()->json(['ok' => true]);
    }

    public function toggleActionItem(Request $request, Meeting $meeting, MeetingActionItem $item)
    {
        abort_unless($item->meeting_id === $meeting->id, 404);
        $user = $request->user();
        abort_unless($user->can('manage', $meeting) || ($item->owner_id === $user->id && $user->can('view', $meeting)), 403);

        $item->update(['done_at' => $item->done_at ? null : now()]);

        return response()->json(['done' => (bool) $item->done_at]);
    }
}
