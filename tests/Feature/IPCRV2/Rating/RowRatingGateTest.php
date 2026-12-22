<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\AgencyOutcome;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\OPCR\OpcrIndicator;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2RatingService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RowRatingGateTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;
    use \Tests\Support\AssumesSignerPin;

    private User $rater;
    private IpcrV2Record $record;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->enableRowRaters();
        $this->rater = $this->person('Rater');
        $this->record = $this->record($this->person('Ratee'));
    }

    private function rated(array $attributes = []): array
    {
        return $attributes + ['rater_id' => $this->rater->id, 'quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5];
    }

    private function opcr(float $rating): void
    {
        OpcrIndicator::create(['fiscal_year' => 2025, 'agency_outcome_id' => AgencyOutcome::create(['outcome' => 'A'])->id, 'description' => 'x', 'rating_average' => $rating]);
    }

    private function submitToPmt(): void
    {
        app(IpcrV2WorkflowService::class)->transition($this->record->fresh(), IpcrV2WorkflowService::STATUS_RATED);
    }

    private function refusal(callable $action): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }
        $this->fail('Expected a refusal.');
    }

    public function test_it_cannot_move_on_while_a_row_is_open_pending_or_without_a_rater(): void
    {
        $this->core($this->record, $this->rated());
        $this->support($this->record, ['rater_id' => $this->rater->id]);
        $this->support($this->record, ['rater_id' => $this->rater->id, 'na_requested_by' => $this->rater->id]);
        $this->support($this->record, []);

        $this->assertStringContainsString('3 rows', $this->refusal(fn () => $this->submitToPmt()));
        $this->assertSame('Submitted for Rating', $this->record->fresh()->status);
    }

    public function test_it_moves_on_when_every_row_is_rated_or_confirmed_not_applicable(): void
    {
        $this->core($this->record, $this->rated());
        $this->support($this->record, ['rater_id' => $this->rater->id, 'na_requested_by' => $this->rater->id, 'na_confirmed_at' => now()]);

        $this->submitToPmt();

        $this->assertSame('Rated & For PMT Review', $this->record->fresh()->status);
    }

    public function test_the_gate_can_be_switched_off(): void
    {
        $this->enableRowRaters(['ipcr.require_all_rows_rated' => false]);
        $this->support($this->record, ['rater_id' => $this->rater->id]);

        $this->submitToPmt();

        $this->assertSame('Rated & For PMT Review', $this->record->fresh()->status);
    }

    public function test_a_part_that_is_entirely_not_applicable_shares_its_weight(): void
    {
        $this->opcr(4);
        $this->core($this->record, ['na_confirmed_at' => now()]);
        $this->support($this->record, $this->rated());

        // strategic 30 and support 20: (4*30 + 5*20) / 50
        $this->assertSame(4.4, app(IpcrV2RatingService::class)->computeFinalRating($this->record->fresh()));
    }

    public function test_a_part_with_no_rows_is_treated_the_same_way(): void
    {
        $this->opcr(4);
        $this->core($this->record, $this->rated());

        // strategic 30 and core 50: (4*30 + 5*50) / 80
        $this->assertSame(4.63, app(IpcrV2RatingService::class)->computeFinalRating($this->record->fresh()));
    }

    public function test_an_older_record_still_counts_a_missing_part_as_zero(): void
    {
        $this->opcr(4);
        $this->record->update(['rating_rules_version' => 1]);
        $this->core($this->record, $this->rated());

        $this->assertSame(3.7, app(IpcrV2RatingService::class)->computeFinalRating($this->record->fresh()));
    }

    public function test_signing_is_refused_when_nothing_of_the_employees_work_is_rated(): void
    {
        $this->opcr(4);
        $this->support($this->record, ['na_confirmed_at' => now()]);
        $this->record->update(['status' => 'Submitted to PMT']);

        $this->assertStringContainsString('no rated', $this->refusal(fn () => app(IpcrV2WorkflowService::class)->finalize($this->record->fresh(), $this->rater)));
    }

    public function test_signing_is_refused_while_the_opcr_rating_is_missing(): void
    {
        $this->core($this->record, $this->rated());
        $this->record->update(['status' => 'Submitted to PMT']);

        $this->assertStringContainsString('OPCR', $this->refusal(fn () => app(IpcrV2WorkflowService::class)->finalize($this->record->fresh(), $this->rater)));
        $this->assertSame('Submitted to PMT', $this->record->fresh()->status);
    }
}
