<?php

namespace Tests\Unit\Rewards;

use App\Models\PraiseAppeal;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Models\Reward;
use App\Models\User;
use App\Services\Rewards\PraiseAnnualReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseAnnualReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraiseAnnualReportService
    {
        return app(PraiseAnnualReportService::class);
    }

    /**
     * `created_at` is not in PraiseNomination's $fillable, so create() silently
     * drops it and Eloquent auto-stamps "now" — overwrite it with a raw update
     * so year-scoped queries in the test actually exercise different years.
     */
    private function backdate(string $table, int $id, string $date): void
    {
        DB::table($table)->where('id', $id)->update(['created_at' => $date]);
    }

    public function test_compile_reports_totals_for_the_given_year(): void
    {
        $type = PraiseAwardType::create(['code' => 'REPORT-TEST', 'name' => 'Teaching']);
        $awarded = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_AWARDED,
        ]);
        $this->backdate('praise_nominations', $awarded->id, '2026-03-01');
        Reward::create(['nomination_id' => $awarded->id, 'award_date' => '2026-03-15', 'incentive_type' => 'cash', 'incentive_value' => 10000]);
        $rejected = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_REJECTED,
        ]);
        $this->backdate('praise_nominations', $rejected->id, '2026-05-01');
        $lastYear = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);
        $this->backdate('praise_nominations', $lastYear->id, '2025-12-01');

        $forward = PraiseSystemForward::create(['nomination_id' => $awarded->id, 'forwarded_by' => User::factory()->create()->id, 'forwarded_at' => '2026-04-01', 'status' => 'approved']);
        PraiseAppeal::create(['nomination_id' => $awarded->id, 'scope' => 'campus', 'filed_by' => User::factory()->create()->id, 'filed_at' => '2026-04-10', 'reason' => 'x', 'status' => 'granted']);

        $report = $this->service()->compile(2026);

        $this->assertSame(2, $report['summary']['total_nominations']);
        $this->assertSame(1, $report['summary']['total_awarded']);
        $this->assertSame(1, $report['system_forwards']['total']);
        $this->assertSame(1, $report['system_forwards']['by_status']['approved']);
        $this->assertSame(1, $report['appeals']['total']);
        $this->assertSame(1, $report['appeals']['by_status']['granted']);
        $this->assertEquals(10000.0, (float) $report['incentives']['total_value']);
    }
}
