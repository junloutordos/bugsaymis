<?php

namespace Tests\Feature\Digests\Blocks;

use App\Models\AppVersion;
use App\Models\User;
use App\Services\Digest\Blocks\WhatsNewBlock;

class WhatsNewBlockTest extends BlockTestCase
{
    private function version(string $v, string $date, bool $visible = true): AppVersion
    {
        return AppVersion::create(['version' => $v, 'date' => $date, 'remarks' => 'Faster approvals and a cleaner inbox.',
            'changes' => ['features' => [], 'fixes' => [], 'improvements' => []], 'is_current' => false, 'is_visible' => $visible]);
    }

    public function test_returns_null_when_no_release_in_period(): void
    {
        $this->version('9.8.1', '2030-02-01');

        $this->assertNull((new WhatsNewBlock())->build(User::factory()->create(), $this->period('2030-01-01', '2030-01-07'), 'weekly'));
    }

    public function test_lists_visible_releases_in_the_period(): void
    {
        $this->version('9.9.1', '2030-01-02');
        $this->version('9.9.2', '2030-01-03', false);

        $data = (new WhatsNewBlock())->build(User::factory()->create(), $this->period('2030-01-01', '2030-01-07'), 'weekly');

        $this->assertSame(1, $data['count']);
        $this->assertSame('Atlas 9.9.1', $data['items'][0]['title']);
        $this->assertSame('Faster approvals and a cleaner inbox.', $data['items'][0]['meta']);
    }
}
