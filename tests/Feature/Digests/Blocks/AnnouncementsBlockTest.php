<?php

namespace Tests\Feature\Digests\Blocks;

use App\Models\Administration\Announcement;
use App\Models\User;
use App\Services\Digest\Blocks\AnnouncementsBlock;

class AnnouncementsBlockTest extends BlockTestCase
{
    private function announce(string $title, string $when, string $audience = 'employees', string $status = 'published'): Announcement
    {
        return Announcement::create([
            'title' => $title, 'body' => 'Body', 'audience' => $audience, 'status' => $status,
            'published_at' => $when, 'created_by' => User::factory()->create()->id,
        ]);
    }

    public function test_returns_null_when_nothing_in_period(): void
    {
        $this->announce('Too old', '2026-11-01 09:00:00');

        $this->assertNull((new AnnouncementsBlock())->build(User::factory()->create(), $this->period(), 'weekly'));
    }

    public function test_lists_published_announcements_in_the_period(): void
    {
        $a = $this->announce('Flag ceremony moved', '2026-12-02 09:00:00');
        $this->announce('Draft memo', '2026-12-02 09:00:00', 'employees', 'draft');

        $data = (new AnnouncementsBlock())->build(User::factory()->create(), $this->period(), 'weekly');

        $this->assertSame(1, $data['count']);
        $this->assertSame('Flag ceremony moved', $data['items'][0]['title']);
        $this->assertSame(route('announcements.show', $a->id), $data['items'][0]['url']);
        $this->assertSame(route('announcements.index'), $data['cta_url']);
    }

    public function test_respects_audience(): void
    {
        $mine = User::factory()->create();
        $other = User::factory()->create();
        $targeted = $this->announce('Just for one person', '2026-12-03 09:00:00', 'specific');
        $targeted->targets()->attach($other->id);
        $this->announce('Parents only', '2026-12-03 09:00:00', 'parents');

        $this->assertNull((new AnnouncementsBlock())->build($mine, $this->period(), 'weekly'));
        $this->assertSame(1, (new AnnouncementsBlock())->build($other, $this->period(), 'weekly')['count']);
    }

    public function test_period_end_day_is_inclusive(): void
    {
        $this->announce('Last day', '2026-12-06 23:30:00');

        $this->assertSame(1, (new AnnouncementsBlock())->build(User::factory()->create(), $this->period(), 'weekly')['count']);
    }
}
