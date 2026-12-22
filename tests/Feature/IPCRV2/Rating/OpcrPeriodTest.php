<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\AgencyOutcome;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\OPCR\OpcrIndicator;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2RatingService;
use App\Services\IPCRV2\IpcrV2SummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A late signature must not pick up the OPCR of whichever period happens to be current. */
class OpcrPeriodTest extends TestCase
{
    use RefreshDatabase;

    private IpcrV2Record $record;

    protected function setUp(): void
    {
        parent::setUp();
        $old = IPCRRatingPeriod::create(['label' => '2026', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => false]);
        IPCRRatingPeriod::create(['label' => '2027', 'year' => 2027, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $outcome = AgencyOutcome::create(['outcome' => 'A. Program']);
        OpcrIndicator::create(['fiscal_year' => 2025, 'agency_outcome_id' => $outcome->id, 'description' => 'FY2025', 'rating_average' => 5.0]);
        OpcrIndicator::create(['fiscal_year' => 2026, 'agency_outcome_id' => $outcome->id, 'description' => 'FY2026', 'rating_average' => 1.0]);
        $this->record = IpcrV2Record::create(['user_id' => User::factory()->create()->id, 'rating_period_id' => $old->id]);
        $this->record->coreItems()->create(['label' => 'x', 'weight_percent' => 100, 'row_average' => 4.0]);
        $this->record->supportItems()->create(['label' => 'y', 'row_average' => 3.0]);
    }

    public function test_the_final_rating_uses_the_opcr_of_the_year_before_the_records_own_period(): void
    {
        // 0.30*5 + 0.50*4 + 0.20*3 = 4.10; the current period's year would give 2.90.
        $this->assertEqualsWithDelta(4.1, app(IpcrV2RatingService::class)->computeFinalRating($this->record->fresh()), 0.01);
    }

    public function test_the_summary_shows_that_years_strategic_indicators(): void
    {
        $rows = app(IpcrV2SummaryService::class)->buildRows($this->record->fresh());

        $this->assertEqualsWithDelta(5.0, $rows['strategic'][0]['average'], 0.01);
    }
}
