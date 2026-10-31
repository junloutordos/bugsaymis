<?php

namespace App\Http\Controllers\PerformanceManagement;

use App\Http\Controllers\Controller;
use App\Models\Committee;
use App\Models\CommitteeMeeting;
use App\Models\CommitteeMeetingAttendee;
use App\Models\CommitteeTask;
use App\Models\IPCRRatingPeriod;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Committee\CommitteeAccess;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Committee meetings: schedule + invite, attendance and quorum, minutes (typed or uploaded), and action items that
 * land on the committee task board. Recording/transcription through the Meeting Recorder is intentionally NOT wired
 * in yet (it has a per-minute cost); `recorder_meeting_id` and MeetingRecorderBridge are the reserved seam.
 */
class CommitteeMeetingController extends Controller
{
    public function __construct(private readonly CommitteeAccess $access) {}

    public function store(Request $request, Committee $committee): RedirectResponse
    {
        abort_unless($this->access->canManageMeetings($request->user(), $committee), 403);
        $data = $this->validated($request);

        $meeting = CommitteeMeeting::create($data + ['committee_id' => $committee->id, 'created_by' => $request->user()->id]);

        $invitees = $this->memberIds($committee);
        $meeting->attendees()->createMany($invitees->map(fn ($id) => ['user_id' => $id, 'status' => 'invited'])->all());

        $this->notify($invitees->reject(fn ($id) => $id === $request->user()->id), $committee, $meeting, 'Meeting scheduled');
        AuditLogger::log(['action' => 'committee_meeting_scheduled', 'auditable_type' => Committee::class, 'auditable_id' => $committee->id,
            'new_values' => ['meeting_id' => $meeting->id, 'scheduled_at' => $meeting->scheduled_at]]);

        return back()->with('success', 'Meeting scheduled and members notified.');
    }

    public function update(Request $request, Committee $committee, CommitteeMeeting $meeting): RedirectResponse
    {
        $this->authorizeMeeting($request, $committee, $meeting);
        $data = $this->validated($request);
        $cancelled = $request->boolean('cancel');

        $rescheduled = $meeting->scheduled_at->ne(\Illuminate\Support\Carbon::parse($data['scheduled_at']));
        $meeting->update($data + ($cancelled ? ['status' => CommitteeMeeting::STATUS_CANCELLED] : []));

        if ($cancelled || $rescheduled) {
            $this->notify($this->memberIds($committee)->reject(fn ($id) => $id === $request->user()->id), $committee, $meeting, $cancelled ? 'Meeting cancelled' : 'Meeting rescheduled');
            $meeting->update(['reminder_sent_at' => null]);
        }

        return back()->with('success', $cancelled ? 'Meeting cancelled.' : 'Meeting updated.');
    }

    public function destroy(Request $request, Committee $committee, CommitteeMeeting $meeting): RedirectResponse
    {
        $this->authorizeMeeting($request, $committee, $meeting);
        abort_if($meeting->status === CommitteeMeeting::STATUS_HELD, 422, 'A meeting that was held keeps its record. Cancel it instead of deleting.');

        if ($meeting->minutes_path) {
            Storage::disk('s3')->delete($meeting->minutes_path);
        }
        $meeting->delete();

        return back()->with('success', 'Meeting deleted.');
    }

    /** attendance: { "<userId>": "present|absent|excused|invited" } */
    public function attendance(Request $request, Committee $committee, CommitteeMeeting $meeting): RedirectResponse
    {
        $this->authorizeMeeting($request, $committee, $meeting);
        abort_if($meeting->status === CommitteeMeeting::STATUS_CANCELLED, 422, 'This meeting was cancelled.');

        $data = $request->validate([
            'attendance'   => 'required|array',
            'attendance.*' => ['required', Rule::in(CommitteeMeetingAttendee::STATUSES)],
        ]);

        $allowed = $this->memberIds($committee)->all();
        foreach ($data['attendance'] as $userId => $status) {
            if (! in_array((int) $userId, $allowed, true)) {
                continue;
            }
            CommitteeMeetingAttendee::updateOrCreate(
                ['committee_meeting_id' => $meeting->id, 'user_id' => (int) $userId],
                ['status' => $status],
            );
        }

        return back()->with('success', 'Attendance saved.');
    }

