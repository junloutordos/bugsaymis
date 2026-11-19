<?php

namespace Tests\Feature\HR;

use App\Jobs\HR\SendHazardStatementEmail;
use App\Mail\HazardStatementMail;
use App\Models\HR\DtrRecord;
use App\Models\HR\HazardEmployeeStatement;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Services\HR\HazardStatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/** Hazard Pay statement delivery: in-app + one queued email per employee. */
class HazardStatementMailTest extends TestCase
{
    use RefreshDatabase;

    private function employee(array $attrs = []): User
    {
        $u = User::factory()->create(array_merge([
            'status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999),
        ], $attrs));
        DtrRecord::create([
            'user_id' => $u->id, 'work_date' => '2026-07-01', 'attendance_status' => 'present', 'day_type' => 'regular',
            'time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8,
        ]);

        return $u;
    }

    private function publish(): void
    {
        app(HazardStatementService::class)->publish(User::factory()->create(['status' => 'active']), '2026-07-01', '2026-07-31');
    }

    private function statementFor(User $u): HazardEmployeeStatement
    {
        return HazardEmployeeStatement::where('user_id', $u->id)->firstOrFail();
    }

    public function test_publish_dispatches_one_email_job_per_employee_on_bulk_queue(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        $this->employee();
        $this->employee();

        $this->publish();

        Queue::assertPushed(SendHazardStatementEmail::class, 2);
        Queue::assertPushedOn('bulk', SendHazardStatementEmail::class);
        $this->assertSame(2, HazardEmployeeStatement::where('email_status', 'queued')->count());
    }

    public function test_job_sends_once_and_marks_sent(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        Mail::fake();
        $u = $this->employee();
        $this->publish();
        $s = $this->statementFor($u);

        (new SendHazardStatementEmail($s->id))->handle();
        (new SendHazardStatementEmail($s->id))->handle();

        Mail::assertSent(HazardStatementMail::class, 1);
        $this->assertSame('sent', $s->fresh()->email_status);
    }

    public function test_forced_resend_sends_again(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        Mail::fake();
        $u = $this->employee();
        $this->publish();
        $s = $this->statementFor($u);

        (new SendHazardStatementEmail($s->id))->handle();
        (new SendHazardStatementEmail($s->id, force: true))->handle();

        Mail::assertSent(HazardStatementMail::class, 2);
    }

    public function test_job_marks_failed_when_mail_throws_and_inapp_is_still_delivered(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        $u = $this->employee();
        $this->publish();
        $s = $this->statementFor($u);

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andThrow(new \RuntimeException('smtp down'));
        Mail::shouldReceive('to')->andReturn($pending);

        try {
            (new SendHazardStatementEmail($s->id))->handle();
            $this->fail('Expected the job to rethrow so the queue retries.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame('failed', $s->fresh()->email_status);
        $this->assertStringContainsString('smtp down', $s->fresh()->email_error);
        $this->assertSame(1, $u->notifications()->count());
    }

    public function test_user_with_no_email_gets_inapp_only(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        $u = $this->employee(['email' => '']);

        $this->publish();

        Queue::assertNotPushed(SendHazardStatementEmail::class);
        $this->assertNull($this->statementFor($u)->email_status);
        $this->assertSame(1, $u->notifications()->count());
    }

    public function test_email_preference_off_skips_mail_but_keeps_inapp(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        Mail::fake();
        $u = $this->employee();
        UserNotificationPreference::create(['user_id' => $u->id, 'category' => 'hazard', 'in_app' => 1, 'email' => 0]);
        $this->publish();
        $s = $this->statementFor($u);

        (new SendHazardStatementEmail($s->id))->handle();

        Mail::assertNothingSent();
        $this->assertNull($s->fresh()->email_status);
        $this->assertSame(1, $u->notifications()->count());
    }

    public function test_mail_renders_days_rate_and_deadline_without_peso_sign(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        $u = $this->employee(['name' => 'Ana Reyes']);
        $this->publish();
        $s = $this->statementFor($u);

        $html = (new HazardStatementMail($s, 'Ana Reyes'))->render();

        $this->assertStringContainsString('Ana Reyes', $html);
        $this->assertStringContainsString('July 2026', $html);
        $this->assertStringContainsString('/my-hazard/'.$s->id, $html);
        $this->assertStringNotContainsString('₱', $html);
    }

    public function test_job_does_not_email_an_employee_who_has_since_been_deactivated(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        Mail::fake();
        $u = $this->employee();
        $this->publish();
        $s = $this->statementFor($u);
        $u->update(['status' => 'inactive']);

        (new SendHazardStatementEmail($s->id, force: true))->handle();

        Mail::assertNothingSent();
    }
}
