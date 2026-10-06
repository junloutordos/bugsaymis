<?php

namespace App\Services\TeacherEvaluation;

use App\Mail\TeacherEvaluationPlanApprovedMail;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\PlanAction;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Section;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class PlanService
{
    public function __construct(private FollowUpService $followUp, private ResultService $results) {}

    // ── Actions (draft only, the plan's AUH) ────────────────────────────────

    public function addAction(ImprovementPlan $plan, User $by, array $data): PlanAction
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['draft']);

        return $plan->actions()->create($this->clean($data));
    }

    public function updateAction(ImprovementPlan $plan, User $by, int $actionId, array $data): PlanAction
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['draft']);
        $action = $plan->actions()->findOrFail($actionId);
        $action->update($this->clean($data));

        return $action->fresh();
    }

    public function removeAction(ImprovementPlan $plan, User $by, int $actionId): void
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['draft']);
        $plan->actions()->findOrFail($actionId)->delete();
    }

    // ── Sign-off chain ──────────────────────────────────────────────────────

    public function send(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['draft']);
        if (! $plan->actions()->exists()) {
            throw new \DomainException('Add at least one action before sending the plan.');
        }
        $plan->update(['status' => 'awaiting_teacher', 'return_note' => null]);
        $this->tell([$plan->teacher], $plan, 'Improvement plan sent for your agreement', "/my-evaluations/{$plan->period_id}");

        return $plan->fresh();
    }

    public function agree(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        $this->assertTeacher($plan, $by);
        $this->assertStatus($plan, ['awaiting_teacher']);
        $plan->update(['status' => 'awaiting_auh', 'teacher_agreed_at' => now()]);
        $this->tell($this->followUp->auhRecipients($this->auhId($plan)), $plan, 'The teacher agreed to the improvement plan', $this->auhUrl($plan));

        return $plan->fresh();
    }

    public function confirm(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['awaiting_auh']);
        $plan->update(['status' => 'awaiting_chief', 'auh_confirmed_at' => now(), 'auh_confirmed_by' => $by->id]);
        $this->tell($this->followUp->chiefs(), $plan, 'An improvement plan awaits your approval', "/cid/teacher-evaluations/{$plan->period_id}");

        return $plan->fresh();
    }

    public function approve(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        $this->assertChief($plan, $by);
        $this->assertStatus($plan, ['awaiting_chief']);
        $plan->update(['status' => 'approved', 'chief_approved_at' => now(), 'chief_approved_by' => $by->id]);

        $plan->loadMissing('teacher');
        $recipients = collect([$plan->teacher])->merge($this->followUp->auhRecipients($this->auhId($plan)))->unique('id');
        $this->tell($recipients, $plan, 'Improvement plan approved', "/my-evaluations/{$plan->period_id}");
        foreach ($recipients as $user) {
            if ($user->email) {
                try {
                    Mail::to($user->email)->send(new TeacherEvaluationPlanApprovedMail($plan->fresh(), $user));
                } catch (\Throwable $e) {
                    logger()->error('Plan approved email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }

        return $plan->fresh();
    }

    public function returnToDraft(ImprovementPlan $plan, User $by, string $note): ImprovementPlan
    {
        $this->assertStatus($plan, ['awaiting_teacher', 'awaiting_auh', 'awaiting_chief']);
        match ($plan->status) {
            'awaiting_teacher' => $this->assertTeacher($plan, $by),
            'awaiting_auh' => $this->assertAuh($plan, $by),
            'awaiting_chief' => $this->assertChief($plan, $by),
        };
        $note = trim($note);
        if ($note === '') {
            throw new \DomainException('Write a note explaining what needs to change.');
        }

        $plan->update([
            'status' => 'draft', 'return_note' => mb_substr($note, 0, 2000),
            'teacher_agreed_at' => null, 'auh_confirmed_at' => null, 'auh_confirmed_by' => null,
            'chief_approved_at' => null, 'chief_approved_by' => null,
        ]);
        $plan->loadMissing('teacher');
        $this->tell($this->followUp->auhRecipients($this->auhId($plan)), $plan, 'An improvement plan was returned to draft', $this->auhUrl($plan));

        return $plan->fresh();
    }

    public function complete(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        if (! $this->followUp->actsAsAuh($by, $this->auhId($plan)) && ! $this->followUp->isChief($by)) {
            throw new PlanForbiddenException('Only the Academic Unit Head or the CID Chief can complete a plan.');
        }
        $this->assertStatus($plan, ['approved']);
        if ($plan->actions()->whereIn('status', ['pending', 'in_progress'])->exists()) {
            throw new \DomainException('Every action must be done or dropped before the plan is completed.');
        }
        $plan->update(['status' => 'completed', 'completed_at' => now()]);

        return $plan->fresh();
    }

    public function updateProgress(ImprovementPlan $plan, User $by, int $actionId, ?string $status, ?string $note): PlanAction
    {
        if ((int) $plan->teacher_id !== (int) $by->id
            && ! $this->followUp->actsAsAuh($by, $this->auhId($plan))
            && ! $by->hasPermission('cid.teacher-eval.manage')) {
            throw new PlanForbiddenException('You cannot update this plan.');
        }
        $this->assertStatus($plan, ['approved']);

        $action = $plan->actions()->findOrFail($actionId);
        $data = ['updated_by' => $by->id];
        if ($status !== null) {
            if (! in_array($status, ['pending', 'in_progress', 'done', 'dropped'], true)) {
                throw new \DomainException('Unknown action status.');
            }
            $data['status'] = $status;
            $data['completed_at'] = $status === 'done' ? now() : null;
        }
        if ($note !== null) {
            $note = trim($note);
            $data['progress_note'] = $note === '' ? null : mb_substr($note, 0, 1000);
        }
        $action->update($data);

        return $action->fresh();
    }

    // ── Suggestions ─────────────────────────────────────────────────────────

    /** @return array<int, array{section_id:int, title:string, mean:float}> the two lowest-rated sections */
    public function suggestedFocus(ImprovementPlan $plan): array
    {
        $means = $this->results->rollup(
            Result::where('period_id', $plan->period_id)->where('teacher_id', $plan->teacher_id)->get()
        )['sections'];
        $plan->loadMissing('period');
        $titles = Section::where('form_id', $plan->period->form_id)->pluck('title', 'id');

        return collect($means)->filter(fn ($m) => $m !== null)->sort()->take(2)
            ->map(fn ($m, $id) => ['section_id' => (int) $id, 'title' => (string) ($titles[$id] ?? ''), 'mean' => round((float) $m, 2)])
            ->values()->all();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function auhId(ImprovementPlan $plan): ?int
    {
        return $plan->auh_id ? (int) $plan->auh_id : null;
    }

    private function auhUrl(ImprovementPlan $plan): string
    {
        return $plan->auh_id ? "/unit-evaluations/{$plan->period_id}" : "/cid/teacher-evaluations/{$plan->period_id}";
    }

    private function assertAuh(ImprovementPlan $plan, User $by): void
    {
        if (! $this->followUp->actsAsAuh($by, $this->auhId($plan))) {
            throw new PlanForbiddenException("Only the teacher's Academic Unit Head can do this.");
        }
    }

    private function assertTeacher(ImprovementPlan $plan, User $by): void
    {
        if ((int) $plan->teacher_id !== (int) $by->id) {
            throw new PlanForbiddenException('Only the teacher can do this.');
        }
    }

    private function assertChief(ImprovementPlan $plan, User $by): void
    {
        if (! $this->followUp->isChief($by)) {
            throw new PlanForbiddenException('Only the CID Chief can do this.');
        }
        if ($by->hasAnyRole(['Administrator'])) {
            return;
        }
        if ((int) $plan->teacher_id === (int) $by->id) {
            throw new PlanForbiddenException('A plan you own must be approved by an Administrator.');
        }
        if ($plan->auh_id === null && (int) $plan->auh_confirmed_by === (int) $by->id && $plan->status === 'awaiting_chief') {
            throw new PlanForbiddenException('You confirmed this plan as Academic Unit Head; another approver is needed.');
        }
    }

    /** @param string[] $allowed */
    private function assertStatus(ImprovementPlan $plan, array $allowed): void
    {
        if (! in_array($plan->status, $allowed, true)) {
            throw new \DomainException('The plan is not at the right stage for this step.');
        }
    }

    private function clean(array $data): array
    {
        $focus = trim((string) ($data['focus'] ?? ''));
        $action = trim((string) ($data['action'] ?? ''));
        if ($focus === '' || $action === '') {
            throw new \DomainException('Each action needs a focus area and the action to take.');
        }
        $due = $data['due_date'] ?? null;
        if ($due !== null && $due !== '') {
            try {
                $due = Carbon::parse($due)->toDateString();
            } catch (\Throwable) {
                throw new \DomainException('The due date is not a valid date.');
            }
        } else {
            $due = null;
        }
        $timeline = isset($data['timeline']) ? trim((string) $data['timeline']) : '';

        return [
            'focus' => mb_substr($focus, 0, 200),
            'action' => mb_substr($action, 0, 2000),
            'timeline' => $timeline === '' ? null : mb_substr($timeline, 0, 160),
            'due_date' => $due,
            'section_id' => isset($data['section_id']) && $data['section_id'] !== '' ? (int) $data['section_id'] : null,
        ];
    }

    /** @param iterable<User> $users */
    private function tell(iterable $users, ImprovementPlan $plan, string $status, string $path): void
    {
        $plan->loadMissing(['period', 'teacher']);
        foreach ($users as $user) {
            NotificationService::notifyUser($user, 'Improvement Plan', $plan->teacher->name.' — '.$plan->period->name, $status, url($path));
        }
    }
}
