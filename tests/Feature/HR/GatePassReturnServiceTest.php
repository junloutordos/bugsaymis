<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrPrintRelease;
use App\Models\HR\Holiday;
use App\Services\HR\GatePassReturnService;

class GatePassReturnServiceTest extends GatePassReturnTestCase
{
    private function service(): GatePassReturnService
    {
        return app(GatePassReturnService::class);
    }

    private function ids(iterable $rows): array
    {
        return collect($rows)->pluck('gatepass_id')->sort()->values()->all();
    }

    public function test_only_finally_approved_passes_with_no_time_out_are_outstanding(): void
    {
        $user = $this->employee();
        $a = $this->pass($user, '2026-11-02');
        $b = $this->pass($user, '2026-11-03', ['status' => 'OCD Approved']);
        $this->pass($user, '2026-11-04', ['status' => 'Pending']);
        $this->pass($user, '2026-11-05', ['status' => 'Cancelled']);
        $this->pass($user, '2026-11-06', ['actual_timeout' => '14:05']);
        $this->pass($user, '2026-11-09', ['return_resolution' => 'not_used']);
        $this->pass($user, '2026-11-10', ['return_resolution' => 'waived']);
        $this->pass($user, '2026-12-11');
        $c = $this->pass($user, '2026-11-11', ['cancellation_status' => 'pending']);
        $this->pass($user, 'sometime soon');

        $this->assertSame([$a->id, $b->id, $c->id], $this->ids($this->service()->outstanding('2026-01-01', '2026-12-31')));
    }

    public function test_the_grace_period_counts_working_days_only(): void
    {
        $user = $this->employee();
        // Thu Nov 26; Fri 27 counts, weekend skipped, Mon 30 is a holiday, Tue Dec 1 and Wed Dec 2 count.
        $this->pass($user, '2026-11-26');
        Holiday::create(['name' => 'Bonifacio Day', 'holiday_date' => '2026-11-30', 'type' => 'regular', 'is_active' => true]);

        $day3 = $this->service()->outstanding('2026-11-01', '2026-12-31', null, now()->setDate(2026, 12, 2))->first();
        $day4 = $this->service()->outstanding('2026-11-01', '2026-12-31', null, now()->setDate(2026, 12, 3))->first();

        $this->assertSame([3, false], [$day3['working_days'], $day3['overdue']]);
        $this->assertSame([4, true], [$day4['working_days'], $day4['overdue']]);
    }

    public function test_a_blank_badge_has_no_passes(): void
    {
        $user = $this->employee(['badge_id' => null]);
        $this->blockOn();

        $this->assertCount(0, $this->service()->blockingFor($user, '2026-11-01', '2026-11-30'));
    }

    public function test_blocking_needs_the_switch_and_a_tracking_date(): void
    {
        $user = $this->employee();
        $old = $this->pass($user, '2026-10-05');
        $new = $this->pass($user, '2026-11-05');

        $this->assertCount(0, $this->service()->blockingFor($user, '2026-10-01', '2026-11-30'));

        app(\App\Services\HR\GatePassReturnSettings::class)->save(['block_enabled' => true], $user->id);
        $this->assertCount(0, $this->service()->blockingFor($user, '2026-10-01', '2026-11-30'));

        $this->blockOn('2026-11-01');
        $this->assertSame([$new->id], $this->ids($this->service()->blockingFor($user, '2026-10-01', '2026-11-30')));
        $this->assertCount(0, $this->service()->blockingFor($user, '2026-10-01', '2026-10-31'));
        $this->assertNotContains($old->id, $this->ids($this->service()->blockingFor($user, '2026-10-01', '2026-11-30')));
    }

    public function test_a_release_covers_only_the_passes_it_named(): void
    {
        $user = $this->employee();
        $this->blockOn();
        $first = $this->pass($user, '2026-11-05');
        DtrPrintRelease::create(['user_id' => $user->id, 'gatepass_ids' => [$first->id], 'reason' => 'Lost slip', 'released_by' => $user->id]);
        $later = $this->pass($user, '2026-11-12');

        $this->assertSame([$later->id], $this->ids($this->service()->blockingFor($user, '2026-11-01', '2026-11-30')));
    }

    public function test_the_report_filters_by_category_and_computes_the_figures(): void
    {
        $plantilla = $this->employee();
        $cos = $this->employee(['emp_category' => 'COS Teaching']);
        foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $date) {
            $this->pass($plantilla, $date, ['actual_timeout' => '14:05']);
        }
        $this->pass($plantilla, '2026-11-05');
        $this->pass($cos, '2026-11-06');

        $all = $this->service()->report(['from' => '2026-11-01', 'to' => '2026-11-30']);
        $only = $this->service()->report(['from' => '2026-11-01', 'to' => '2026-11-30', 'category' => 'plantilla']);
        $cosOnly = $this->service()->report(['from' => '2026-11-01', 'to' => '2026-11-30', 'category' => 'non_plantilla']);

        $this->assertSame(2, $all['stats']['passes']);
        $this->assertSame(2, $all['stats']['employees']);
        $this->assertSame(2, $all['stats']['over_seven']);
        $this->assertSame(75.0, $only['stats']['return_rate']);
        $this->assertSame([$cos->id], $cosOnly['employees']->pluck('user_id')->all());
    }

    public function test_the_report_searches_by_name_and_lists_settled_passes_for_undo(): void
    {
        $ana = $this->employee(['name' => 'Ana Reyes']);
        $ben = $this->employee(['name' => 'Ben Cruz']);
        $this->pass($ana, '2026-11-05');
        $this->pass($ben, '2026-11-05');
        $waived = $this->pass($ana, '2026-11-06', ['return_resolution' => 'waived', 'return_resolution_reason' => 'Lost slip']);

        $report = $this->service()->report(['from' => '2026-11-01', 'to' => '2026-11-30', 'search' => 'reyes']);

        $this->assertSame([$ana->id], $report['employees']->pluck('user_id')->all());
        $this->assertSame([$waived->id], $this->ids($report['resolved']));
    }
}
