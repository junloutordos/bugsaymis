<?php

namespace Tests\Feature\HR;

use App\Services\HR\DTRService;
use App\Services\HR\GatePassReturnSettings;
use Inertia\Testing\AssertableInertia;

class GatePassReturnPageTest extends GatePassReturnTestCase
{
    public function test_the_page_needs_the_permission(): void
    {
        $this->actingAs($this->employee())->get(route('gatepass.returns.index'))->assertForbidden();
        $this->actingAs($this->employee())->put(route('gatepass.returns.settings'), [])->assertForbidden();
    }

    public function test_it_opens_on_last_month(): void
    {
        $this->pass($this->employee(), '2026-11-05');
        $this->pass($this->employee(), '2026-12-02');

        $this->actingAs($this->hr())->get(route('gatepass.returns.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('HumanResource/GatePass/Returns')
                ->where('filters.from', '2026-11-01')
                ->where('filters.to', '2026-11-30')
                ->where('report.stats.passes', 1)
                ->has('settings.grace_days')
                ->has('divisions'));
    }

    public function test_waiving_needs_a_reason_and_can_be_undone(): void
    {
        $hr = $this->hr();
        $gp = $this->pass($this->employee(), '2026-11-05');

        $this->actingAs($hr)->postJson(route('gatepass.returns.resolve', $gp->id), ['resolution' => 'waived'])->assertStatus(422);
        $this->actingAs($hr)->post(route('gatepass.returns.resolve', $gp->id), ['resolution' => 'waived', 'reason' => 'Slip was lost'])->assertRedirect();
        $this->assertSame(['waived', $hr->id], [$gp->fresh()->return_resolution, (int) $gp->fresh()->return_resolved_by]);

        $this->actingAs($hr)->delete(route('gatepass.returns.unresolve', $gp->id))->assertRedirect();
        $gp->refresh();
        $this->assertSame([null, null, null, null], [$gp->return_resolution, $gp->return_resolution_reason, $gp->return_resolved_by, $gp->return_resolved_at]);
    }

    public function test_nobody_settles_their_own_pass(): void
    {
        $hr = $this->hr();
        $gp = $this->pass($hr, '2026-11-05');

        $this->actingAs($hr)->post(route('gatepass.returns.resolve', $gp->id), ['resolution' => 'not_used'])->assertForbidden();
        $this->actingAs($hr)->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '14:05'])->assertForbidden();
    }

    public function test_the_permission_holder_can_record_the_time_out(): void
    {
        $this->mock(DTRService::class)->shouldReceive('applyGatepassToDate')->once();
        $gp = $this->pass($this->employee(), '2026-11-05');

        $this->actingAs($this->hr())->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '14:05'])->assertOk();

        $this->assertSame('14:05', $gp->fresh()->actual_timeout);
    }

    public function test_the_time_in_field_may_be_left_blank_and_clearing_the_time_out_reopens_the_pass(): void
    {
        $hr = $this->hr();
        $gp = $this->pass($this->employee(), '2026-11-05');

        $this->actingAs($hr)->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '14:05', 'actual_timein' => ''])->assertOk();
        $this->assertSame(['14:05', ''], [$gp->fresh()->actual_timeout, $gp->fresh()->actual_timein]);

        $this->actingAs($hr)->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '', 'actual_timein' => ''])->assertOk();
        $this->assertSame('', $gp->fresh()->actual_timeout);
        $this->assertNull($gp->fresh()->hr_checked_at);
    }

    public function test_switching_the_block_on_needs_a_tracking_date(): void
    {
        $hr = $this->hr();
        $values = ['block_enabled' => true, 'tracking_from' => null, 'grace_days' => 2, 'auto_reminders' => false, 'month_end_summary' => false];

        $this->actingAs($hr)->putJson(route('gatepass.returns.settings'), $values)->assertStatus(422);
        $this->actingAs($hr)->put(route('gatepass.returns.settings'), ['tracking_from' => '2026-12-01'] + $values)->assertRedirect();

        $this->assertSame(['2026-12-01', 2, true], [
            app(GatePassReturnSettings::class)->all()['tracking_from'],
            app(GatePassReturnSettings::class)->all()['grace_days'],
            app(GatePassReturnSettings::class)->all()['block_enabled'],
        ]);
    }
}
