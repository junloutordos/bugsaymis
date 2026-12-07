<?php

namespace Tests\Feature\Digests;

use App\Jobs\SendDigestEmail;
use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestSubscription;
use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Digest\DigestDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DispatchTest extends TestCase
{
    use RefreshDatabase;

    private function monday(string $time = '07:00'): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-12-07 {$time}", 'Asia/Manila');
    }

    private function weekly(array $attrs = []): DigestType
    {
        return DigestType::create(array_merge([
            'key' => 'weekly', 'name' => 'Weekly roundup', 'cadence' => 'weekly', 'blocks' => ['approvals'],
            'rollout_mode' => 'everyone', 'enabled' => true, 'default_on' => true,
        ], $attrs));
    }

    private function staff(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    public function test_dispatch_creates_one_edition_and_is_idempotent(): void
    {
        Queue::fake();
        $this->weekly();
        $this->staff();
        $this->staff();
        $dispatcher = app(DigestDispatcher::class);

        $editions = $dispatcher->dispatchDue($this->monday());
        $dispatcher->dispatchDue($this->monday('07:10'));

        $this->assertCount(1, $editions);
        $this->assertSame(1, DigestEdition::count());
        $edition = DigestEdition::first();
        $this->assertSame('2026-11-30', $edition->period_start->toDateString());
        $this->assertSame('2026-12-06', $edition->period_end->toDateString());
        $this->assertSame('sending', $edition->status);
        $this->assertSame(2, DigestDelivery::where('status', 'queued')->count());
        Queue::assertPushed(SendDigestEmail::class, 2);
    }

    public function test_jobs_are_staggered_on_the_bulk_queue(): void
    {
        Queue::fake();
        config(['digests.stagger_seconds' => 5]);
        $this->weekly();
        $this->staff();
        $this->staff();
        $this->staff();

        app(DigestDispatcher::class)->dispatchDue($this->monday());

        $delays = Queue::pushed(SendDigestEmail::class)->map(fn ($j) => $j->delay instanceof \DateTimeInterface ? $j->delay->getTimestamp() : $j->delay)->values();
        $this->assertCount(3, $delays->unique(), 'each recipient gets a later slot');
        Queue::assertPushedOn('bulk', SendDigestEmail::class);
    }

    public function test_not_due_creates_nothing(): void
    {
        Queue::fake();
        $this->weekly();
        $this->staff();

        app(DigestDispatcher::class)->dispatchDue($this->monday('06:59'));

        $this->assertSame(0, DigestEdition::count());
        Queue::assertNothingPushed();
    }

    public function test_disabled_type_is_ignored(): void
    {
        Queue::fake();
        $this->weekly(['enabled' => false]);
        $this->staff();

        app(DigestDispatcher::class)->dispatchDue($this->monday());

        $this->assertSame(0, DigestEdition::count());
    }

    public function test_unsubscribed_gets_skipped_delivery_with_reason(): void
    {
        Queue::fake();
        $type = $this->weekly();
        $in = $this->staff();
        $out = $this->staff();
        DigestSubscription::create(['user_id' => $out->id, 'digest_type_id' => $type->id, 'enabled' => false]);

        app(DigestDispatcher::class)->dispatchDue($this->monday());

        $this->assertSame('queued', DigestDelivery::where('user_id', $in->id)->value('status'));
        $skipped = DigestDelivery::where('user_id', $out->id)->first();
        $this->assertSame('skipped', $skipped->status);
        $this->assertSame('unsubscribed', $skipped->skip_reason);
        Queue::assertPushed(SendDigestEmail::class, 1);
        $this->assertSame(1, DigestEdition::first()->skipped_count);
    }

    public function test_command_dispatches_due_digests(): void
    {
        Queue::fake();
        $this->weekly();
        $this->staff();
        $this->travelTo($this->monday()->toDateTime());

        $this->artisan('digests:dispatch')->assertExitCode(0);

        Queue::assertPushed(SendDigestEmail::class, 1);
    }

    public function test_forced_redispatch_only_requeues_unsent_deliveries(): void
    {
        Queue::fake();
        $this->weekly();
        $a = $this->staff();
        $b = $this->staff();
        $dispatcher = app(DigestDispatcher::class);
        $dispatcher->dispatchDue($this->monday());
        $edition = DigestEdition::first();
        DigestDelivery::where('user_id', $a->id)->update(['status' => 'sent']);
        DigestDelivery::where('user_id', $b->id)->update(['status' => 'failed']);
        Queue::fake();

        $dispatcher->dispatchEdition($edition, true);

        Queue::assertPushed(SendDigestEmail::class, 1);
        $this->assertSame('queued', DigestDelivery::where('user_id', $b->id)->value('status'));
        $this->assertSame('sent', DigestDelivery::where('user_id', $a->id)->value('status'));
    }
}
