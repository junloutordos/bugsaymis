<?php

namespace Tests\Feature\IPCRV2;

use App\Models\Accomplishment;
use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2MonitoringReportService;
use App\Services\IPCRV2\IpcrV2MonitoringService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonitoringReportTest extends TestCase
{
    use RefreshDatabase;

    private IPCRRatingPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-01');
        $this->period = IPCRRatingPeriod::create([
            'label' => 'Jan–Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true,
            'start_date' => '2026-01-01', 'end_date' => '2026-06-30',
            'progress_cadence' => 'off', // isolate roll-up/report content from progress-report rules
        ]);
    }

    private function viewer(string $role): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'ipcr.v2.view'], ['module' => 'IPCR V2', 'description' => 'x'])->id]);
        $u = User::factory()->create();
        $u->roles()->attach($r->id);

        return $u;
    }

    /** @return array{0: IpcrV2Record, 1: IpcrV2CoreItem} */
    private function record(User $emp): array
    {
        $rec = IpcrV2Record::create(['user_id' => $emp->id, 'rating_period_id' => $this->period->id, 'status' => IpcrV2WorkflowService::STATUS_TARGETS_APPROVED, 'target_approved_at' => '2026-01-15']);

        return [$rec, IpcrV2CoreItem::create(['ipcr_v2_id' => $rec->id, 'label' => 'Teach', 'weight_percent' => 50])];
    }

    public function test_campus_rollup_groups_by_division_with_lagging_units_first(): void
    {
        $hr = $this->viewer('HR');
        $good = Division::create(['division_name' => 'CID', 'acronym' => 'CID']);
        $lagging = Division::create(['division_name' => 'FAD', 'acronym' => 'FAD']);

        $a = User::factory()->create(['division_id' => $good->id]);
        [, $item] = $this->record($a);
        Accomplishment::create(['user_id' => $a->id, 'ipcr_v2_core_item_id' => $item->id, 'accomplishment_date' => '2026-02-27', 'description' => 'x']);
        $b = User::factory()->create(['division_id' => $lagging->id]);
        $this->record($b); // nothing logged, 33% elapsed -> needs attention

        $svc = app(IpcrV2MonitoringService::class);
        $rollup = $svc->rollup($svc->rows($hr, ['period_id' => $this->period->id]), $hr);

        $this->assertSame(['FAD', 'CID'], array_column($rollup, 'label'));
        $this->assertSame(0, $rollup[0]['pct_ok']);
        $this->assertSame(100, $rollup[1]['pct_ok']);
        $this->assertSame(1, $rollup[0]['no_activity']);
    }

    public function test_a_single_group_has_no_rollup(): void
    {
        $head = $this->viewer('Faculty');
        $office = Office::create(['name' => 'Math Unit', 'unit_head' => $head->id]);
        $this->record(User::factory()->create(['office_id' => $office->id]));
        $svc = app(IpcrV2MonitoringService::class);

        $this->assertSame([], $svc->rollup($svc->rows($head, ['period_id' => $this->period->id]), $head));
    }

    public function test_report_lists_only_employees_who_need_attention_with_reasons(): void
    {
        $chief = $this->viewer('DivisionChief');
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);

        $silent = User::factory()->create(['division_id' => $div->id, 'name' => 'Silent Sam']);
        $this->record($silent);
        $fine = User::factory()->create(['division_id' => $div->id, 'name' => 'Fine Fran']);
        [, $item] = $this->record($fine);
        Accomplishment::create(['user_id' => $fine->id, 'ipcr_v2_core_item_id' => $item->id, 'accomplishment_date' => '2026-02-28', 'description' => 'x']);

        $html = app(IpcrV2MonitoringReportService::class)->renderHtml($chief, ['period_id' => $this->period->id]);

        $this->assertStringContainsString('Silent Sam', $html);
        $this->assertStringContainsString('No accomplishment logged against any target', $html);
        $this->assertStringNotContainsString('Fine Fran', $html);
        $this->assertStringNotContainsString('PRIVATE', $html);
    }

    public function test_report_downloads_as_a_pdf_for_a_rater_and_is_refused_without_ratees(): void
    {
        $chief = $this->viewer('DivisionChief');
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);
        $this->record(User::factory()->create(['division_id' => $div->id]));

        $response = $this->actingAs($chief)->get(route('ipcr-v2-monitoring.report', ['period_id' => $this->period->id]));
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->streamedContent());

        $this->actingAs($this->viewer('Faculty'))->get(route('ipcr-v2-monitoring.report'))->assertForbidden();
    }

    public function test_index_carries_the_rollup_for_campus_viewers(): void
    {
        $hr = $this->viewer('HR');
        foreach (['CID', 'FAD'] as $name) {
            $d = Division::create(['division_name' => $name, 'acronym' => $name]);
            $this->record(User::factory()->create(['division_id' => $d->id]));
        }

        $this->actingAs($hr)->get(route('ipcr-v2-monitoring.index'))
            ->assertInertia(fn ($page) => $page->has('rollup', 2));
    }
}
