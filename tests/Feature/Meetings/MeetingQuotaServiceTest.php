<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\Role;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use App\Services\Meetings\MeetingQuotaException;
use App\Services\Meetings\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingQuotaServiceTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private MeetingQuotaService $quota;

    protected function setUp(): void
    {
        parent::setUp();
        $this->quota = app(MeetingQuotaService::class);
    }

    private function meeting(User $u, int $billable, array $extra = []): Meeting
    {
        return Meeting::create(array_merge([
            'organizer_id' => $u->id, 'title' => 'T', 'status' => 'processing', 'started_at' => now(),
            'billable_minutes' => $billable,
        ], $extra));
    }

    public function test_usage_counts_only_the_month_and_timezone_boundaries_hold(): void
    {
        $u = $this->recorder();
        $at = Carbon::parse('2026-10-15 12:00', 'Asia/Manila');
        $this->meeting($u, 10, ['charged_minutes' => 10, 'transcribe_started_at' => Carbon::parse('2026-09-30 23:59:59', 'Asia/Manila')]);
        $this->meeting($u, 20, ['charged_minutes' => 20, 'transcribe_started_at' => Carbon::parse('2026-10-01 00:00:00', 'Asia/Manila')]);
        $this->meeting($u, 30, ['charged_minutes' => 30, 'transcribe_started_at' => Carbon::parse('2026-10-31 23:59:59', 'Asia/Manila')]);
        $this->meeting($u, 40, ['charged_minutes' => 40, 'transcribe_started_at' => Carbon::parse('2026-11-01 00:00:00', 'Asia/Manila')]);
        $this->meeting($this->recorder(), 5, ['charged_minutes' => 5, 'transcribe_started_at' => Carbon::parse('2026-10-10', 'Asia/Manila')]);

        $this->assertSame(55, $this->quota->usedInMonth(null, $at));
        $this->assertSame(50, $this->quota->usedInMonth($u->id, $at));
    }

    public function test_archived_meetings_still_count_and_released_ones_do_not(): void
    {
        $u = $this->recorder();
        $a = $this->meeting($u, 30, ['charged_minutes' => 30, 'transcribe_started_at' => now(), 'archived_at' => now()]);
        $b = $this->meeting($u, 20, ['charged_minutes' => 20, 'transcribe_started_at' => now()]);
        $this->assertSame(50, $this->quota->usedInMonth());

        $this->quota->release($b);
        $this->assertSame(30, $this->quota->usedInMonth());
    }

    public function test_remaining_and_allowed_minutes(): void
    {
        $u = $this->recorder();
        MeetingSetting::current()->update(['user_monthly_minutes' => 100, 'campus_monthly_minutes' => 1000, 'per_meeting_max_minutes' => 60]);
        $this->meeting($u, 70, ['charged_minutes' => 70, 'transcribe_started_at' => now()]);

        $this->assertSame(['user' => 30, 'campus' => 930, 'per_meeting' => 60], $this->quota->remaining($u));
        $this->assertSame(30, $this->quota->allowedMinutes($u));
        $this->assertSame(60, $this->quota->allowedMinutes($this->budgetAdmin()));   // overrides: only the per-meeting cap applies
    }

    public function test_charge_refuses_over_user_campus_and_per_meeting_limits(): void
    {
        $u = $this->recorder();
        MeetingSetting::current()->update(['user_monthly_minutes' => 100, 'campus_monthly_minutes' => 150, 'per_meeting_max_minutes' => 90]);

        $tooLong = $this->meeting($u, 95);
        $this->assertReason('per_meeting', fn () => $this->quota->charge($tooLong));

        $this->quota->charge($this->meeting($u, 80));                       // user used 80 of 100
        $this->assertReason('user_quota', fn () => $this->quota->charge($this->meeting($u, 30)));

        $other = $this->recorder();
        $this->quota->charge($this->meeting($other, 70));                   // campus used 150 of 150
        $this->assertReason('campus_quota', fn () => $this->quota->charge($this->meeting($this->recorder(), 1)));
    }

    private function assertReason(string $reason, \Closure $fn): void
    {
        try {
            $fn();
            $this->fail('expected MeetingQuotaException');
        } catch (MeetingQuotaException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertNotSame('', $e->getMessage());
        }
    }

    public function test_override_bypasses_user_and_campus_quota_but_is_still_counted(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 10, 'campus_monthly_minutes' => 10, 'per_meeting_max_minutes' => 30]);
        $admin = $this->budgetAdmin();
        $m = $this->meeting($admin, 120);

        $this->quota->charge($m, true);

        $this->assertSame(120, $m->fresh()->charged_minutes);
        $this->assertNotNull($m->fresh()->transcribe_started_at);
        $this->assertSame(120, $this->quota->usedInMonth());
    }

    public function test_alerts_fire_once_per_threshold_to_budget_managers(): void
    {
        Notification::fake();
        MeetingSetting::current()->update(['campus_monthly_minutes' => 100, 'user_monthly_minutes' => 1000, 'per_meeting_max_minutes' => 240]);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $manager = $this->userWithPermissions(['meetings.settings.manage']);
        $plain = $this->recorder();

        $this->quota->charge($this->meeting($plain, 79));
        Notification::assertNothingSent();

        $this->quota->charge($this->meeting($plain, 2));                    // 81 %
        Notification::assertSentTo($admin, RequestStatusNotification::class);
        Notification::assertSentTo($manager, RequestStatusNotification::class);
        Notification::assertNotSentTo($plain, RequestStatusNotification::class);

        $this->quota->charge($this->meeting($plain, 3));                    // 84 % — no repeat of the 80 % alert
        Notification::assertSentToTimes($admin, RequestStatusNotification::class, 1);

        $this->quota->charge($this->meeting($plain, 20), true);             // 104 % — the 100 % alert
        Notification::assertSentToTimes($admin, RequestStatusNotification::class, 2);
    }

    public function test_a_failing_alert_never_breaks_the_charge_and_is_retried_later(): void
    {
        MeetingSetting::current()->update(['campus_monthly_minutes' => 100, 'user_monthly_minutes' => 1000, 'per_meeting_max_minutes' => 240]);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->mock(\Illuminate\Contracts\Notifications\Dispatcher::class, fn ($m) => $m->shouldReceive('send')->andThrow(new \RuntimeException('redis down')));
        $m = $this->meeting($this->recorder(), 90);

        $this->quota->charge($m);                                           // must not throw

        $this->assertSame(90, $m->fresh()->charged_minutes);
        $this->assertSame(0, \App\Models\Meetings\MeetingUsageAlert::count());   // forgotten, so the next charge tries again
    }

    public function test_a_meeting_does_not_count_its_own_charge_against_the_quota(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 60, 'campus_monthly_minutes' => 60]);
        $u = $this->recorder();
        $m = $this->meeting($u, 50);

        $this->quota->charge($m);
        $this->quota->charge($m);        // a double confirm / retry must be idempotent, not "50 + 50 > 60"

        $this->assertSame(50, $m->fresh()->charged_minutes);
        $this->assertSame(50, $this->quota->usedInMonth());
    }
}
