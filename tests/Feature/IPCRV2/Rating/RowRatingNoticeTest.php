<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Mail\IpcrV2RowsToRateMail;
use App\Mail\IpcrV2StatusMail;
use App\Models\Division;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\IPCRV2\Rating\RowRatingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RowRatingNoticeTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private User $chief;
    private User $rater;
    private IpcrV2Record $record;
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->enableRowRaters();
        $division = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->chief = $this->person('Chief');
        $division->update(['division_chief_id' => $this->chief->id]);
        $this->rater = $this->person('Rater');
        $this->record = $this->record($this->person('Ratee', ['division_id' => $division->id]), 'Targets Approved', 1);
        foreach ([1, 2] as $n) {
            $this->items[] = $this->support($this->record, ['rater_id' => $this->rater->id]);
        }
    }

    private function submit(): void
    {
        app(IpcrV2WorkflowService::class)->transition($this->record->fresh(), IpcrV2WorkflowService::STATUS_FOR_RATING);
    }

    private function rateRow(int $index): void
    {
        app(RowRatingService::class)->rate($this->rater, $this->items[$index]->fresh(), ['quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4]);
    }

    private function sentTo(User $user): int
    {
        return Mail::queued(IpcrV2RowsToRateMail::class, fn ($mail) => $mail->recipient->is($user))->count();
    }

    public function test_a_rater_gets_one_notice_however_many_rows(): void
    {
        $this->submit();

        $this->assertSame(1, $this->sentTo($this->rater));
        $this->assertStringContainsString('2 rows', Mail::queued(IpcrV2RowsToRateMail::class)->first()->headline);
        $this->assertStringContainsString('2 rows', Mail::queued(IpcrV2RowsToRateMail::class)->first()->render());
    }

    public function test_the_division_chief_is_told_when_the_last_row_resolves_and_only_then(): void
    {
        $this->submit();
        $this->rateRow(0);
        $this->assertSame(0, $this->sentTo($this->chief));

        $this->rateRow(1);
        $this->rateRow(1);

        $this->assertSame(1, $this->sentTo($this->chief));
    }

    public function test_the_division_chief_is_told_a_row_needs_confirming(): void
    {
        $this->submit();

        app(RowRatingService::class)->requestNa($this->rater, $this->items[0]->fresh(), 'none due');

        $this->assertSame(1, $this->sentTo($this->chief));
    }

    public function test_older_records_send_nothing_new(): void
    {
        $this->enableRowRaters(['ipcr.row_raters_enabled' => false]);

        $this->submit();

        Mail::assertNotQueued(IpcrV2RowsToRateMail::class);
    }
}
