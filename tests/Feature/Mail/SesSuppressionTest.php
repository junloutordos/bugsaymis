<?php

namespace Tests\Feature\Mail;

use App\Models\EmailSuppression;
use App\Services\Mail\SnsMessageVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SesSuppressionTest extends TestCase
{
    use RefreshDatabase;

    private const TOPIC = 'arn:aws:sns:ap-southeast-1:123456789012:ses-events';

    private function fakeVerifier(bool $valid): void
    {
        $this->app->instance(SnsMessageVerifier::class, new class($valid) extends SnsMessageVerifier {
            public function __construct(private bool $valid) {}

            public function isValid(array $message): bool
            {
                return $this->valid;
            }
        });
    }

    private function postSns(array $body)
    {
        return $this->call('POST', '/api/webhooks/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain; charset=UTF-8'], json_encode($body));
    }

    private function notification(array $event): array
    {
        return ['Type' => 'Notification', 'TopicArn' => self::TOPIC, 'Message' => json_encode($event)];
    }

    public function test_permanent_bounce_suppresses_the_recipient(): void
    {
        config(['services.ses.sns_topic_arn' => self::TOPIC]);
        $this->fakeVerifier(true);

        $this->postSns($this->notification([
            'eventType' => 'Bounce',
            'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'Gone@Example.com', 'diagnosticCode' => '550 no user']]],
        ]))->assertOk();

        $this->assertDatabaseHas('email_suppressions', ['email' => 'gone@example.com', 'reason' => 'bounce']);
    }

    public function test_transient_bounce_is_ignored_and_complaint_is_suppressed(): void
    {
        config(['services.ses.sns_topic_arn' => self::TOPIC]);
        $this->fakeVerifier(true);

        $this->postSns($this->notification([
            'eventType' => 'Bounce',
            'bounce' => ['bounceType' => 'Transient', 'bouncedRecipients' => [['emailAddress' => 'full@example.com']]],
        ]))->assertOk();
        $this->postSns($this->notification([
            'eventType' => 'Complaint',
            'complaint' => ['complainedRecipients' => [['emailAddress' => 'angry@example.com']]],
        ]))->assertOk();

        $this->assertDatabaseMissing('email_suppressions', ['email' => 'full@example.com']);
        $this->assertDatabaseHas('email_suppressions', ['email' => 'angry@example.com', 'reason' => 'complaint']);
    }

    public function test_unsigned_or_wrong_topic_messages_are_rejected(): void
    {
        config(['services.ses.sns_topic_arn' => self::TOPIC]);
        $event = ['eventType' => 'Complaint', 'complaint' => ['complainedRecipients' => [['emailAddress' => 'x@example.com']]]];

        $this->fakeVerifier(false);
        $this->postSns($this->notification($event))->assertForbidden();

        $this->fakeVerifier(true);
        $this->postSns(['TopicArn' => 'arn:aws:sns:other'] + $this->notification($event))->assertForbidden();

        $this->assertDatabaseCount('email_suppressions', 0);
    }

    public function test_cert_url_must_be_the_topics_regional_sns_pem(): void
    {
        config(['services.ses.sns_topic_arn' => self::TOPIC]);
        $v = new SnsMessageVerifier();
        $ok = 'https://sns.ap-southeast-1.amazonaws.com/SimpleNotificationService-0a1b2c.pem';

        $this->assertTrue($v->isTrustedCertUrl($ok));
        $this->assertFalse($v->isTrustedCertUrl(str_replace('https', 'http', $ok)));
        $this->assertFalse($v->isTrustedCertUrl('https://sns.us-east-1.amazonaws.com/SimpleNotificationService-0a1b2c.pem'));
        $this->assertFalse($v->isTrustedCertUrl('https://sns.ap-southeast-1.amazonaws.com.evil.com/SimpleNotificationService-0a1b2c.pem'));
        $this->assertFalse($v->isTrustedCertUrl('https://sns.ap-southeast-1.amazonaws.com/other.pem'));
        $this->assertFalse($v->isTrustedCertUrl($ok.'?x=1'));

        config(['services.ses.sns_topic_arn' => null]);
        $this->assertFalse($v->isTrustedCertUrl($ok));
    }

    public function test_suppressed_recipients_are_dropped_before_sending(): void
    {
        EmailSuppression::suppress('Gone@example.com', 'bounce');

        Mail::raw('hi', fn ($m) => $m->to(['gone@example.com', 'ok@example.com'])->subject('t'));

        $sent = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $to = array_map(fn ($a) => $a->getAddress(), $sent[0]->getOriginalMessage()->getTo());
        $this->assertSame(['ok@example.com'], $to);
    }

    public function test_message_is_cancelled_when_every_recipient_is_suppressed(): void
    {
        EmailSuppression::suppress('gone@example.com', 'complaint');

        Mail::raw('hi', fn ($m) => $m->to('gone@example.com')->subject('t'));

        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }
}
