<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar\CalendarEvent;
use App\Models\User;
use App\Services\PersonalDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardCalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_payload_includes_the_users_personal_events(): void
    {
        $user = User::factory()->create(['account_type' => 'employee']);
        $other = User::factory()->create(['account_type' => 'employee']);
        CalendarEvent::create(['user_id' => $user->id, 'title' => 'My standup', 'starts_at' => now()->addDays(2)->setTime(9, 0), 'ends_at' => now()->addDays(2)->setTime(10, 0)]);
        CalendarEvent::create(['user_id' => $other->id, 'title' => 'Not mine', 'starts_at' => now()->addDays(2)->setTime(9, 0), 'ends_at' => now()->addDays(2)->setTime(10, 0)]);

        $payload = app(PersonalDashboardService::class)->payload($user);

        $titles = collect($payload['calendarEvents'])->pluck('title');
        $this->assertContains('My standup', $titles);
        $this->assertNotContains('Not mine', $titles);
        $this->assertGreaterThanOrEqual(1, $payload['summary']['upcoming_events']);
    }

    public function test_dashboard_calendar_endpoint_includes_personal_events(): void
    {
        $user = User::factory()->create(['account_type' => 'employee']);
        CalendarEvent::create(['user_id' => $user->id, 'title' => 'Dentist', 'starts_at' => '2026-12-03 09:00:00', 'ends_at' => '2026-12-03 10:00:00']);

        $resp = $this->actingAs($user)->getJson(route('dashboard.calendar-events', ['start' => '2026-12-01', 'end' => '2026-12-31']))->assertOk();
        $titles = collect($resp->json())->pluck('title');

        $this->assertContains('Dentist', $titles);
    }

    public function test_personal_event_appears_exactly_once_in_the_calendar_feed(): void
    {
        $user = User::factory()->create(['account_type' => 'employee']);
        CalendarEvent::create(['user_id' => $user->id, 'title' => 'Once only', 'starts_at' => '2026-12-03 09:00:00', 'ends_at' => '2026-12-03 10:00:00']);

        $feed = $this->actingAs($user)->getJson(route('calendar.events.index', ['start' => '2026-12-01', 'end' => '2026-12-31']))->json();

        $this->assertCount(1, collect($feed)->where('title', 'Once only'));
    }
}
