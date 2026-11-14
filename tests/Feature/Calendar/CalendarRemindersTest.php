<?php

namespace Tests\Feature\Calendar;

use App\Mail\CalendarReminderMail;
use App\Models\Calendar\CalendarEvent;
use App\Models\Calendar\CalendarEventReminder;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Notifications\RequestStatusNotification;
use App\Services\Calendar\PersonalCalendarService;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CalendarRemindersTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['account_type' => 'employee']);
        Notification::fake();
        Mail::fake();
    }

    private function reminder(\DateTimeInterface|string $remindAt, array $channels = ['in_app'], ?CalendarEvent $event = null): CalendarEventReminder
    {
        $event ??= CalendarEvent::create([
            'user_id' => $this->user->id,
            'title' => 'Standup',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2),
        ]);

        return $event->reminders()->create([
            'minutes_before' => 10,
            'channels' => $channels,
            'remind_at' => $remindAt,
        ]);
    }

    public function test_due_reminder_is_sent_once(): void
    {
        $r = $this->reminder(now()->subMinute());

        Artisan::call('calendar:send-reminders');
        Artisan::call('calendar:send-reminders');

        Notification::assertSentToTimes($this->user, RequestStatusNotification::class, 1);
        $this->assertNotNull($r->fresh()->sent_at);
    }

    public function test_future_reminder_is_not_sent(): void
    {
        $r = $this->reminder(now()->addMinutes(30));

        Artisan::call('calendar:send-reminders');

        Notification::assertNothingSent();
        $this->assertNull($r->fresh()->sent_at);
    }

    public function test_stale_reminder_is_marked_sent_without_notifying(): void
    {
        $r = $this->reminder(now()->subMinutes(30), ['in_app', 'email']);

        Artisan::call('calendar:send-reminders');

        Notification::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertNotNull($r->fresh()->sent_at);
    }

    public function test_editing_event_time_reschedules_reminder_and_clears_sent_at(): void
    {
        $service = app(PersonalCalendarService::class);
        $event = $service->create($this->user, [
            'title' => 'Standup',
            'starts_at' => now()->addHour()->toIso8601String(),
            'ends_at' => now()->addHours(2)->toIso8601String(),
            'reminders' => [['minutes_before' => 10, 'channels' => ['in_app']]],
        ]);
        $event->reminders()->update(['sent_at' => now()]);

        $newStart = now()->addDays(2)->startOfHour();
        $service->update($event, [
            'title' => 'Standup',
            'starts_at' => $newStart->toIso8601String(),
            'ends_at' => $newStart->copy()->addHour()->toIso8601String(),
            'reminders' => [['minutes_before' => 10, 'channels' => ['in_app']]],
        ]);

        $reminder = $event->fresh()->reminders->first();
        $this->assertNull($reminder->sent_at);
        $this->assertTrue($reminder->remind_at->equalTo($newStart->copy()->subMinutes(10)));
    }

    public function test_unchanged_reminder_keeps_its_sent_at_on_update(): void
    {
        $service = app(PersonalCalendarService::class);
        $payload = [
            'title' => 'Standup',
            'starts_at' => now()->addHour()->startOfMinute()->toIso8601String(),
            'ends_at' => now()->addHours(2)->startOfMinute()->toIso8601String(),
            'reminders' => [['minutes_before' => 10, 'channels' => ['in_app']]],
        ];
        $event = $service->create($this->user, $payload);
        $event->reminders()->update(['sent_at' => now()]);

        $service->update($event, ['title' => 'Renamed'] + $payload);

        $this->assertNotNull($event->fresh()->reminders->first()->sent_at);
    }

    public function test_deleted_event_reminder_never_fires(): void
    {
        $r = $this->reminder(now()->subMinute());
        $r->event->delete();

        Artisan::call('calendar:send-reminders');

        Notification::assertNothingSent();
    }

    public function test_email_channel_queues_mail_when_pref_allows(): void
    {
        $this->reminder(now()->subMinute(), ['email']);

        Artisan::call('calendar:send-reminders');

        Mail::assertQueued(CalendarReminderMail::class, fn ($m) => $m->hasTo($this->user->email));
    }

    public function test_email_channel_respects_the_users_email_preference(): void
    {
        UserNotificationPreference::create(['user_id' => $this->user->id, 'category' => 'calendar', 'in_app' => true, 'email' => false]);
        $this->reminder(now()->subMinute(), ['email']);

        Artisan::call('calendar:send-reminders');

        Mail::assertNothingQueued();
    }

    public function test_calendar_category_appears_in_preferences(): void
    {
        $this->assertArrayHasKey('calendar', NotificationPreferenceService::categories());
        $this->assertSame('calendar', NotificationPreferenceService::categoryFor('Calendar Reminder'));
    }
}
