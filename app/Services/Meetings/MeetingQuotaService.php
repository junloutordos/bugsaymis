<?php

namespace App\Services\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\Meetings\MeetingUsageAlert;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** The minutes ledger: every transcription is charged to its organizer and to the campus budget for the month. */
class MeetingQuotaService
{
    public function usedInMonth(?int $userId = null, ?CarbonInterface $at = null): int
    {
        $at = $at ? $at->copy() : now();
        $q = Meeting::where('charged_minutes', '>', 0)
            ->whereBetween('transcribe_started_at', [$at->copy()->startOfMonth(), $at->copy()->endOfMonth()]);
        if ($userId !== null) {
            $q->where('organizer_id', $userId);
        }

        return (int) $q->sum('charged_minutes');
    }

    /** Budget managers (and Administrators) are not blocked by the user/campus quotas; their minutes still count. */
    public function overrides(User $user): bool
    {
        return $user->hasPermission('meetings.settings.manage');
    }

    /** @return array{user:int,campus:int,per_meeting:int} */
    public function remaining(User $user): array
    {
        $s = MeetingSetting::current();

        return [
            'user' => max(0, $s->user_monthly_minutes - $this->usedInMonth($user->id)),
            'campus' => max(0, $s->campus_monthly_minutes - $this->usedInMonth()),
            'per_meeting' => $s->per_meeting_max_minutes,
        ];
    }

    /** Minutes a NEW recording may use; 0 means the user may not start one. */
    public function allowedMinutes(User $user): int
    {
        $r = $this->remaining($user);

        return $this->overrides($user) ? $r['per_meeting'] : min($r['per_meeting'], $r['user'], $r['campus']);
    }

    /** @throws MeetingQuotaException */
    public function check(Meeting $meeting, bool $override): void
    {
        $s = MeetingSetting::current();
        $minutes = max(1, (int) $meeting->billable_minutes);

        if ($override) {
            return;
        }
        if ($minutes > $s->per_meeting_max_minutes) {
            throw new MeetingQuotaException('per_meeting', "This meeting is {$minutes} minutes, over the {$s->per_meeting_max_minutes}-minute limit per meeting. Ask an administrator to approve it.");
        }
        $own = $this->ownCharge($meeting);   // a repeated confirm/retry must not count the meeting against itself
        $userLeft = $s->user_monthly_minutes - ($this->usedInMonth($meeting->organizer_id) - $own);
        if ($minutes > $userLeft) {
            throw new MeetingQuotaException('user_quota', 'Your monthly transcription allowance is not enough for this meeting ('.max(0, $userLeft)." minutes left, {$minutes} needed). Ask an administrator to approve it.");
        }
        $campusLeft = $s->campus_monthly_minutes - ($this->usedInMonth() - $own);
        if ($minutes > $campusLeft) {
            throw new MeetingQuotaException('campus_quota', 'The campus transcription budget for this month is used up. Ask an administrator to approve it.');
        }
    }

    private function ownCharge(Meeting $meeting): int
    {
        return (int) Meeting::whereKey($meeting->id)->where('charged_minutes', '>', 0)
            ->whereBetween('transcribe_started_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->sum('charged_minutes');
    }

    /** Atomic: serialised on the settings row so simultaneous confirmations cannot overshoot the cap. */
    public function charge(Meeting $meeting, bool $override = false): void
    {
        MeetingSetting::current();   // create the row OUTSIDE the transaction
        DB::transaction(function () use ($meeting, $override) {
            // The locking read must be the FIRST statement. A plain read first would fix the REPEATABLE READ snapshot,
            // and the usage SUM below would then not see a charge another transaction committed while we waited.
            MeetingSetting::whereKey(1)->lockForUpdate()->first();
            $this->check($meeting, $override);
            Meeting::whereKey($meeting->id)->update([
                'charged_minutes' => max(1, (int) $meeting->billable_minutes),
                'transcribe_started_at' => now(),
            ]);
        });
        $meeting->refresh();
        try {
            $this->alert();                  // a failed notification must never undo or hide a successful charge
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** A failed Transcribe job is not billed, so its minutes go back to the budget. */
    public function release(Meeting $meeting): void
    {
        Meeting::whereKey($meeting->id)->update(['charged_minutes' => 0]);
    }

    private function alert(): void
    {
        $cap = MeetingSetting::current()->campus_monthly_minutes;
        $used = $this->usedInMonth();
        $period = now()->format('Y-m');

        foreach ([80, 100] as $threshold) {
            if ($used * 100 < $cap * $threshold) {
                continue;
            }
            $alert = MeetingUsageAlert::firstOrCreate(['period' => $period, 'threshold' => $threshold]);
            if (! $alert->wasRecentlyCreated) {
                continue;
            }
            try {
                $this->notifyManagers($threshold, $used, $cap);
            } catch (\Throwable $e) {
                $alert->delete();            // forget it, so the next charge tries again
                report($e);
            }
        }
    }

    private function notifyManagers(int $threshold, int $used, int $cap): void
    {
        $managers = User::whereHas('roles', fn ($r) => $r->where('name', 'Administrator')
            ->orWhereHas('permissions', fn ($p) => $p->where('name', 'meetings.settings.manage')))->get();
        foreach ($managers as $m) {
            $m->notify(new RequestStatusNotification(
                'Meetings budget',
                'Transcription usage',
                "Campus usage reached {$threshold}% ({$used} of {$cap} minutes) this month",
                url('/meetings/usage'),
            ));
        }
    }
}
