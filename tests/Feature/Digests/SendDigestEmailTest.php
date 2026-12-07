<?php

namespace Tests\Feature\Digests;

use App\Jobs\SendDigestEmail;
use App\Mail\DigestFailureAlertMail;
use App\Mail\DigestMail;
use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestSubscription;
use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Digest\Blocks\DigestBlock;
use App\Services\Digest\DigestComposer;
use App\Services\Digest\DigestDispatcher;
use App\Services\Digest\DigestPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SendFakeBlock implements DigestBlock
{
    public static ?array $data = ['count' => 1, 'items' => [['title' => 'Leave applications', 'meta' => '1 waiting', 'url' => 'https://x.test/i']], 'cta_url' => 'https://x.test/i'];

    public function key(): string { return 'approvals'; }
    public function label(): string { return 'Waiting for your action'; }
    public function view(): string { return 'emails.digest.blocks.approvals'; }
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array { return self::$data; }
}

class SendDigestEmailTest extends TestCase
{
    use RefreshDatabase;

    private DigestEdition $edition;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        SendFakeBlock::$data = ['count' => 1, 'items' => [['title' => 'Leave applications', 'meta' => '1 waiting', 'url' => 'https://x.test/i']], 'cta_url' => 'https://x.test/i'];
        config(['digests.blocks' => ['approvals' => SendFakeBlock::class], 'digests.owner_email' => 'owner@example.test']);

        $type = DigestType::create(['key' => 'weekly', 'name' => 'Weekly roundup', 'cadence' => 'weekly', 'blocks' => ['approvals'], 'rollout_mode' => 'everyone', 'default_on' => true]);
        $this->edition = DigestEdition::create(['digest_type_id' => $type->id, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'label' => '30 Nov – 6 Dec 2026', 'status' => 'sending']);
        $this->user = User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'email' => 'maria@example.test']);
    }

    private function delivery(?User $user = null, string $status = 'queued'): DigestDelivery
    {
        return DigestDelivery::create(['edition_id' => $this->edition->id, 'user_id' => ($user ?? $this->user)->id, 'status' => $status]);
    }

    private function run_job(DigestDelivery $d): void
    {
        app()->call([new SendDigestEmail($d->id), 'handle']);
    }

    public function test_job_sends_and_marks_sent(): void
    {
        $d = $this->delivery();

        $this->run_job($d);

        Mail::assertSent(DigestMail::class, fn ($m) => $m->hasTo('maria@example.test'));
        $d->refresh();
        $this->assertSame('sent', $d->status);
        $this->assertNotNull($d->sent_at);
        $this->assertSame(['approvals'], $d->blocks_rendered);
    }

    public function test_job_retry_after_sent_does_not_resend(): void
    {
        $d = $this->delivery();

        $this->run_job($d);
        $this->run_job($d);

        Mail::assertSent(DigestMail::class, 1);
    }

    public function test_empty_digest_is_skipped_not_sent(): void
    {
        SendFakeBlock::$data = null;
        $d = $this->delivery();

        $this->run_job($d);

        Mail::assertNothingSent();
        $this->assertSame('skipped', $d->fresh()->status);
        $this->assertSame('empty', $d->fresh()->skip_reason);
    }

    public function test_user_who_unsubscribed_after_queueing_is_not_emailed(): void
    {
        $d = $this->delivery();
        DigestSubscription::create(['user_id' => $this->user->id, 'digest_type_id' => $this->edition->digest_type_id, 'enabled' => false]);

        $this->run_job($d);

        Mail::assertNothingSent();
        $this->assertSame('unsubscribed', $d->fresh()->skip_reason);
    }

    public function test_a_throwing_composer_leaves_delivery_queued_for_the_retry(): void
    {
        $d = $this->delivery();
        $this->app->bind(DigestComposer::class, fn () => new class extends DigestComposer {
            public function compose(DigestEdition $edition, User $user): ?array { throw new \RuntimeException('smtp down'); }
        });

        try {
            $this->run_job($d);
            $this->fail('the job should rethrow so the queue retries it');
        } catch (\RuntimeException $e) {
            $this->assertSame('smtp down', $e->getMessage());
        }

        $this->assertSame('queued', $d->fresh()->status);
    }

    public function test_failure_marks_failed_and_counts(): void
    {
        $d = $this->delivery();

        (new SendDigestEmail($d->id))->failed(new \RuntimeException('smtp down'));

        $d->refresh();
        $this->assertSame('failed', $d->status);
        $this->assertStringContainsString('smtp down', $d->error);
        $this->assertSame(1, $this->edition->fresh()->failed_count);
    }

    public function test_edition_becomes_sent_when_all_settled(): void
    {
        $a = $this->delivery();
        $b = $this->delivery(User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'email' => 'jose@example.test']));

        $this->run_job($a);
        $this->assertSame('sending', $this->edition->fresh()->status, 'one delivery still queued');

        $this->run_job($b);
        $edition = $this->edition->fresh();
        $this->assertSame('sent', $edition->status);
        $this->assertSame(2, $edition->sent_count);
    }

    public function test_owner_is_alerted_when_too_many_sends_fail(): void
    {
        $ok = $this->delivery();
        $bad = $this->delivery(User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'email' => 'jose@example.test']));

        $this->run_job($ok);
        (new SendDigestEmail($bad->id))->failed(new \RuntimeException('smtp down'));

        Mail::assertSent(DigestFailureAlertMail::class, fn ($m) => $m->hasTo('owner@example.test'));
    }

    public function test_no_alert_when_everything_is_sent(): void
    {
        $this->run_job($this->delivery());

        Mail::assertNotSent(DigestFailureAlertMail::class);
    }

    public function test_pausing_stops_emails_already_in_the_queue_and_they_can_be_re_sent(): void
    {
        $d = $this->delivery();
        app(\App\Services\SystemSettings::class)->set('digests.paused', true, User::factory()->create());

        $this->run_job($d);

        Mail::assertNothingSent();
        $d->refresh();
        $this->assertSame('failed', $d->status);
        $this->assertStringContainsString('paused', $d->error);

        app(\App\Services\SystemSettings::class)->set('digests.paused', false, User::factory()->create());
        \Illuminate\Support\Facades\Queue::fake();
        $this->assertSame(1, app(DigestDispatcher::class)->requeueFailed($this->edition));
        $this->assertSame('queued', $d->fresh()->status);
    }
}
