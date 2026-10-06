<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\PlanAction;
use App\Models\TeacherEvaluation\ReminderRun;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Nightly, in-app only. Idempotent per row through last_reminded_on; never touches updated_at. */
class ReminderService
{
    private const STALE_AFTER_DAYS = 7;
    private const STALE_HEARTBEAT_HOURS = 36;

    public function __construct(private FollowUpService $followUp) {}

    public function run(?\Carbon\CarbonInterface $now = null): int
    {
        $now = Carbon::instance($now ?? now());
        $today = $now->copy()->startOfDay();
        $sent = $this->actions($today) + $this->conferences($today) + $this->stalledPlans($now, $today);

        ReminderRun::create(['ran_at' => $now, 'sent_count' => $sent]);

        return $sent;
    }

    public function lastRun(): ?ReminderRun
    {
        return ReminderRun::orderByDesc('id')->first();
    }

    public function isStale(?\Carbon\CarbonInterface $now = null): bool
    {
        $last = $this->lastRun();

        return $last === null || $last->ran_at->lt(Carbon::instance($now ?? now())->subHours(self::STALE_HEARTBEAT_HOURS));
    }

    private function actions(Carbon $today): int
    {
        $sent = 0;
        $actions = PlanAction::with(['plan.teacher', 'plan.period'])
            ->whereHas('plan', fn ($q) => $q->where('status', 'approved'))
            ->whereIn('status', ['pending', 'in_progress'])->whereNotNull('due_date')->get();

        foreach ($actions as $action) {
            $due = Carbon::parse($action->due_date)->startOfDay();
            $last = $action->last_reminded_on ? Carbon::parse($action->last_reminded_on)->startOfDay() : null;

            if ($due->lt($today)) {
                $send = $last === null || $last->lte($due) || $last->lte($today->copy()->subDays(self::STALE_AFTER_DAYS));
                $text = "Overdue: {$action->action} (was due {$due->format('F j, Y')})";
            } elseif ($due->lte($today->copy()->addDays(3))) {
                $send = $last === null;
                $text = "Due {$due->format('F j')}: {$action->action}";
            } else {
                continue;
            }
            if (! $send) {
                continue;
            }

            $plan = $action->plan;
            $sent += $this->tell(
                collect([$plan->teacher])->merge($this->followUp->auhRecipients($plan->auh_id ? (int) $plan->auh_id : null)),
                $plan->teacher->name.' — '.$plan->period->name, $text, "/my-evaluations/{$plan->period_id}",
            );
            $this->mark($action, $today);
        }

        return $sent;
    }

    private function conferences(Carbon $today): int
    {
        $sent = 0;
        $tomorrow = $today->copy()->addDay()->toDateString();
        $conferences = Conference::with(['teacher', 'period'])->where('status', 'scheduled')
            ->whereDate('scheduled_at', $tomorrow)->get();

        foreach ($conferences as $c) {
            if ($c->last_reminded_on && Carbon::parse($c->last_reminded_on)->startOfDay()->gte($today)) {
                continue;
            }
            $recipients = collect([$c->teacher])
                ->merge($this->followUp->auhRecipients($c->auh_id ? (int) $c->auh_id : null))
                ->merge($this->followUp->chiefs());
            $sent += $this->tell($recipients, $c->teacher->name.' — '.$c->period->name,
                'Evaluation conference tomorrow at '.$c->scheduled_at->format('g:i A').($c->venue ? " — {$c->venue}" : ''),
                "/my-evaluations/{$c->period_id}");
            $this->mark($c, $today);
        }

        return $sent;
    }

    private function stalledPlans(Carbon $now, Carbon $today): int
    {
        $sent = 0;
        $plans = ImprovementPlan::with(['teacher', 'period'])
            ->whereIn('status', ['draft', 'awaiting_teacher', 'awaiting_auh', 'awaiting_chief'])
            ->where('updated_at', '<=', $now->copy()->subDays(self::STALE_AFTER_DAYS))->get();

        foreach ($plans as $plan) {
            $last = $plan->last_reminded_on ? Carbon::parse($plan->last_reminded_on)->startOfDay() : null;
            if ($last !== null && $last->gt($today->copy()->subDays(self::STALE_AFTER_DAYS))) {
                continue;
            }
            $auhId = $plan->auh_id ? (int) $plan->auh_id : null;
            [$who, $path] = match ($plan->status) {
                'awaiting_teacher' => [collect([$plan->teacher]), "/my-evaluations/{$plan->period_id}"],
                'awaiting_chief' => [$this->followUp->chiefs(), "/cid/teacher-evaluations/{$plan->period_id}"],
                default => [$this->followUp->auhRecipients($auhId), $auhId ? "/unit-evaluations/{$plan->period_id}" : "/cid/teacher-evaluations/{$plan->period_id}"],
            };
            $sent += $this->tell($who, $plan->teacher->name.' — '.$plan->period->name, 'An improvement plan has been waiting a week for your action', $path);
            $this->mark($plan, $today);
        }

        return $sent;
    }

    /** @param iterable<User> $users */
    private function tell(iterable $users, string $reference, string $text, string $path): int
    {
        $count = 0;
        foreach (Collection::make($users)->filter()->unique('id') as $user) {
            if ($user->status === 'inactive') {
                continue;
            }
            NotificationService::notifyUser($user, 'Improvement Plan Reminder', $reference, $text, url($path));
            $count++;
        }

        return $count;
    }

    /** Direct query: stamping a reminder must not move updated_at (it drives the staleness clock). */
    private function mark(Model $model, Carbon $today): void
    {
        $model->newQuery()->whereKey($model->getKey())->toBase()->update(['last_reminded_on' => $today->toDateString()]);
    }
}
