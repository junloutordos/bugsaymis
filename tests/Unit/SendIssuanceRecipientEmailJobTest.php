<?php

namespace Tests\Unit;

use App\Jobs\ProcessIssuanceRelease;
use App\Jobs\ResendIssuanceEmails;
use App\Jobs\SendIssuanceRecipientEmail;
use App\Mail\IssuanceReleasedMail;
use App\Models\Issuance;
use App\Models\IssuanceRecipient;
use App\Models\User;
use App\Services\IssuanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SendIssuanceRecipientEmailJobTest extends TestCase
{
    use RefreshDatabase;

    private function releasedIssuance(): Issuance
    {
        return Issuance::create([
            'type' => 'MEMO',
            'control_number' => 'MEMO-2026-10-' . uniqid(),
            'series_no' => 1,
            'year' => 2026,
            'month' => 10,
            'title' => 'Test Memo',
            'recipient_type' => 'individual',
            'status' => 'released',
            'released_at' => now(),
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function recipient(Issuance $issuance, array $attrs = []): IssuanceRecipient
    {
        return IssuanceRecipient::create(array_merge(
            ['issuance_id' => $issuance->id, 'user_id' => User::factory()->create()->id],
            $attrs,
        ));
    }

    public function test_it_emails_and_notifies_one_recipient(): void
    {
        Mail::fake();
        $issuance = $this->releasedIssuance();
        $recipient = $this->recipient($issuance);

        (new SendIssuanceRecipientEmail($issuance->id, $recipient->id))->handle(app(IssuanceService::class));

        Mail::assertSent(IssuanceReleasedMail::class, 1);
        $this->assertSame('sent', $recipient->fresh()->email_status);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $recipient->user_id]);
    }

    public function test_it_does_not_re_email_someone_already_sent_unless_forced(): void
    {
        Mail::fake();
        $issuance = $this->releasedIssuance();
        $recipient = $this->recipient($issuance, ['email_status' => 'sent', 'emailed_at' => now()]);

        (new SendIssuanceRecipientEmail($issuance->id, $recipient->id))->handle(app(IssuanceService::class));
        Mail::assertNothingSent();

        (new SendIssuanceRecipientEmail($issuance->id, $recipient->id, true))->handle(app(IssuanceService::class));
        Mail::assertSent(IssuanceReleasedMail::class, 1);
    }

    public function test_a_failed_send_marks_failed_and_throws_so_the_queue_retries(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('451 4.3.0 Mail server temporary error'));
        $issuance = $this->releasedIssuance();
        $recipient = $this->recipient($issuance);

        try {
            (new SendIssuanceRecipientEmail($issuance->id, $recipient->id))->handle(app(IssuanceService::class));
            $this->fail('Expected the job to throw so the queue retries it.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('451', $e->getMessage());
        }

        $this->assertSame('failed', $recipient->fresh()->email_status);
        $this->assertStringContainsString('451', $recipient->fresh()->email_error);
    }

    public function test_a_missing_email_is_skipped_without_throwing(): void
    {
        Mail::fake();
        $issuance = $this->releasedIssuance();
        $recipient = $this->recipient($issuance, ['user_id' => User::factory()->create(['email' => ''])->id]);

        (new SendIssuanceRecipientEmail($issuance->id, $recipient->id))->handle(app(IssuanceService::class));

        $this->assertSame('skipped', $recipient->fresh()->email_status);
    }

    public function test_release_fans_out_one_job_per_recipient(): void
    {
        Queue::fake();
        $issuance = $this->releasedIssuance();
        $this->recipient($issuance);
        $this->recipient($issuance);
        $this->recipient($issuance);

        // PDF generation is not under test here; the fan-out is.
        $svc = $this->partialMock(IssuanceService::class, fn ($m) => $m->shouldReceive('generatePdf')->andReturn('x'));
        (new ProcessIssuanceRelease($issuance->id))->handle($svc);

        Queue::assertPushed(SendIssuanceRecipientEmail::class, 3);
        Queue::assertPushed(SendIssuanceRecipientEmail::class, fn ($j) => $j->force === false);
    }

    public function test_resend_fans_out_forced_jobs_for_selected_recipients_only(): void
    {
        Queue::fake();
        $issuance = $this->releasedIssuance();
        $a = $this->recipient($issuance);
        $this->recipient($issuance);

        (new ResendIssuanceEmails($issuance->id, [$a->id]))->handle();

        Queue::assertPushed(SendIssuanceRecipientEmail::class, 1);
        Queue::assertPushed(SendIssuanceRecipientEmail::class, fn ($j) => $j->recipientId === $a->id && $j->force === true);
    }
}
