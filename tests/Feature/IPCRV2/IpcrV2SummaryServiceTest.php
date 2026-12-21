<?php

namespace Tests\Feature\IPCRV2;

use App\Models\AgencyOutcome;
use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\OPCR\OpcrIndicator;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2SummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpcrV2SummaryServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_builds_strategic_core_and_support_summary_rows(): void
    {
        IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $program = AgencyOutcome::create(['outcome' => 'A. STEM Secondary Education']);
        OpcrIndicator::create([
            'fiscal_year' => 2025, 'agency_outcome_id' => $program->id, 'description' => 'x',
            'rating_quality' => 5, 'rating_efficiency' => 4, 'rating_timeliness' => 5, 'rating_average' => 4.67,
        ]);

        $user = User::factory()->create();
        $period = IPCRRatingPeriod::first();
        $record = IpcrV2Record::create(['user_id' => $user->id, 'rating_period_id' => $period->id]);
        $record->coreItems()->create(['label' => 'Subject 1', 'weight_percent' => 100, 'row_average' => 4.0]);
        $record->coreItems()->create([
            'label' => 'IT Management', 'weight_percent' => 50, 'success_indicator' => 'x',
            'quality_rating' => 5, 'efficiency_rating' => 4, 'timeliness_rating' => 3, 'row_average' => 4.0,
        ]);
        $record->supportItems()->create([
            'label' => 'Committee', 'quality_rating' => 5, 'efficiency_rating' => 4, 'timeliness_rating' => 3, 'row_average' => 4.0,
        ]);

        $rows = (new IpcrV2SummaryService())->buildRows($record->fresh(['coreItems', 'supportItems']));

        $this->assertSame('A. STEM Secondary Education', $rows['strategic'][0]['label']);
        $this->assertEquals(5, $rows['strategic'][0]['quality']);
        $this->assertEquals(4.67, $rows['strategic'][0]['average']);
        $this->assertSame('Outstanding', $rows['strategic'][0]['equivalent']);

        $this->assertSame('Subject 1', $rows['core'][0]['label']);
        $this->assertNull($rows['core'][0]['quality']); // untagged/legacy row never carries quality_rating
        $this->assertEquals(4.0, $rows['core'][0]['average']);
        $this->assertSame('Very Satisfactory', $rows['core'][0]['equivalent']);

        $this->assertSame('IT Management', $rows['core'][1]['label']);
        $this->assertEquals(5, $rows['core'][1]['quality']); // WDP-tagged row's own rating now surfaces (previously hardcoded null)

        $this->assertSame('Committee', $rows['support'][0]['label']);
        $this->assertEquals(5, $rows['support'][0]['quality']);
        $this->assertEquals(4.0, $rows['support'][0]['average']);
    }

    public function test_a_function_tagged_to_multiple_wdps_collapses_to_one_averaged_summary_row(): void
    {
        $user = User::factory()->create();
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $user->id, 'rating_period_id' => $period->id]);
        $coreFunction = EmployeeFunction::create(['user_id' => $user->id, 'function_type' => 'core', 'source_type' => 'wdp', 'label' => 'IT Management', 'weight_percent' => 100]);
        $supportFunction = EmployeeFunction::create(['user_id' => $user->id, 'function_type' => 'support', 'source_type' => 'wdp', 'label' => 'Administrative']);

        $record->coreItems()->create([
            'employee_function_id' => $coreFunction->id, 'label' => 'IT Management', 'weight_percent' => 50,
            'success_indicator' => 'a', 'quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5.0,
        ]);
        $record->coreItems()->create([
            'employee_function_id' => $coreFunction->id, 'label' => 'IT Management', 'weight_percent' => 50,
            'success_indicator' => 'b', 'quality_rating' => 3, 'efficiency_rating' => 3, 'timeliness_rating' => 3, 'row_average' => 3.0,
        ]);
        $record->supportItems()->create([
            'employee_function_id' => $supportFunction->id, 'label' => 'Administrative', 'success_indicator' => 'a', 'row_average' => 4.0,
        ]);
        $record->supportItems()->create([
            'employee_function_id' => $supportFunction->id, 'label' => 'Administrative', 'success_indicator' => 'b', 'row_average' => 2.0,
        ]);

        $rows = (new IpcrV2SummaryService())->buildRows($record->fresh(['coreItems', 'supportItems']));

        $this->assertCount(1, $rows['core']);
        $this->assertSame('IT Management', $rows['core'][0]['label']);
        $this->assertEquals(4.0, $rows['core'][0]['quality']); // avg(5, 3)
        $this->assertEquals(4.0, $rows['core'][0]['average']); // avg(5.0, 3.0)

        $this->assertCount(1, $rows['support']);
        $this->assertSame('Administrative', $rows['support'][0]['label']);
        $this->assertEquals(3.0, $rows['support'][0]['average']); // avg(4.0, 2.0)
    }

    private function committeeFunction(User $user, int $seat, string $type): EmployeeFunction
    {
        return EmployeeFunction::create([
            'user_id' => $user->id, 'function_type' => $type, 'source_type' => EmployeeFunction::SOURCE_LOAD_ASSIGNMENT,
            'label' => "Committee {$seat}", 'sync_source_key' => "committee_assignment:{$seat}",
        ]);
    }

    public function test_all_committee_assignments_fold_into_one_weighted_row_per_band(): void
    {
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $user = User::factory()->create();
        $record = IpcrV2Record::create(['user_id' => $user->id, 'rating_period_id' => $period->id]);

        $subject = EmployeeFunction::create(['user_id' => $user->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'Subject 1']);
        $record->coreItems()->create(['employee_function_id' => $subject->id, 'label' => 'Subject 1', 'weight_percent' => 50, 'quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5.0]);
        // two committees with load units sit in Core, weighted 30 and 20
        $record->coreItems()->create(['employee_function_id' => $this->committeeFunction($user, 1, 'core')->id, 'label' => 'A COMMITTEE', 'weight_percent' => 30, 'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'row_average' => 4.0]);
        $record->coreItems()->create(['employee_function_id' => $this->committeeFunction($user, 2, 'core')->id, 'label' => 'B COMMITTEE', 'weight_percent' => 20, 'quality_rating' => 3, 'efficiency_rating' => 5, 'timeliness_rating' => 4, 'row_average' => 4.0]);
        // three committees without units sit in Support
        foreach ([3, 4, 5] as $seat) {
            $record->supportItems()->create(['employee_function_id' => $this->committeeFunction($user, $seat, 'support')->id, 'label' => "C{$seat}", 'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'row_average' => 4.0]);
        }

        $rows = (new IpcrV2SummaryService())->buildRows($record->fresh());

        $this->assertSame(['Subject 1', 'Committee Assignments (2)'], array_column($rows['core'], 'label'));
        $committee = $rows['core'][1];
        $this->assertEqualsWithDelta(3.6, $committee['quality'], 0.001);        // (4*30 + 3*20) / 50
        $this->assertEqualsWithDelta(4.4, $committee['efficiency'], 0.001);     // (4*30 + 5*20) / 50
        $this->assertEqualsWithDelta(4.0, $committee['timeliness'], 0.001);
        $this->assertEqualsWithDelta(4.0, $committee['average'], 0.001);
        $this->assertSame('Very Satisfactory', $committee['equivalent']);

        $this->assertSame(['Committee Assignments (3)'], array_column($rows['support'], 'label'));
        $this->assertEqualsWithDelta(4.0, $rows['support'][0]['average'], 0.001);
    }

    public function test_committee_row_sits_where_the_first_committee_was_and_other_rows_are_untouched(): void
    {
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $user = User::factory()->create();
        $record = IpcrV2Record::create(['user_id' => $user->id, 'rating_period_id' => $period->id]);

        $make = fn (string $label, ?EmployeeFunction $fn = null) => $record->supportItems()->create([
            'employee_function_id' => $fn?->id, 'label' => $label, 'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'row_average' => 4.0,
        ]);
        $make('First Duty');
        $make('X1', $this->committeeFunction($user, 1, 'support'));
        $make('Middle Duty');
        $make('X2', $this->committeeFunction($user, 2, 'support'));

        $labels = array_column((new IpcrV2SummaryService())->buildRows($record->fresh())['support'], 'label');

        $this->assertSame(['First Duty', 'Committee Assignments (2)', 'Middle Duty'], $labels);
    }

    public function test_unweighted_committee_items_use_a_plain_average_and_the_final_rating_is_untouched(): void
    {
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $user = User::factory()->create();
        $record = IpcrV2Record::create(['user_id' => $user->id, 'rating_period_id' => $period->id]);
        foreach ([[1, 5.0], [2, 3.0]] as [$seat, $rating]) {
            $record->supportItems()->create(['employee_function_id' => $this->committeeFunction($user, $seat, 'support')->id, 'label' => "C{$seat}",
                'quality_rating' => $rating, 'efficiency_rating' => $rating, 'timeliness_rating' => $rating, 'row_average' => $rating]);
        }
        $before = (new \App\Services\IPCRV2\IpcrV2RatingService())->computeFinalRating($record->fresh());

        $rows = (new IpcrV2SummaryService())->buildRows($record->fresh());

        $this->assertEqualsWithDelta(4.0, $rows['support'][0]['average'], 0.001);
        $this->assertSame($before, (new \App\Services\IPCRV2\IpcrV2RatingService())->computeFinalRating($record->fresh()));
    }

    public function test_the_printout_has_one_committee_row_in_the_rating_summary(): void
    {
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $user = User::factory()->create();
        $record = IpcrV2Record::create(['user_id' => $user->id, 'rating_period_id' => $period->id]);
        foreach ([1, 2, 3] as $seat) {
            $record->supportItems()->create(['employee_function_id' => $this->committeeFunction($user, $seat, 'support')->id, 'label' => "Committee {$seat}",
                'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'row_average' => 4.0]);
        }

        $html = app(\App\Services\IPCRV2\IpcrV2PdfService::class)->renderHtml($record->fresh());
        $summary = substr($html, strpos($html, 'Rating Summary'));

        $this->assertSame(1, substr_count($summary, 'Committee Assignments (3)'));
        $this->assertSame(0, substr_count($summary, '>Committee 1<'));
        $this->assertStringContainsString('>Committee 1<', substr($html, 0, strpos($html, 'Rating Summary')));   // the item table above still lists each one
    }
}