    /** Minutes: typed text and/or an uploaded file (base64 JSON, Cloudflare blocks multipart). Marks the meeting held. */
    public function minutes(Request $request, Committee $committee, CommitteeMeeting $meeting): RedirectResponse
    {
        $this->authorizeMeeting($request, $committee, $meeting);
        abort_if($meeting->status === CommitteeMeeting::STATUS_CANCELLED, 422, 'This meeting was cancelled.');

        $data = $request->validate([
            'minutes_text'   => 'nullable|string|max:100000',
            'file_base64'    => 'nullable|string',
            'file_name'      => 'nullable|string|max:255',
            'mark_held'      => 'nullable|boolean',
        ]);

        $changes = ['minutes_text' => $data['minutes_text'] ?? $meeting->minutes_text];

        if (! empty($data['file_base64'])) {
            $raw = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $data['file_base64']), true);
            abort_if($raw === false || $raw === '', 422, 'The uploaded file is not valid.');
            abort_if(strlen($raw) > 15 * 1024 * 1024, 422, 'Minutes files may not exceed 15 MB.');
            $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $data['file_name'] ?? 'minutes.pdf');
            $key  = 'committee_minutes/' . $committee->id . '/' . \Illuminate\Support\Str::random(30) . '_' . $name;
            if ($meeting->minutes_path) {
                Storage::disk('s3')->delete($meeting->minutes_path);
            }
            Storage::disk('s3')->put($key, $raw);
            $changes += ['minutes_path' => $key, 'minutes_filename' => $name];
        }

        if (($data['mark_held'] ?? true) && $meeting->status === CommitteeMeeting::STATUS_SCHEDULED) {
            $changes += ['status' => CommitteeMeeting::STATUS_HELD, 'held_at' => $meeting->scheduled_at->isFuture() ? now() : $meeting->scheduled_at];
        }
        $meeting->update($changes);

        return back()->with('success', 'Minutes saved.');
    }

    public function minutesFile(Request $request, Committee $committee, CommitteeMeeting $meeting)
    {
        abort_unless($meeting->committee_id === $committee->id, 404);
        abort_unless($this->access->canView($request->user(), $committee), 403);
        abort_unless($meeting->minutes_path && Storage::disk('s3')->exists($meeting->minutes_path), 404);

        $ext  = strtolower(pathinfo($meeting->minutes_path, PATHINFO_EXTENSION));
        $mime = match ($ext) { 'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', default => 'application/octet-stream' };

        return response(Storage::disk('s3')->get($meeting->minutes_path), 200, [
            'Content-Type'        => $mime,
            'Content-Disposition' => 'inline; filename="' . ($meeting->minutes_filename ?: basename($meeting->minutes_path)) . '"',
            'Cache-Control'       => 'private, max-age=300',
        ]);
    }

    /** Turn a decision into a board task, optionally with assignees and a due date. */
    public function actionItem(Request $request, Committee $committee, CommitteeMeeting $meeting): RedirectResponse
    {
        $this->authorizeMeeting($request, $committee, $meeting);

        $data = $request->validate([
            'title'          => 'required|string|max:255',
            'description'    => 'nullable|string|max:2000',
            'due_date'       => 'nullable|date',
            'priority'       => ['nullable', Rule::in(CommitteeTask::PRIORITIES)],
            'assignee_ids'   => 'nullable|array',
            'assignee_ids.*' => 'integer|exists:users,id',
        ]);

        $assignees = collect($data['assignee_ids'] ?? [])->map(fn ($id) => (int) $id)->intersect($this->memberIds($committee))->values();

        $task = CommitteeTask::create([
            'committee_id'         => $committee->id,
            'committee_meeting_id' => $meeting->id,
            'rating_period_id'     => IPCRRatingPeriod::current()->value('id'),
            'title'                => $data['title'],
            'description'          => trim(($data['description'] ?? '') . "\n\nFrom meeting: {$meeting->title} (" . $meeting->scheduled_at->format('M j, Y') . ')'),
            'status'               => 'not_started',
            'priority'             => $data['priority'] ?? 'medium',
            'submission_frequency' => 'one_time',
            'due_date'             => $data['due_date'] ?? null,
            'sort_order'           => (int) (CommitteeTask::where('committee_id', $committee->id)->max('sort_order') + 1),
            'created_by'           => $request->user()->id,
        ]);
        $task->assignees()->sync($assignees);
        $this->notify($assignees->reject(fn ($id) => $id === $request->user()->id), $committee, $meeting, "Action item: {$task->title}");

        return back()->with('success', 'Action item added to the task board.');
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function validated(Request $request): array
    {
        return $request->validate([
            'title'           => 'required|string|max:255',
            'type'            => ['required', Rule::in(CommitteeMeeting::TYPES)],
            'scheduled_at'    => 'required|date',
            'ends_at'         => 'nullable|date|after:scheduled_at',
            'venue'           => 'nullable|string|max:255',
            'meeting_link'    => 'nullable|url|max:500',
            'agenda'          => 'nullable|string|max:10000',
            'quorum_required' => 'nullable|integer|min:1|max:255',
        ]);
    }

    private function authorizeMeeting(Request $request, Committee $committee, CommitteeMeeting $meeting): void
    {
        abort_unless($meeting->committee_id === $committee->id, 404);
        abort_unless($this->access->canManageMeetings($request->user(), $committee), 403);
    }

    /** Head + roster, de-duplicated, active accounts only. */
    private function memberIds(Committee $committee)
    {
        return $committee->members()->pluck('users.id')
            ->when($committee->head_id, fn ($c) => $c->push($committee->head_id))
            ->map(fn ($id) => (int) $id)->unique()->values()
            ->pipe(fn ($ids) => User::whereIn('id', $ids)->where('status', '<>', 'inactive')->pluck('id')->map(fn ($i) => (int) $i)->values());
    }

    private function notify($userIds, Committee $committee, CommitteeMeeting $meeting, string $status): void
    {
        User::whereIn('id', $userIds)->get()->each(function (User $u) use ($committee, $meeting, $status) {
            try {
                NotificationService::notifyUser($u, 'Committee Meeting', $committee->name, $status . ' — ' . $meeting->scheduled_at->format('M j, g:i A'), route('pm-committees.show', ['committee' => $committee->id, 'tab' => 'meetings']));
            } catch (\Throwable $e) {
                logger()->warning('Committee meeting notice failed', ['user_id' => $u->id, 'error' => $e->getMessage()]);
            }
        });
    }
}
