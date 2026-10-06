<?php

namespace App\Services\TeacherEvaluation;

use App\Mail\TeacherEvaluationConferenceScheduledMail;
use App\Models\TeacherEvaluation\Conference;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class ConferenceService
{
    public function __construct(private FollowUpService $followUp) {}

    public function schedule(Conference $c, User $by, string $at, ?string $venue): Conference
    {
        if (! in_array($c->status, ['to_schedule', 'scheduled', 'cancelled'], true)) {
            throw new \DomainException('A conference that was held cannot be rescheduled.');
        }
        $c->update([
            'status' => 'scheduled',
            'scheduled_at' => Carbon::parse($at),
            'venue' => $venue !== null && trim($venue) !== '' ? mb_substr(trim($venue), 0, 160) : null,
        ]);
        $this->announce($c->fresh());

        return $c->fresh();
    }

    public function record(Conference $c, User $by, ?string $notes, ?string $heldAt = null): Conference
    {
        if ($c->status !== 'scheduled') {
            throw new \DomainException('Schedule the conference before recording it.');
        }
        $c->update([
            'status' => 'held',
            'held_at' => $heldAt ? Carbon::parse($heldAt) : now(),
            'conducted_by' => $by->id,
            'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
        ]);

        return $c->fresh();
    }

    public function cancel(Conference $c): Conference
    {
        if (! in_array($c->status, ['to_schedule', 'scheduled'], true)) {
            throw new \DomainException('Only a conference that has not been held can be cancelled.');
        }
        $c->update(['status' => 'cancelled', 'scheduled_at' => null]);

        return $c->fresh();
    }

    public function acknowledge(Conference $c, User $teacher, ?string $comment): Conference
    {
        if ((int) $c->teacher_id !== (int) $teacher->id) {
            throw new PlanForbiddenException('This is not your conference.');
        }
        if ($c->status !== 'held') {
            throw new \DomainException('The conference has not been held yet.');
        }
        $comment = $comment !== null ? trim($comment) : '';
        $c->update(['teacher_ack_at' => now(), 'teacher_comment' => $comment === '' ? null : mb_substr($comment, 0, 2000)]);

        return $c->fresh();
    }

    /** Notes are confidential: the involved teacher, that teacher's AUH, and the CID only. */
    public function canViewNotes(Conference $c, User $user): bool
    {
        return (int) $c->teacher_id === (int) $user->id
            || $user->hasPermission('cid.teacher-eval.manage')
            || $this->followUp->actsAsAuh($user, $c->auh_id ? (int) $c->auh_id : null);
    }

    public function notesFor(Conference $c, User $user): ?string
    {
        if (! $this->canViewNotes($c, $user)) {
            return null;
        }
        AuditLogger::log([
            'action' => 'teacher_eval.conference.notes_view', 'auditable_type' => Conference::class, 'auditable_id' => $c->id,
        ]);

        return $c->notes;
    }

    private function announce(Conference $c): void
    {
        $c->loadMissing(['period', 'teacher']);
        $when = $c->scheduled_at->format('F j, Y g:i A');
        $targets = collect([[$c->teacher, "/my-evaluations/{$c->period_id}"]]);
        foreach ($this->followUp->auhRecipients($c->auh_id ? (int) $c->auh_id : null) as $auh) {
            $targets->push([$auh, $c->auh_id ? "/unit-evaluations/{$c->period_id}" : "/cid/teacher-evaluations/{$c->period_id}"]);
        }

        foreach ($targets as [$user, $path]) {
            NotificationService::notifyUser($user, 'Conference', $c->period->name, "Conference scheduled for {$when}", url($path), $c->venue);
            if ($user->email) {
                try {
                    Mail::to($user->email)->send(new TeacherEvaluationConferenceScheduledMail($c, $user));
                } catch (\Throwable $e) {
                    logger()->error('Conference email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }
    }
}
