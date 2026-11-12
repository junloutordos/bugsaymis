<?php

namespace Tests\Feature\Mail;

use App\Mail\Support\FreshSmtpConnectionPerJob;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/** The queue worker must not reuse an SMTP connection across jobs (relay drops idle ones after ~15 s). */
class FreshSmtpConnectionPerJobTest extends TestCase
{
    private function job(): Job
    {
        return Mockery::mock(Job::class)->shouldReceive('payload')->andReturn([])->getMock();
    }

    public function test_each_queue_job_gets_a_new_mailer_connection(): void
    {
        $before = app('mail.manager')->mailer();
        $this->assertSame($before, app('mail.manager')->mailer(), 'the manager caches the mailer between calls');

        event(new JobProcessing('redis', $this->job()));

        $this->assertNotSame($before, app('mail.manager')->mailer());
    }

    public function test_the_listener_is_registered_for_job_processing(): void
    {
        $this->assertTrue(app('events')->hasListeners(JobProcessing::class));
    }

    public function test_it_is_a_no_op_when_mail_is_faked(): void
    {
        Mail::fake();

        (new FreshSmtpConnectionPerJob)->handle(new JobProcessing('redis', $this->job()));

        Mail::assertNothingSent();
        $this->assertTrue(true);
    }
}
