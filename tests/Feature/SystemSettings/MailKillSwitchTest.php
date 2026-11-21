<?php

namespace Tests\Feature\SystemSettings;

use App\Mail\AccountSuspendedMail;
use App\Models\Role;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Services\SystemSettings;
use App\Services\UserSuspensionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MailKillSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Never a real SMTP send: force the in-memory transport and the sync queue before anything is sent.
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $user->fresh();
    }

    private function turnOff(): User
    {
        $admin = $this->admin();
        app(SystemSettings::class)->set('notifications.email_enabled', false, $admin);

        return $admin;
    }

    private function delivered(): int
    {
        return count(Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    private function sendRaw(string $to = 'someone@example.com'): void
    {
        Mail::raw('hello', fn ($m) => $m->to($to)->subject('Needs your approval'));
    }

    public function test_mail_sent_when_enabled(): void
    {
        $this->sendRaw();
        $this->assertSame(1, $this->delivered());

        $this->turnOff();
        app(SystemSettings::class)->set('notifications.email_enabled', true, $this->admin());
        $this->sendRaw();
        $this->assertSame(2, $this->delivered());
    }

    public function test_mail_cancelled_when_disabled_without_exception(): void
    {
        $this->turnOff();

        $this->sendRaw();

        $this->assertSame(0, $this->delivered());
    }

    public function test_security_mail_not_exempt(): void
    {
        $admin = $this->turnOff();
        $target = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);

        app(UserSuspensionService::class)->suspend($target, $admin, 'Investigation', null);

        $this->assertTrue($target->fresh()->isSuspended());
        $this->assertSame(0, $this->delivered());
    }

    public function test_suspension_mail_is_delivered_when_enabled(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);

        app(UserSuspensionService::class)->suspend($target, $admin, 'Investigation', null);

        $this->assertSame(1, $this->delivered());
    }

    public function test_fails_open_when_setting_unreadable(): void
    {
        $this->app->instance(SystemSettings::class, new class extends SystemSettings {
            public function get(string $key): mixed
            {
                throw new \RuntimeException('settings store down');
            }
        });
        $this->sendRaw();
        $this->assertSame(1, $this->delivered());

        $this->app->instance(SystemSettings::class, new class extends SystemSettings {
            public function get(string $key): mixed
            {
                return null;
            }
        });
        $this->sendRaw();
        $this->assertSame(2, $this->delivered());
    }

    public function test_listener_logs_without_recipient_pii(): void
    {
        $this->turnOff();
        Log::spy();

        $this->sendRaw('secret.person@example.com');

        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) {
            $blob = $message.' '.json_encode($context);

            return ! str_contains($blob, 'secret.person') && ! str_contains($blob, '@example.com') && ! str_contains($blob, 'Needs your approval');
        })->once();
        $this->assertSame(0, $this->delivered());
    }

    public function test_queued_mail_blocked_at_send_time(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);

        // Count MessageSent events: the sync queue resolves a fresh mailer, so the array transport's own tally is not shared.
        $sent = 0;
        Event::listen(MessageSent::class, function () use (&$sent) {
            $sent++;
        });

        // Queued while ON: the sync queue runs it immediately -> delivered.
        Mail::to('queued@example.com')->queue(new AccountSuspendedMail($target, 'x'));
        $this->assertSame(1, $sent);

        // The setting is read when the job runs, so queued mail is dropped while OFF.
        app(SystemSettings::class)->set('notifications.email_enabled', false, $admin);
        Mail::to('queued2@example.com')->queue(new AccountSuspendedMail($target, 'y'));
        $this->assertSame(1, $sent);
    }

    public function test_coexists_with_impersonation_suppression(): void
    {
        $this->turnOff();
        app(ImpersonationService::class)->suppressMailForJob(true, null);

        $this->sendRaw();

        $this->assertSame(0, $this->delivered());
    }

    public function test_admin_can_switch_off_via_settings_endpoint(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()])
            ->putJson('/admin/settings/notifications', ['notifications.email_enabled' => false])
            ->assertOk()
            ->assertJsonPath('group.key', 'notifications');

        $this->assertFalse(app(SystemSettings::class)->get('notifications.email_enabled'));
    }
}
