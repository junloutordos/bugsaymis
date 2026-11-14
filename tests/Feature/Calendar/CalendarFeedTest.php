<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar\CalendarEvent;
use App\Models\SchoolCalendarEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalendarFeedTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['account_type' => 'employee']);
    }

    private function make(array $attrs = [], ?User $owner = null): CalendarEvent
    {
        return CalendarEvent::create($attrs + [
            'user_id' => ($owner ?? $this->user)->id,
            'title' => 'Personal thing',
            'starts_at' => '2026-12-03 09:00:00',
            'ends_at' => '2026-12-03 10:00:00',
            'color' => 'blue',
        ]);
    }

    private function feed(string $start = '2026-12-01', string $end = '2026-12-31', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->getJson(route('calendar.events.index', ['start' => $start, 'end' => $end]));
    }

    public function test_feed_includes_atlas_and_personal_events(): void
    {
        SchoolCalendarEvent::create(['date' => '2026-12-08', 'event_type' => 'holiday', 'title' => 'Immaculate Conception', 'created_by' => $this->user->id]);
        $this->make();

        $events = collect($this->feed()->assertOk()->json());

        $this->assertTrue($events->contains(fn ($e) => $e['type'] === 'holiday' && str_contains($e['title'], 'Immaculate')));
        $personal = $events->firstWhere('type', 'personal');
        $this->assertSame('Personal thing', $personal['title']);
        $this->assertTrue($personal['editable']);
        $this->assertContains('cal-color-blue', $personal['className']);
    }

    public function test_atlas_items_are_not_editable(): void
    {
        SchoolCalendarEvent::create(['date' => '2026-12-08', 'event_type' => 'holiday', 'title' => 'Holiday', 'created_by' => $this->user->id]);

        $atlas = collect($this->feed()->json())->firstWhere('type', 'holiday');

        $this->assertFalse($atlas['editable'] ?? false);
    }

    public function test_all_day_event_renders_on_its_manila_day(): void
    {
        $this->make(['title' => 'Day off', 'all_day' => true, 'starts_at' => '2026-12-05 00:00:00', 'ends_at' => '2026-12-06 00:00:00']);

        $event = collect($this->feed()->json())->firstWhere('title', 'Day off');

        $this->assertTrue($event['allDay']);
        $this->assertSame('2026-12-05', $event['start']);
        $this->assertSame('2026-12-06', $event['end']);
    }

    public function test_timed_event_at_2330_manila_stays_on_that_date(): void
    {
        $this->make(['title' => 'Late', 'starts_at' => '2026-12-05 23:30:00', 'ends_at' => '2026-12-06 00:30:00']);

        $event = collect($this->feed()->json())->firstWhere('title', 'Late');

        $this->assertFalse($event['allDay']);
        $this->assertSame('2026-12-05T23:30:00+08:00', $event['start']);
    }

    public function test_feed_excludes_other_users_events(): void
    {
        $other = User::factory()->create(['account_type' => 'employee']);
        $this->make(['title' => 'Theirs'], $other);

        $titles = collect($this->feed()->json())->pluck('title');

        $this->assertNotContains('Theirs', $titles);
    }

    public function test_range_over_62_days_is_capped(): void
    {
        $this->make(['title' => 'Far', 'starts_at' => '2027-03-01 09:00:00', 'ends_at' => '2027-03-01 10:00:00']);

        $titles = collect($this->feed('2026-12-01', '2027-06-30')->assertOk()->json())->pluck('title');

        $this->assertNotContains('Far', $titles);
    }

    public function test_end_must_follow_start(): void
    {
        $this->feed('2026-12-31', '2026-12-01')->assertStatus(422);
    }

    public function test_dashboard_calendar_events_endpoint_still_works(): void
    {
        $this->actingAs($this->user)
            ->getJson(route('dashboard.calendar-events', ['start' => '2026-12-01', 'end' => '2026-12-31']))
            ->assertOk();
    }
}
