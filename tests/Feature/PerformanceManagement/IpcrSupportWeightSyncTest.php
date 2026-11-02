<?php

namespace Tests\Feature\PerformanceManagement;

use App\Models\Committee;
use App\Models\EmployeeFunction;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2GenerationService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\PerformanceManagement\CommitteeIpcrSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpcrSupportWeightSyncTest extends TestCase
{
    use RefreshDatabase;

    private AcademicTerm $term;
    private IPCRRatingPeriod $period;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $sy = SchoolYear::create(['name' => '2026-2027', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2027-03-31']);
        $this->term = AcademicTerm::create(['school_year_id' => $sy->id, 'name' => 'Full Term', 'term_type' => 'full_term', 'is_current' => true]);
        $this->period = IPCRRatingPeriod::create(['label' => 'FY2026-1', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $this->user = User::factory()->create();
    }

    private function seat(string $name): void
    {
        $c = Committee::create(['name' => $name]);
        FacultyCommitteeAssignment::create([
            'user_id' => $this->user->id, 'school_year_id' => $this->term->school_year_id, 'academic_term_id' => $this->term->id,
            'committee_id' => $c->id, 'committee_name' => $name, 'role' => 'member', 'status' => 'active',
        ]);
    }

    private function sync(): void
    {
        (new CommitteeIpcrSyncService())->syncForUser($this->user);
    }

    private function supportWeights(IpcrV2Record $r): array
    {
        return $r->fresh()->supportItems()->orderBy('id')->pluck('weight_percent', 'label')->map(fn ($w) => $w === null ? null : (float) $w)->all();
    }

    public function test_adding_a_committee_after_targets_exist_reshares_the_existing_items(): void
    {
        $this->seat('A'); $this->seat('B');
        $this->sync();
        $record = (new IpcrV2GenerationService())->generateTargets($this->user, $this->period);
        $this->assertSame(['A' => 50.0, 'B' => 50.0], $this->supportWeights($record));

        $this->seat('C');
        $this->sync();

        $w = $this->supportWeights($record);
        $this->assertSame([33.33, 33.33, 33.34], array_values($w));
        $this->assertEquals(100.0, round(array_sum($w), 2));
    }

    public function test_functions_added_and_removed_after_targets_are_approved_are_still_weighted(): void
    {
        $this->seat('A'); $this->seat('B');
        $this->sync();
        $record = (new IpcrV2Record())->newQuery()->find((new IpcrV2GenerationService())->generateTargets($this->user, $this->period)->id);
        $record->update(['status' => IpcrV2WorkflowService::STATUS_TARGETS_APPROVED]);

        $this->seat('C');
        $this->sync();
        $this->assertEquals(100.0, round(array_sum($this->supportWeights($record)), 2));
        $this->assertCount(3, $this->supportWeights($record));

        EmployeeFunction::where('user_id', $this->user->id)->where('label', 'B')->firstOrFail()->delete();

        $w = $this->supportWeights($record);
        $this->assertSame(['A', 'C'], array_keys($w));
        $this->assertEquals(100.0, round(array_sum($w), 2));
    }

    public function test_a_record_generated_before_support_weights_stays_unweighted(): void
    {
        $this->seat('A'); $this->seat('B');
        $this->sync();
        $record = (new IpcrV2GenerationService())->generateTargets($this->user, $this->period);
        $record->supportItems()->update(['weight_percent' => null]); // what a pre-existing record looks like

        $this->seat('C');
        $this->sync();

        $this->assertSame([null, null, null], array_values($this->supportWeights($record)));
    }

    public function test_core_weights_still_sum_to_100_when_a_core_function_is_removed_after_approval(): void
    {
        foreach (['One', 'Two', 'Three'] as $l) {
            EmployeeFunction::create(['user_id' => $this->user->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => $l, 'weight_mode' => 'auto']);
        }
        \App\Services\FunctionWeightBalancer::rebalance($this->user->id);
        $record = (new IpcrV2GenerationService())->generateTargets($this->user, $this->period);
        $record->update(['status' => IpcrV2WorkflowService::STATUS_TARGETS_APPROVED]);

        EmployeeFunction::where('label', 'Two')->firstOrFail()->delete();

        $this->assertEquals(100.0, round((float) $record->fresh()->coreItems()->sum('weight_percent'), 2));
        $this->assertSame(2, $record->fresh()->coreItems()->count());
    }

    private function supportAverage(array $items): ?float
    {
        $svc = new \App\Services\IPCRV2\IpcrV2RatingService();
        $m = new \ReflectionMethod($svc, 'weightedSupportAverage');
        $m->setAccessible(true);

        return $m->invoke($svc, collect($items)->map(fn ($i) => new \App\Models\IPCRV2\IpcrV2SupportItem($i)));
    }

    public function test_support_rating_is_function_weighted_when_every_item_has_a_weight(): void
    {
        // Function 1 split over two plan items (25 + 25) rated 5, function 2 (50) rated 3.
        $avg = $this->supportAverage([
            ['row_average' => 5, 'weight_percent' => 25],
            ['row_average' => 5, 'weight_percent' => 25],
            ['row_average' => 3, 'weight_percent' => 50],
        ]);
        $this->assertSame(4.0, $avg);
    }

    public function test_support_rating_falls_back_to_the_plain_average_when_any_weight_is_missing(): void
    {
        $avg = $this->supportAverage([
            ['row_average' => 5, 'weight_percent' => 25],
            ['row_average' => 5, 'weight_percent' => null],
            ['row_average' => 3, 'weight_percent' => 50],
        ]);
        $this->assertSame(4.33, $avg);
    }
}
