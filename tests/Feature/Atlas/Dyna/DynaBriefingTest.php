<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaUserSetting;
use App\Models\Calendar\CalendarEvent;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\Atlas\Dyna\DynaBriefing;
use App\Services\HR\DtrSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

class DynaBriefingTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['name' => 'Ana Santos']);
    }

    private function briefing(): DynaBriefing
    {
        return app(DynaBriefing::class);
    }

    private function fakeApprovals(int $count): void
    {
        $this->app->bind(ApprovalInboxService::class, fn () => new class($count) {
            public function __construct(private int $n) {}
            public function totalPendingCount(): int { return $this->n; }
        });
    }

    public function test_nothing_pending_means_no_signals_and_no_briefing(): void
    {
        $this->fakeApprovals(0);
        $user = $this->user();

        $out = $this->briefing()->for($user);

        $this->assertSame([], $out['signals']);
        $this->assertFalse($this->briefing()->visibleTo($user));
    }

    public function test_pending_approvals_are_counted_with_singular_and_plural_wording(): void
    {
        $user = $this->user();

        $this->fakeApprovals(1);
        $one = $this->briefing()->for($user)['signals'][0];
        $this->assertSame('approvals', $one['key']);
        $this->assertSame('You have 1 item waiting for your approval.', $one['text']);
        $this->assertSame(route('approvals.inbox'), $one['url']);

        $this->fakeApprovals(4);
        $this->assertSame('You have 4 items waiting for your approval.', $this->briefing()->for($user)['signals'][0]['text']);
    }

    public function test_a_dtr_that_is_due_soon_or_overdue_is_flagged_with_the_right_wording(): void
    {
        $this->fakeApprovals(0);
        $user = $this->user();
        $dtr = Mockery::mock(DtrSubmissionService::class);
        $dtr->shouldReceive('nextPeriod')->andReturn(['from' => Carbon::parse('2026-11-01'), 'to' => Carbon::parse('2026-11-30'), 'group' => 'plantilla']);
        $this->app->instance(DtrSubmissionService::class, $dtr);

        $dtr->shouldReceive('dueDate')->once()->andReturn(Carbon::parse('2026-11-17'));
        $this->travelTo(Carbon::parse('2026-11-15 08:00', 'Asia/Manila'));
        $soon = $this->briefing()->for($user)['signals'][0];
        $this->assertSame('dtr', $soon['key']);
        $this->assertSame('Your DTR for November 2026 is due on November 17, 2026.', $soon['text']);

        $dtr->shouldReceive('dueDate')->once()->andReturn(Carbon::parse('2026-11-10'));
        $this->assertSame('Your DTR for November 2026 is overdue since November 10, 2026.', $this->briefing()->for($user)['signals'][0]['text']);

        $dtr->shouldReceive('dueDate')->once()->andReturn(Carbon::parse('2026-11-25'));
        $this->assertSame([], $this->briefing()->for($user)['signals']); // not due for over 3 days
    }

    public function test_todays_calendar_is_summarised_starting_with_the_first_event(): void
    {
        $this->fakeApprovals(0);
        $user = $this->user();
        $this->travelTo(Carbon::parse('2026-11-16 07:00', 'Asia/Manila'));
        CalendarEvent::create(['user_id' => $user->id, 'title' => 'Faculty meeting', 'starts_at' => Carbon::parse('2026-11-16 14:00', 'Asia/Manila'), 'ends_at' => Carbon::parse('2026-11-16 15:00', 'Asia/Manila'), 'all_day' => false, 'color' => 'indigo', 'source' => 'atlas', 'sync_status' => 'local_only']);
        CalendarEvent::create(['user_id' => $user->id, 'title' => 'Evening class', 'starts_at' => Carbon::parse('2026-11-16 18:00', 'Asia/Manila'), 'ends_at' => Carbon::parse('2026-11-16 19:00', 'Asia/Manila'), 'all_day' => false, 'color' => 'indigo', 'source' => 'atlas', 'sync_status' => 'local_only']);

        $signal = $this->briefing()->for($user)['signals'][0];

        $this->assertSame('calendar', $signal['key']);
        $this->assertSame('You have 2 events today, starting with Faculty meeting at 2:00 PM.', $signal['text']);
    }

    public function test_a_failing_source_is_skipped_and_the_others_remain(): void
    {
        $user = $this->user();
        $this->app->bind(ApprovalInboxService::class, fn () => throw new \RuntimeException('inbox down'));
        $this->travelTo(Carbon::parse('2026-11-16 07:00', 'Asia/Manila'));
        CalendarEvent::create(['user_id' => $user->id, 'title' => 'Standup', 'starts_at' => Carbon::parse('2026-11-16 09:00', 'Asia/Manila'), 'ends_at' => Carbon::parse('2026-11-16 09:30', 'Asia/Manila'), 'all_day' => false, 'color' => 'indigo', 'source' => 'atlas', 'sync_status' => 'local_only']);

        $keys = array_column($this->briefing()->for($user)['signals'], 'key');

        $this->assertSame(['calendar'], $keys);
    }

    public function test_greeting_follows_manila_time_and_uses_the_first_name(): void
    {
        $this->fakeApprovals(0);
        $user = $this->user();

        $this->travelTo(Carbon::parse('2026-11-16 07:00', 'Asia/Manila'));
        $this->assertSame('Good morning, Ana.', $this->briefing()->for($user)['greeting']);
        $this->travelTo(Carbon::parse('2026-11-16 13:00', 'Asia/Manila'));
        $this->assertSame('Good afternoon, Ana.', $this->briefing()->for($user)['greeting']);
        $this->travelTo(Carbon::parse('2026-11-16 19:00', 'Asia/Manila'));
        $this->assertSame('Good evening, Ana.', $this->briefing()->for($user)['greeting']);
    }

    public function test_opting_out_or_having_seen_it_today_hides_the_briefing_and_it_returns_tomorrow(): void
    {
        $this->fakeApprovals(2);
        $user = $this->user();
        $this->travelTo(Carbon::parse('2026-11-16 08:00', 'Asia/Manila'));
        $this->assertTrue($this->briefing()->visibleTo($user));

        $setting = DynaUserSetting::create(['user_id' => $user->id, 'briefing_seen_on' => '2026-11-16']);
        $this->assertFalse($this->briefing()->visibleTo($user->fresh()));

        $this->travelTo(Carbon::parse('2026-11-17 08:00', 'Asia/Manila'));
        $this->assertTrue($this->briefing()->visibleTo($user->fresh()));

        $setting->update(['briefing_enabled' => false]);
        $this->assertFalse($this->briefing()->visibleTo($user->fresh()));
    }
}
