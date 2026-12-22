<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Services\IPCRV2\Rating\RowScoring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RowScoringTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private function scoring(): RowScoring
    {
        return app(RowScoring::class);
    }

    public function test_a_column_that_is_not_applicable_is_left_out_of_the_average(): void
    {
        $item = $this->support($this->record($this->person('A')), ['na_columns' => ['efficiency'], 'quality_rating' => 5, 'timeliness_rating' => 4]);

        $this->assertSame(['quality', 'timeliness'], $this->scoring()->applicable($item));
        $this->assertSame(4.5, $this->scoring()->average($item));
        $this->assertSame('rated', $this->scoring()->state($item));
    }

    public function test_the_work_plan_ticks_apply_before_submission_and_the_snapshot_after(): void
    {
        $plan = $this->plan('P', ['timeliness_applies' => false]);
        $record = $this->record($this->person('A'), 'Targets Approved', 1);
        $live = $this->support($record, ['work_distribution_plan_id' => $plan->id]);
        $frozen = $this->support($record, ['work_distribution_plan_id' => $plan->id, 'plan_na_columns' => ['quality']]);

        $this->assertSame(['quality', 'efficiency'], $this->scoring()->applicable($live));
        $this->assertSame(['efficiency', 'timeliness'], $this->scoring()->applicable($frozen));
    }

    public function test_the_teaching_rubric_shares_out_the_percentages_of_what_applies(): void
    {
        $item = $this->core($this->record($this->person('A')), [
            'success_indicator' => null, 'na_columns' => ['im_development'],
            'student_feedback_rating' => 5, 'supervisor_feedback_rating' => 4, 'timeliness_rating' => 3,
        ]);

        // (5*30 + 4*20 + 3*30) / 80
        $this->assertSame(4.0, $this->scoring()->average($item));
    }

    public function test_an_applicable_column_without_a_score_leaves_the_row_open(): void
    {
        $item = $this->support($this->record($this->person('A')), ['quality_rating' => 5, 'timeliness_rating' => 4]);

        $this->assertNull($this->scoring()->average($item));
        $this->assertSame('open', $this->scoring()->state($item));
    }

    public function test_a_student_evaluation_row_without_a_result_stays_open(): void
    {
        $item = $this->core($this->record($this->person('A')), ['success_indicator' => 'Teaching Performance Evaluation Tool by Students', 'efficiency_rating' => 5, 'timeliness_rating' => 5]);

        $this->assertNull($this->scoring()->average($item));
        $this->assertSame('open', $this->scoring()->state($item->fresh()));
    }

    public function test_not_applicable_rows_are_pending_until_confirmed_and_never_score(): void
    {
        $record = $this->record($this->person('A'));
        $asked = $this->support($record, ['na_requested_by' => $record->user_id, 'na_reason' => 'no activity']);
        $confirmed = $this->core($record, [
            'success_indicator' => 'Teaching Performance Evaluation Tool by Students', 'efficiency_rating' => 5, 'timeliness_rating' => 5,
            'student_eval_q' => 5, 'na_requested_by' => $record->user_id, 'na_confirmed_at' => now(),
        ]);

        $this->assertSame('na_pending', $this->scoring()->state($asked));
        $this->assertSame('not_applicable', $this->scoring()->state($confirmed));
        $this->assertNull($confirmed->fresh()->row_average);
    }

    public function test_the_self_average_ignores_not_applicable_columns(): void
    {
        $item = $this->support($this->record($this->person('A')), ['na_columns' => ['quality'], 'self_efficiency_rating' => 4, 'self_timeliness_rating' => 4]);

        $this->assertSame(4.0, $this->scoring()->average($item, 'self_'));
    }
}
