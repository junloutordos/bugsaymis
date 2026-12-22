<?php

namespace Tests\Feature\Monitoring;

use App\Mail\ProductionAlertMail;
use App\Models\ErrorOccurrence;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductionAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $mis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(10, 0));
        Mail::fake();

        $this->mis = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']));
        $this->mis->roles()->attach($role);
    }

    private function enable(): void
    {
        app(SystemSettings::class)->set('notifications.error_alerts', true, $this->mis);
    }

    private function error(string $key, int $minutesAgo = 1, ?int $userId = null): void
    {
        ErrorOccurrence::create([
            'reference' => Str::random(10), 'status' => 500, 'exception_class' => 'RuntimeException',
            'message' => "Boom in $key", 'frames' => [['file' => "app/$key.php", 'line' => 12, 'function' => 'run']],
            'route_name' => "$key.index", 'url_path' => $key, 'fingerprint' => sha1($key), 'user_id' => $userId,
            'created_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    private function failedJob(string $exception): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendPayslip']), 'exception' => $exception, 'failed_at' => now()->subMinute(),
        ]);
    }

    private function sent(): ProductionAlertMail
    {
        return Mail::sent(ProductionAlertMail::class)->last();
    }

    public function test_it_is_off_until_switched_on(): void
    {
        $this->assertFalse(app(SystemSettings::class)->get('notifications.error_alerts'));
        $this->error('payroll');

        $this->artisan('errors:alert')->assertSuccessful();

        Mail::assertNothingOutgoing();
    }

    public function test_a_new_error_is_emailed_to_the_mis_team_only(): void
    {
        $this->enable();
        $stranger = User::factory()->create();
        $this->error('payroll', userId: $stranger->id);

        $this->artisan('errors:alert')->assertSuccessful();

        Mail::assertSent(ProductionAlertMail::class, 1);
        Mail::assertSent(ProductionAlertMail::class, fn ($mail) => $mail->hasTo($this->mis->email) && ! $mail->hasTo($stranger->email));
        $error = $this->sent()->errors[0];
        $this->assertSame(['RuntimeException', 'payroll.index', 'app/payroll.php:12', 1, 1, true],
            [$error['class'], $error['page'], $error['where'], $error['count'], $error['users'], $error['new']]);
        // Exception text can carry names, addresses or record values, so none of it goes into email.
        $this->sent()->assertDontSeeInHtml('Boom in payroll');
        $this->sent()->assertSeeInHtml('app/payroll.php:12');
    }

    public function test_deactivated_and_suspended_accounts_are_not_alerted(): void
    {
        $this->enable();
        $left = User::factory()->create(['status' => 'inactive']);
        $left->roles()->attach(Role::where('name', 'MIS')->first());
        $suspended = User::factory()->create();
        $suspended->forceFill(['suspended_at' => now()->subDay()])->save();
        $suspended->roles()->attach(Role::where('name', 'MIS')->first());
        $this->error('payroll');

        $this->artisan('errors:alert')->assertSuccessful();

        Mail::assertSent(ProductionAlertMail::class, 1);
        Mail::assertSent(ProductionAlertMail::class, fn ($mail) => ! $mail->hasTo($left->email) && ! $mail->hasTo($suspended->email));
    }

    public function test_a_known_error_stays_quiet_until_it_repeats(): void
    {
        $this->enable();
        $this->error('leave', minutesAgo: 3 * 24 * 60);
        $this->error('leave');

        $this->artisan('errors:alert');
        Mail::assertNothingOutgoing();

        $this->travel(10)->minutes();
        $users = User::factory()->count(2)->create();
        foreach (range(1, 5) as $i) {
            $this->error('leave', userId: $users[$i % 2]->id);
        }
        $this->artisan('errors:alert');

        $error = $this->sent()->errors[0];
        $this->assertSame([5, 2, false], [$error['count'], $error['users'], $error['new']]);
    }

    public function test_the_same_error_is_not_repeated_for_a_day(): void
    {
        $this->enable();
        $this->error('dtr');
        $this->artisan('errors:alert');

        $this->travel(10)->minutes();
        foreach (range(1, 6) as $i) {
            $this->error('dtr');
        }
        $this->artisan('errors:alert');
        Mail::assertSent(ProductionAlertMail::class, 1);

        $this->travel(25)->hours();
        foreach (range(1, 6) as $i) {
            $this->error('dtr');
        }
        $this->artisan('errors:alert');
        Mail::assertSent(ProductionAlertMail::class, 2);
    }

    public function test_one_email_covers_errors_and_failed_jobs_without_their_message_text(): void
    {
        $this->enable();
        $this->error('payroll');
        $this->error('leave');
        $this->failedJob("PDOException: gone away (Connection: mysql, SQL: select * from users where email = 'secret@example.test')\n#0 trace");

        $this->artisan('errors:alert');

        Mail::assertSent(ProductionAlertMail::class, 1);
        $this->assertCount(2, $this->sent()->errors);
        $job = $this->sent()->jobs[0];
        $this->assertSame(['SendPayslip', 1, 'PDOException'], [$job['job'], $job['count'], $job['class']]);
        $this->sent()->assertDontSeeInHtml('secret@example.test');
        $this->sent()->assertDontSeeInHtml('gone away');
    }

    public function test_a_dry_run_reports_without_sending_or_using_up_the_alert(): void
    {
        $this->error('payroll');

        Artisan::call('errors:alert', ['--dry-run' => true]);
        $this->assertStringContainsString('payroll.index', Artisan::output());
        Mail::assertNothingOutgoing();

        $this->enable();
        $this->artisan('errors:alert');
        Mail::assertSent(ProductionAlertMail::class, 1);
    }

    public function test_it_is_scheduled_every_ten_minutes(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'errors:alert'));

        $this->assertSame('*/10 * * * *', $event?->expression);
    }
}
