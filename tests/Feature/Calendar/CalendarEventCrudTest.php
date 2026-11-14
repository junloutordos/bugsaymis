<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar\CalendarEvent;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalendarEventCrudTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Budget meeting',
            'description' => 'Bring the PPMP',
            'location' => 'Conference Room',
            'starts_at' => '2026-12-01T09:00:00+08:00',
            'ends_at' => '2026-12-01T10:00:00+08:00',
            'all_day' => false,
            'color' => 'indigo',
            'reminders' => [
                ['minutes_before' => 10, 'channels' => ['in_app']],
                ['minutes_before' => 1440, 'channels' => ['in_app', 'email']],
            ],
        ], $overrides);
    }

    public function test_employee_creates_event_with_reminders(): void
    {
        $user = $this->employee();

        $this->actingAs($user)->postJson(route('calendar.events.store'), $this->payload())
            ->assertCreated()
            ->assertJsonPath('event.title', 'Budget meeting')->assertJsonPath('event.extendedProps.reminders.0.minutes_before', 10);

        $event = CalendarEvent::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('atlas', $event->source);
        $this->assertSame('local_only', $event->sync_status);
        $this->assertCount(2, $event->reminders);
        $ten = $event->reminders->firstWhere('minutes_before', 10);
        $this->assertSame('2026-12-01 08:50:00', $ten->remind_at->format('Y-m-d H:i:s'));
        $this->assertNull($ten->sent_at);
    }

    public function test_validation_rejects_end_before_start(): void
    {
        $this->actingAs($this->employee())->postJson(route('calendar.events.store'), $this->payload([
            'ends_at' => '2026-12-01T08:00:00+08:00',
        ]))->assertStatus(422)->assertJsonValidationErrors('ends_at');
    }

    public function test_validation_rejects_unknown_color_and_channel(): void
    {
        $this->actingAs($this->employee())->postJson(route('calendar.events.store'), $this->payload([
            'color' => 'neon',
            'reminders' => [['minutes_before' => 5, 'channels' => ['sms']]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['color', 'reminders.0.channels.0']);
    }

    public function test_update_changes_fields_and_resyncs_reminders(): void
    {
        $user = $this->employee();
        $this->actingAs($user)->postJson(route('calendar.events.store'), $this->payload())->assertCreated();
        $event = CalendarEvent::firstOrFail();

        $this->actingAs($user)->patchJson(route('calendar.events.update', $event), $this->payload([
            'title' => 'Renamed',
            'reminders' => [['minutes_before' => 30, 'channels' => ['push']]],
        ]))->assertOk()->assertJsonPath('event.title', 'Renamed');

        $event->refresh();
        $this->assertSame('Renamed', $event->title);
        $this->assertCount(1, $event->reminders);
        $this->assertSame(30, $event->reminders->first()->minutes_before);
    }

    public function test_delete_removes_event_and_reminders(): void
    {
        $user = $this->employee();
        $this->actingAs($user)->postJson(route('calendar.events.store'), $this->payload())->assertCreated();
        $event = CalendarEvent::firstOrFail();

        $this->actingAs($user)->deleteJson(route('calendar.events.destroy', $event))->assertNoContent();

        $this->assertDatabaseMissing('calendar_events', ['id' => $event->id]);
        $this->assertDatabaseCount('calendar_event_reminders', 0);
    }

    public function test_cannot_update_or_delete_another_users_event(): void
    {
        $owner = $this->employee();
        $this->actingAs($owner)->postJson(route('calendar.events.store'), $this->payload())->assertCreated();
        $event = CalendarEvent::firstOrFail();
        $other = $this->employee();

        $this->actingAs($other)->patchJson(route('calendar.events.update', $event), $this->payload())->assertNotFound();
        $this->actingAs($other)->deleteJson(route('calendar.events.destroy', $event))->assertNotFound();
        $this->assertDatabaseHas('calendar_events', ['id' => $event->id, 'title' => 'Budget meeting']);
    }

    public function test_student_gets_403_on_all_calendar_routes(): void
    {
        $student = User::factory()->create(['account_type' => 'student']);

        $this->actingAs($student)->get(route('calendar.index'))->assertForbidden();
        $this->actingAs($student)->postJson(route('calendar.events.store'), $this->payload())->assertForbidden();
        $this->assertDatabaseCount('calendar_events', 0);
    }

    public function test_parent_role_gets_403(): void
    {
        $parent = User::factory()->create(['account_type' => null]);
        $parent->roles()->attach(Role::create(['name' => 'Parent'])->id);

        $this->actingAs($parent)->get(route('calendar.index'))->assertForbidden();
    }

    public function test_writes_blocked_while_impersonating(): void
    {
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $target = $this->employee();
        $target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        $this->actingAs($admin)
            ->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'calendar read-only check'])
            ->assertOk();

        $this->postJson(route('calendar.events.store'), $this->payload())->assertForbidden();
        $this->assertDatabaseCount('calendar_events', 0);
    }

    public function test_employee_can_open_the_calendar_page(): void
    {
        $this->actingAs($this->employee())->get(route('calendar.index'))->assertOk();
    }
}
