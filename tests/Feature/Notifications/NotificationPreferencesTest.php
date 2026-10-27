<?php

namespace Tests\Feature\Notifications;

use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Models\UserNotificationSetting;
use App\Services\NotificationService;
use App\Services\Notifications\NotificationPreferenceService as Prefs;
use App\Support\NotifyMail;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NotificationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee']);
    }

    private function settings(User $u, array $a): void
    {
        UserNotificationSetting::create(['user_id' => $u->id] + $a);
    }

    public function test_defaults_deliver_everything(): void
    {
        $u = $this->employee();
        $this->assertTrue(Prefs::shouldDeliver($u, 'requests', 'in_app'));
        $this->assertTrue(Prefs::shouldDeliver($u, 'requests', 'email'));
        $this->assertFalse(Prefs::isDndActive($u));
    }

    public function test_channel_toggle_and_mandatory_bypass(): void
    {
        $u = $this->employee();
        UserNotificationPreference::create(['user_id' => $u->id, 'category' => 'requests', 'in_app' => false, 'email' => true]);
        UserNotificationPreference::create(['user_id' => $u->id, 'category' => 'emergency', 'in_app' => false, 'email' => false]);

        $this->assertFalse(Prefs::shouldDeliver($u, 'requests', 'in_app'));
        $this->assertTrue(Prefs::shouldDeliver($u, 'requests', 'email'));
        $this->assertTrue(Prefs::shouldDeliver($u, 'emergency', 'in_app'));
    }

    public function test_students_are_never_gated(): void
    {
        $s = User::factory()->create(['account_type' => 'student']);
        UserNotificationPreference::create(['user_id' => $s->id, 'category' => 'requests', 'in_app' => false, 'email' => false]);
        $this->assertTrue(Prefs::shouldDeliver($s, 'requests', 'in_app'));
    }

    public function test_manual_pause_expires(): void
    {
        $u = $this->employee();
        $this->settings($u, ['dnd_enabled' => true, 'dnd_until' => now()->addHour()]);
        $this->assertTrue(Prefs::isDndActive($u));

        UserNotificationSetting::where('user_id', $u->id)->update(['dnd_until' => now()->subMinute()]);
        $this->assertFalse(Prefs::isDndActive($u));
    }

    public function test_quiet_hours_cross_midnight_in_manila_time(): void
    {
        $u = $this->employee();
        // Mon–Fri 22:00 → 07:00
        $this->settings($u, ['quiet_enabled' => true, 'quiet_start' => '22:00', 'quiet_end' => '07:00', 'quiet_days' => [1, 2, 3, 4, 5]]);

        $at = fn (string $t) => Carbon::parse($t, 'Asia/Manila');

        $this->assertTrue(Prefs::isDndActive($u, $at('2026-10-27 23:00')));   // Tue night
        $this->assertTrue(Prefs::isDndActive($u, $at('2026-10-28 06:30')));   // Wed morning (Tue's window)
        $this->assertFalse(Prefs::isDndActive($u, $at('2026-10-28 12:00')));  // midday
        $this->assertFalse(Prefs::isDndActive($u, $at('2026-10-31 23:00')));  // Sat night
        $this->assertTrue(Prefs::isDndActive($u, $at('2026-10-31 03:00')));   // Sat 03:00 is Fri's window
    }

    public function test_dnd_stores_in_bell_without_broadcast(): void
    {
        $u = $this->employee();
        $this->settings($u, ['dnd_enabled' => true]);

        NotificationService::notifyUser($u, 'Leave', 'L-1', 'Approved', '/x');

        $this->assertSame(1, $u->notifications()->count());
        $this->assertSame(['database'], (new \App\Notifications\RequestStatusNotification('a', 'b', 'c', '/x', null, true))->via($u));
    }

    public function test_in_app_off_stores_nothing(): void
    {
        $u = $this->employee();
        UserNotificationPreference::create(['user_id' => $u->id, 'category' => 'requests', 'in_app' => false, 'email' => true]);

        NotificationService::notifyUser($u, 'Leave', 'L-1', 'Approved', '/x');

        $this->assertSame(0, $u->notifications()->count());
    }

    public function test_dnd_does_not_affect_email_but_email_toggle_does(): void
    {
        Mail::fake();
        $u = $this->employee();
        $this->settings($u, ['dnd_enabled' => true]);

        NotifyMail::to($u, 'academic')->send(new \Illuminate\Mail\Mailable);
        Mail::assertSentCount(1);

        UserNotificationPreference::create(['user_id' => $u->id, 'category' => 'academic', 'in_app' => true, 'email' => false]);
        NotifyMail::to($u, 'academic')->send(new \Illuminate\Mail\Mailable);
        Mail::assertSentCount(1);
    }

    public function test_settings_endpoints(): void
    {
        $u = $this->employee();
        $this->actingAs($u);

        $this->putJson(route('profile.notifications.update'), [
            'preferences'   => [['category' => 'documents', 'in_app' => true, 'email' => false], ['category' => 'security', 'in_app' => false, 'email' => false]],
            'quiet_enabled' => true, 'quiet_start' => '21:00', 'quiet_end' => '06:00', 'quiet_days' => [1, 2],
        ])->assertOk();

        $this->assertFalse(Prefs::shouldDeliver($u, 'documents', 'email'));
        $this->assertTrue(Prefs::shouldDeliver($u, 'security', 'email'));      // mandatory ignored
        $this->assertSame(1, UserNotificationPreference::where('user_id', $u->id)->count());

        $this->postJson(route('profile.notifications.pause'), ['duration' => '1h'])->assertOk()->assertJson(['manual' => true]);
        $this->postJson(route('profile.notifications.pause'), ['duration' => 'off'])->assertOk()->assertJson(['manual' => false]);
    }
}
