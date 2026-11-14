<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar\CalendarEvent;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalendarImpersonationReadTest extends TestCase
{
    use RefreshDatabase;

    private function seedAndImpersonate(): User
    {
        $target = User::factory()->create(['account_type' => 'employee']);
        $target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
        foreach ([['Atlas-made', 'atlas'], ['From Google', 'google']] as [$title, $source]) {
            CalendarEvent::create(['user_id' => $target->id, 'title' => $title, 'source' => $source,
                'starts_at' => '2026-12-03 09:00:00', 'ends_at' => '2026-12-03 10:00:00']);
        }
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->actingAs($admin)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'calendar read check'])->assertOk();

        return $target;
    }

    public function test_calendar_feed_hides_google_data_while_viewing_as_someone(): void
    {
        $this->seedAndImpersonate();

        $titles = collect($this->getJson(route('calendar.events.index', ['start' => '2026-12-01', 'end' => '2026-12-31']))->assertOk()->json())->pluck('title');

        $this->assertContains('Atlas-made', $titles);
        $this->assertNotContains('From Google', $titles);
    }

    public function test_dashboard_calendar_endpoint_hides_google_data_while_viewing_as_someone(): void
    {
        $this->seedAndImpersonate();

        $titles = collect($this->getJson(route('dashboard.calendar-events', ['start' => '2026-12-01', 'end' => '2026-12-31']))->assertOk()->json())->pluck('title');

        $this->assertNotContains('From Google', $titles);
    }
}
