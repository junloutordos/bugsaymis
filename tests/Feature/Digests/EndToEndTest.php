<?php

namespace Tests\Feature\Digests;

use App\Mail\DigestMail;
use App\Models\Administration\Announcement;
use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class E2eInbox extends ApprovalInboxService
{
    public function __construct(private User $who, bool $personal = false)
    {
        parent::__construct($who, $personal);
    }

    public function getPendingItems(): array
    {
        return [['type' => 'leave', 'label' => 'Leave applications', 'count' => 3, 'items' => [['overdue' => false, 'title' => 'x']]]];
    }
}

class EndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_weekly_digest_end_to_end(): void
    {
        config(['queue.default' => 'sync', 'digests.stagger_seconds' => 0, 'digests.blocks' => [
            'approvals' => \App\Services\Digest\Blocks\ApprovalsBlock::class,
            'announcements' => \App\Services\Digest\Blocks\AnnouncementsBlock::class,
        ]]);
        Mail::fake();
        $this->app->bind(ApprovalInboxService::class, fn ($app, $params) => new E2eInbox($params['user']));

        DigestType::create(['key' => 'weekly', 'name' => 'Weekly roundup', 'cadence' => 'weekly', 'blocks' => ['approvals', 'announcements'], 'rollout_mode' => 'everyone', 'default_on' => true]);
        $staff = User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'email' => 'staff@example.test']);
        $quiet = User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'email' => 'quiet@example.test']);
        $quiet->forceFill(['suspended_at' => now()])->save();
        Announcement::create(['title' => 'Flag ceremony moved', 'body' => 'b', 'audience' => 'employees', 'status' => 'published', 'published_at' => '2026-12-09 09:00:00', 'created_by' => $staff->id]);

        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-14 07:00', 'Asia/Manila')->toDateTime());

        $this->artisan('digests:dispatch')->assertSuccessful();

        Mail::assertSent(DigestMail::class, fn ($m) => $m->hasTo('staff@example.test'));
        Mail::assertNotSent(DigestMail::class, fn ($m) => $m->hasTo('quiet@example.test'));
        $sent = Mail::sent(DigestMail::class)->first();
        $this->assertStringContainsString('Leave applications', $sent->render());
        $this->assertStringContainsString('Flag ceremony moved', $sent->render());

        $edition = DigestEdition::sole();
        $this->assertSame('sent', $edition->status);
        $this->assertSame('2026-12-07', $edition->period_start->toDateString());
        $this->assertSame('sent', DigestDelivery::where('user_id', $staff->id)->value('status'));
        $this->assertSame('skipped', DigestDelivery::where('user_id', $quiet->id)->value('status'));

        $before = Mail::sent(DigestMail::class)->count();
        $this->artisan('digests:dispatch')->assertSuccessful();

        $this->assertSame($before, Mail::sent(DigestMail::class)->count(), 'a second run sends nothing');
        $this->assertSame(1, DigestEdition::count());
    }
}
