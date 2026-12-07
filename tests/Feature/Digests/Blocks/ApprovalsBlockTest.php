<?php

namespace Tests\Feature\Digests\Blocks;

use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\Digest\Blocks\ApprovalsBlock;

class FakeInbox extends ApprovalInboxService
{
    public static array $tabs = [];
    public static ?int $askedFor = null;

    public function __construct(private User $who, bool $personal = false)
    {
        parent::__construct($who, $personal);
        self::$askedFor = $who->id;
    }

    public function getPendingItems(): array
    {
        return self::$tabs;
    }
}

class ApprovalsBlockTest extends BlockTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeInbox::$tabs = [];
        FakeInbox::$askedFor = null;
        $this->app->bind(ApprovalInboxService::class, fn ($app, $params) => new FakeInbox($params['user']));
    }

    public function test_returns_null_when_nothing_is_waiting(): void
    {
        $this->assertNull((new ApprovalsBlock())->build(User::factory()->create(), $this->period(), 'weekly'));
    }

    public function test_counts_only_items_waiting_on_that_user(): void
    {
        $user = User::factory()->create();
        FakeInbox::$tabs = [
            ['type' => 'leave', 'label' => 'Leave applications', 'count' => 2, 'items' => [['overdue' => true, 'title' => 'SECRET LEAVE DETAIL'], ['overdue' => false]]],
            ['type' => 'itjr', 'label' => 'IT job requests', 'count' => 1, 'items' => [['overdue' => false]]],
        ];

        $data = (new ApprovalsBlock())->build($user, $this->period(), 'weekly');

        $this->assertSame($user->id, FakeInbox::$askedFor);
        $this->assertSame(3, $data['count']);
        $this->assertSame('Leave applications', $data['items'][0]['title']);
        $this->assertSame('2 waiting · 1 overdue', $data['items'][0]['meta']);
        $this->assertSame('1 waiting', $data['items'][1]['meta']);
        $this->assertSame(route('approvals.inbox'), $data['cta_url']);
        $this->assertStringNotContainsString('SECRET LEAVE DETAIL', json_encode($data), 'only tab labels and counts, never item details');
    }

    public function test_items_are_capped_at_five(): void
    {
        $tabs = [];
        foreach (range(1, 7) as $i) {
            $tabs[] = ['type' => "t$i", 'label' => "Tab $i", 'count' => $i, 'items' => []];
        }
        FakeInbox::$tabs = $tabs;

        $data = (new ApprovalsBlock())->build(User::factory()->create(), $this->period(), 'weekly');

        $this->assertCount(5, $data['items']);
        $this->assertSame(28, $data['count']);
        $this->assertSame('Tab 7', $data['items'][0]['title'], 'largest first');
    }
}
