<?php

namespace Tests\Feature;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use App\Models\User;
use Tests\TestCase;

/**
 * Mail built outside a Mailable (payslips, Laravel notifications) references the
 * logo by URL; EmbedAtlasLogo must swap it for an inline cid: attachment.
 */
class EmailLogoInlineAttachmentTest extends TestCase
{
    private function lastSentHtml(): array
    {
        $sent = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $sent->getBody(); // prepare parts so cid names resolve

        return [$sent->getHtmlBody(), $sent->getAttachments()];
    }

    public function test_raw_html_mail_gets_logo_embedded_instead_of_url(): void
    {
        config(['mail.default' => 'array']);

        $html = view('payroll.payslip_email', [
            'item' => null, 'notificationItem' => new \App\Models\Payroll\PayrollItem(['net_pay' => 1000]),
            'batch' => new \App\Models\Payroll\PayrollBatch(['period_start' => '2026-10-01', 'period_end' => '2026-10-15', 'disbursement_type' => ['monthly_salary']]),
            'firstName' => 'Juan', 'sendType' => null, 'releaseItems' => null, 'hasPdf' => false,
        ])->render();

        $this->assertStringContainsString('/images/email/logo.png', $html, 'precondition: rendered outside a Mailable uses the URL fallback');

        Mail::send([], [], fn ($m) => $m->to('dev@example.test')->subject('Payslip')->html($html));

        [$sentHtml, $attachments] = $this->lastSentHtml();
        $this->assertStringNotContainsString('/images/email/logo.png', $sentHtml);
        $this->assertMatchesRegularExpression('/src="cid:[^"]+"/', $sentHtml);
        // Logo and hero illustration, each attached once.
        $this->assertCount(2, array_filter($attachments, fn ($a) => $a->getContentType() === 'image/png'));
    }

    public function test_laravel_notification_mail_gets_logo_embedded(): void
    {
        config(['mail.default' => 'array']);

        $user = User::factory()->make(['email' => 'dev@example.test']);
        Notification::sendNow($user, new class extends BaseNotification {
            public function toMail($notifiable): MailMessage
            {
                return (new MailMessage)->subject('Hello')->line('A plain Laravel notification.')->action('Open Atlas', 'https://example.test');
            }
        }, ['mail']);

        [$sentHtml] = $this->lastSentHtml();
        $this->assertStringNotContainsString('/images/email/logo.png', $sentHtml);
        $this->assertMatchesRegularExpression('/src="cid:[^"]+"/', $sentHtml);
    }
}
