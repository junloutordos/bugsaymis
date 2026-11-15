<?php

namespace App\Services\Atlas\Dyna;

use App\Models\Atlas\DynaUserSetting;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\Calendar\PersonalCalendarService;
use App\Services\HR\DtrSubmissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * What Dyna tells someone unasked when they start the day. Deterministic text from existing services (no model
 * call, so no cost and nothing to hallucinate); every source is about the person themself or what the approvals
 * inbox already scopes to them. A source that fails is skipped, never the whole briefing.
 */
class DynaBriefing
{
    private const DTR_SOON_DAYS = 3;

    /** @return array{greeting:string, signals:array<int, array{key:string,text:string,url:?string,label:?string}>} */
    public function for(User $user): array
    {
        $signals = [];
        foreach (['approvals', 'dtr', 'calendar'] as $source) {
            try {
                if ($signal = $this->{$source}($user)) {
                    $signals[] = $signal;
                }
            } catch (\Throwable $e) {
                Log::warning('Dyna briefing source failed', ['source' => $source, 'user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        return ['greeting' => $this->greeting($user), 'signals' => $signals];
    }

    public function enabled(User $user): bool
    {
        return DynaUserSetting::where('user_id', $user->id)->value('briefing_enabled') !== false;
    }

    /**
     * True when there is something to say, they have not opted out, and they have not already seen today's briefing.
     * Pass an already-built `for()` result to avoid gathering the signals twice.
     */
    public function visibleTo(User $user, ?array $briefing = null): bool
    {
        $setting = DynaUserSetting::where('user_id', $user->id)->first();

        if ($setting && ! $setting->briefing_enabled) {
            return false;
        }

        if ($setting?->briefing_seen_on && $setting->briefing_seen_on->toDateString() === $this->now()->toDateString()) {
            return false;
        }

        return ($briefing ?? $this->for($user))['signals'] !== [];
    }

    private function approvals(User $user): ?array
    {
        $count = app(ApprovalInboxService::class, ['user' => $user])->totalPendingCount();

        if ($count < 1) {
            return null;
        }

        return [
            'key' => 'approvals',
            'text' => 'You have '.$count.' '.($count === 1 ? 'item' : 'items').' waiting for your approval.',
            'url' => route('approvals.inbox'),
            'label' => 'Open approvals',
        ];
    }

    private function dtr(User $user): ?array
    {
        $service = app(DtrSubmissionService::class);
        $period = $service->nextPeriod($user);

        if (! $period) {
            return null;
        }

        $due = Carbon::parse($service->dueDate($user))->startOfDay();
        $today = $this->now()->startOfDay();

        if ($due->gt($today->copy()->addDays(self::DTR_SOON_DAYS))) {
            return null;
        }

        $label = Carbon::parse($period['from'])->format('F Y');

        return [
            'key' => 'dtr',
            'text' => $due->lt($today)
                ? "Your DTR for {$label} is overdue since ".$due->format('F j, Y').'.'
                : "Your DTR for {$label} is due on ".$due->format('F j, Y').'.',
            'url' => route('hr.dtr.index'),
            'label' => 'Open my DTR',
        ];
    }

    private function calendar(User $user): ?array
    {
        $now = $this->now();
        $events = app(PersonalCalendarService::class)->inRange($user, $now->copy()->startOfDay(), $now->copy()->endOfDay());

        if ($events->isEmpty()) {
            return null;
        }

        $first = $events->first();
        $count = $events->count();
        $when = $first->all_day ? '' : ' at '.$first->starts_at->copy()->setTimezone($now->getTimezone())->format('g:i A');

        return [
            'key' => 'calendar',
            'text' => 'You have '.$count.' '.($count === 1 ? 'event' : 'events').' today, starting with '.$first->title.$when.'.',
            'url' => route('calendar.index'),
            'label' => 'Open my calendar',
        ];
    }

    private function greeting(User $user): string
    {
        $hour = (int) $this->now()->format('G');
        $part = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
        $first = trim(explode(' ', trim((string) $user->name))[0] ?? '');

        return 'Good '.$part.($first !== '' ? ", {$first}." : '.');
    }

    /** Campus time, so "today" and the greeting match what people see on their clocks. */
    private function now(): Carbon
    {
        return now('Asia/Manila');
    }
}
