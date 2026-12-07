<?php

namespace Tests\Unit\Digests;

use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Digest\Blocks\DigestBlock;
use App\Services\Digest\BlockRegistry;
use App\Services\Digest\DigestPeriod;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class FakeFullBlock implements DigestBlock
{
    public function key(): string { return 'full'; }
    public function label(): string { return 'Full block'; }
    public function view(): string { return 'emails.digest.blocks.full'; }
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array { return ['count' => 2, 'type' => $typeKey]; }
}

class FakeEmptyBlock extends FakeFullBlock
{
    public function key(): string { return 'empty'; }
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array { return null; }
}

class FakeThrowingBlock extends FakeFullBlock
{
    public function key(): string { return 'boom'; }
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array { throw new \RuntimeException('block exploded'); }
}

class BlockRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['digests.blocks' => [
            'full' => FakeFullBlock::class,
            'empty' => FakeEmptyBlock::class,
            'boom' => FakeThrowingBlock::class,
        ]]);
    }

    private function period(): DigestPeriod
    {
        $d = CarbonImmutable::parse('2026-12-06', 'Asia/Manila');

        return new DigestPeriod($d, $d, 'Sun 6 Dec 2026');
    }

    private function type(array $blocks): DigestType
    {
        return new DigestType(['key' => 'weekly', 'cadence' => 'weekly', 'blocks' => $blocks]);
    }

    public function test_get_returns_the_registered_block(): void
    {
        $this->assertInstanceOf(FakeFullBlock::class, BlockRegistry::get('full'));
        $this->assertSame(['full', 'empty', 'boom'], array_keys(BlockRegistry::all()));
    }

    public function test_build_for_drops_null_blocks_and_keeps_order(): void
    {
        $out = BlockRegistry::buildFor($this->type(['empty', 'full']), new User(), $this->period());

        $this->assertCount(1, $out);
        $this->assertSame('full', $out[0]['key']);
        $this->assertSame('Full block', $out[0]['label']);
        $this->assertSame('emails.digest.blocks.full', $out[0]['view']);
        $this->assertSame(['count' => 2, 'type' => 'weekly'], $out[0]['data']);
    }

    public function test_throwing_block_is_skipped_and_others_render(): void
    {
        $out = BlockRegistry::buildFor($this->type(['boom', 'full']), new User(), $this->period());

        $this->assertSame(['full'], array_column($out, 'key'));
    }

    public function test_unknown_key_is_ignored(): void
    {
        $out = BlockRegistry::buildFor($this->type(['nope', 'full']), new User(), $this->period());

        $this->assertSame(['full'], array_column($out, 'key'));
    }
}
