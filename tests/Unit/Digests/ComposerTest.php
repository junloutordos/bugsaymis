<?php

namespace Tests\Unit\Digests;

use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Digest\Blocks\DigestBlock;
use App\Services\Digest\DigestComposer;
use App\Services\Digest\DigestPeriod;
use Tests\TestCase;

class ComposerApprovalsBlock implements DigestBlock
{
    public static ?array $data = ['count' => 3, 'items' => [], 'cta_url' => 'https://x.test/a'];

    public function key(): string { return 'approvals'; }
    public function label(): string { return 'Waiting for your action'; }
    public function view(): string { return 'emails.digest.blocks.approvals'; }
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array { return self::$data; }
}

class ComposerAnnouncementsBlock extends ComposerApprovalsBlock
{
    public static ?array $data = ['count' => 2, 'items' => [], 'cta_url' => 'https://x.test/n'];

    public function key(): string { return 'announcements'; }
    public function label(): string { return 'Announcements'; }
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array { return self::$data; }
}

class ComposerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['digests.blocks' => [
            'approvals' => ComposerApprovalsBlock::class,
            'announcements' => ComposerAnnouncementsBlock::class,
        ]]);
        ComposerApprovalsBlock::$data = ['count' => 3, 'items' => [], 'cta_url' => 'https://x.test/a'];
        ComposerAnnouncementsBlock::$data = ['count' => 2, 'items' => [], 'cta_url' => 'https://x.test/n'];
    }

    private function edition(?string $note = null): DigestEdition
    {
        $type = new DigestType(['key' => 'weekly', 'name' => 'Weekly roundup', 'cadence' => 'weekly', 'blocks' => ['approvals', 'announcements']]);
        $edition = new DigestEdition(['period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'label' => '30 Nov – 6 Dec 2026', 'editors_note' => $note]);
        $edition->setRelation('type', $type);

        return $edition;
    }

    public function test_compose_returns_null_when_all_blocks_empty(): void
    {
        ComposerApprovalsBlock::$data = null;
        ComposerAnnouncementsBlock::$data = null;

        $this->assertNull((new DigestComposer())->compose($this->edition(), new User()));
    }

    public function test_compose_subject_contains_period_label_and_headline(): void
    {
        $out = (new DigestComposer())->compose($this->edition(), new User());

        $this->assertSame('Weekly roundup · 30 Nov – 6 Dec 2026 · 3 waiting for your action', $out['subject']);
        $this->assertSame('30 Nov – 6 Dec 2026', $out['period_label']);
    }

    public function test_subject_omits_headline_without_approvals(): void
    {
        ComposerApprovalsBlock::$data = null;

        $out = (new DigestComposer())->compose($this->edition(), new User());

        $this->assertSame('Weekly roundup · 30 Nov – 6 Dec 2026', $out['subject']);
    }

    public function test_kpis_are_counts_of_known_blocks_capped_at_four(): void
    {
        $out = (new DigestComposer())->compose($this->edition('Happy new week!'), new User());

        $this->assertSame([['label' => 'Waiting for you', 'value' => '3'], ['label' => 'Announcements', 'value' => '2']], $out['kpis']);
        $this->assertSame('Happy new week!', $out['editors_note']);
        $this->assertSame(['approvals', 'announcements'], array_column($out['blocks'], 'key'));
    }

    private function morning(): DigestEdition
    {
        $type = new DigestType(['key' => 'daily', 'name' => 'Morning briefing', 'cadence' => 'daily', 'blocks' => ['approvals', 'announcements']]);
        $edition = new DigestEdition(['period_start' => '2026-12-04', 'period_end' => '2026-12-06', 'label' => 'Mon 7 Dec 2026']);
        $edition->setRelation('type', $type);

        return $edition;
    }

    public function test_the_morning_briefing_is_named_and_dated_for_the_day_it_arrives(): void
    {
        $out = (new DigestComposer())->compose($this->morning(), new User());

        $this->assertSame('Morning briefing · Mon 7 Dec · 3 waiting for you', $out['subject']);
        $this->assertSame('Monday, 7 December 2026', $out['period_label']);
        $this->assertSame('Here is what needs you today.', $out['lead']);
        $this->assertSame(['Needs your action', 'New since Friday'], array_column($out['blocks'], 'label'));
        $this->assertSame([['label' => 'Waiting for you', 'value' => '3'], ['label' => 'New', 'value' => '2']], $out['kpis']);
    }

    public function test_longer_summaries_are_grouped_into_now_looking_back_and_ahead(): void
    {
        $edition = $this->edition();
        $edition->type->blocks = ['announcements', 'approvals'];

        $out = (new DigestComposer())->compose($edition, new User());

        $this->assertSame(['approvals', 'announcements'], array_column($out['blocks'], 'key'));
        $this->assertSame(['Right now', 'Looking back · 30 Nov – 6 Dec 2026'], array_column($out['blocks'], 'group'));
        $this->assertSame('Here is your weekly roundup for 30 Nov – 6 Dec 2026.', $out['lead']);
    }
}
