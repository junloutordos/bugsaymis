<?php

namespace Tests\Feature\Digests\Blocks;

use App\Models\User;
use App\Services\Digest\Blocks\CalendarBlock;
use App\Services\PersonalDashboardService;
use Carbon\Carbon;
use Mockery;

class CalendarBlockTest extends BlockTestCase
{
    private function source(array $events, ?callable $assertRange = null): void
    {
        $mock = Mockery::mock(PersonalDashboardService::class);
        $mock->shouldReceive('calendarEvents')->andReturnUsing(function ($user, $start, $end) use ($events, $assertRange) {
            if ($assertRange) {
                $assertRange($start, $end);
            }

            return $events;
        });
        $this->app->instance(PersonalDashboardService::class, $mock);
    }

    public function test_returns_null_when_no_upcoming_events(): void
    {
        $this->source([]);

        $this->assertNull((new CalendarBlock())->build(User::factory()->create(), $this->period(), 'weekly'));
    }

    public function test_lists_upcoming_unmuted_events_soonest_first_and_skips_muted(): void
    {
        Carbon::setTestNow('2026-12-07 07:00:00');
        $this->source([
            ['title' => 'Faculty meeting', 'start' => '2026-12-10', 'muted' => false, 'type' => 'activity', 'url' => 'https://x.test/a'],
            ['title' => 'Cancelled trip', 'start' => '2026-12-08', 'muted' => true, 'type' => 'travel', 'url' => null],
            ['title' => 'Leave', 'start' => '2026-12-09', 'muted' => false, 'type' => 'leave', 'url' => null],
        ]);

        $data = (new CalendarBlock())->build(User::factory()->create(), $this->period(), 'weekly');

        $this->assertSame(2, $data['count']);
        $this->assertSame(['Leave', 'Faculty meeting'], array_column($data['items'], 'title'));
        $this->assertSame('Wed 9 Dec', $data['items'][0]['meta']);
        $this->assertSame('https://x.test/a', $data['items'][1]['url']);
        $this->assertSame(route('dashboard'), $data['items'][0]['url'], 'falls back to the dashboard when an event has no link');
    }

    public function test_window_length_follows_the_cadence(): void
    {
        Carbon::setTestNow('2026-12-07 07:00:00');
        $ends = [];
        $this->source([], function ($start, $end) use (&$ends) { $ends[] = $end->toDateString(); });

        $block = new CalendarBlock();
        $user = User::factory()->create();
        foreach (['daily', 'weekly', 'monthly'] as $type) {
            $block->build($user, $this->period(), $type);
        }

        $this->assertSame(['2026-12-09', '2026-12-14', '2027-01-06'], $ends); // +2 days, +7 days, +30 days
    }

    public function test_the_morning_briefing_splits_today_from_the_next_two_days(): void
    {
        Carbon::setTestNow('2026-12-09 15:00:00');   // "view in browser" two days later still shows Monday's briefing
        $this->source([
            ['title' => 'Training (day 2)', 'start' => '2026-12-06', 'end' => '2026-12-08', 'muted' => false, 'url' => null],
            ['title' => 'Yesterday only', 'start' => '2026-12-06', 'end' => '2026-12-07', 'muted' => false, 'url' => null],
            ['title' => 'Faculty meeting', 'start' => '2026-12-07', 'end' => null, 'muted' => false, 'url' => null],
            ['title' => 'Document due', 'start' => '2026-12-09', 'end' => null, 'muted' => false, 'url' => null],
        ]);

        $data = (new CalendarBlock())->build(User::factory()->create(), $this->period('2026-12-04', '2026-12-06'), 'daily');

        $this->assertSame(2, $data['today_count']);
        $this->assertSame(['Today', 'Next two days'], array_column($data['groups'], 'label'));
        $this->assertSame(['Training (day 2)', 'Faculty meeting'], array_column($data['groups'][0]['items'], 'title'));
        $this->assertSame(['Document due'], array_column($data['groups'][1]['items'], 'title'));
    }
}
