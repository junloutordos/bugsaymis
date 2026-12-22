<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\LeaveReasonOptions;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Wellness Leave and emergency filings pick their reason from a fixed list; nothing is typed. */
class LeaveReasonCheckboxTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;
    use RefreshDatabase;

    private const TYPED = 'My private diagnosis that must not be stored';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Asia/Manila'));

        $role = Role::firstOrCreate(['name' => 'Filer']);
        foreach (['hr.leave.file', 'hr.leave.view'] as $name) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id]);
        }
        $this->employee = User::factory()->create();
        $this->employee->roles()->attach($role);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function type(string $code, array $over = []): LeaveType
    {
        return LeaveType::updateOrCreate(['code' => $code], array_merge([
            'name' => $code.' Leave', 'is_creditable' => false, 'is_deductible' => false,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
            'min_days_notice' => 0, 'max_days_after' => 30, 'allows_late_filing' => true,
            'emergency_declaration' => $code === 'WL' ? 'required' : null,
        ], $over));
    }

    private function file(LeaveType $type, array $dates, array $over = [])
    {
        return $this->actingAs($this->employee)->post(route('hr.leave.store'), array_merge([
            'leave_type_id' => $type->id, 'dates' => $dates,
        ], $over));
    }

    private function leave(LeaveType $type, array $over = []): LeaveApplication
    {
        $attributes = array_merge([
            'user_id' => $this->employee->id, 'leave_type_id' => $type->id, 'dates' => ['2026-12-21'],
            'date_from' => '2026-12-21', 'date_to' => '2026-12-21', 'days_applied' => 1,
            'reason' => self::TYPED, 'status' => 'pending', 'filed_at' => '2026-12-01 08:00:00',
        ], $over);
        $leave = LeaveApplication::create($attributes);
        // filed_at is not fillable (the database stamps it), so set it here or it becomes the real current time.
        $leave->forceFill(['filed_at' => $attributes['filed_at']])->save();

        return $leave->refresh();
    }

    private function update(LeaveApplication $leave, array $over = [])
    {
        return $this->actingAs($this->employee)->put(route('hr.leave.update', $leave), array_merge([
            'leave_type_id' => $leave->leave_type_id, 'dates' => $leave->leaveDates(), 'seen_revision' => $leave->revision,
        ], $over));
    }

    public function test_planned_wellness_leave_takes_the_planned_box_and_drops_typed_text(): void
    {
        $this->file($this->type('WL'), ['2026-12-21'], ['reason' => self::TYPED, 'reason_codes' => ['planned_wellness']])
            ->assertSessionHasNoErrors();

        $app = LeaveApplication::sole();
        $this->assertSame('Planned wellness day', $app->reason);
        $this->assertSame(['planned_wellness'], $app->reason_codes);
    }

    public function test_wellness_leave_without_a_tick_is_refused_even_with_typed_text(): void
    {
        $this->file($this->type('WL'), ['2026-12-21'], ['reason' => self::TYPED])->assertSessionHasErrors('reason_codes');
        $this->assertSame(0, LeaveApplication::count());
    }

    public function test_emergency_filing_stores_the_ticked_wording_in_list_order(): void
    {
        $this->file($this->type('WL'), ['2026-12-10'], ['late_filing_ack' => true, 'reason_codes' => ['physical_health', 'mental_distress']])
            ->assertSessionHasNoErrors();

        $app = LeaveApplication::sole();
        $this->assertSame(['mental_distress', 'physical_health'], $app->reason_codes);
        $this->assertSame(
            LeaveReasonOptions::URGENT['mental_distress'].' '.LeaveReasonOptions::URGENT['physical_health'],
            $app->reason
        );
    }

    public function test_emergency_filing_refuses_the_planned_box_and_unknown_codes(): void
    {
        $wl = $this->type('WL');

        foreach ([['planned_wellness'], ['made_up']] as $codes) {
            $this->file($wl, ['2026-12-10'], ['late_filing_ack' => true, 'reason_codes' => $codes])->assertSessionHasErrors('reason_codes');
        }
        $this->assertSame(0, LeaveApplication::count());
    }

    public function test_an_emergency_on_another_type_uses_the_boxes(): void
    {
        $vl = $this->type('VL', ['min_days_notice' => 5]);

        $this->file($vl, ['2026-12-12'], ['late_filing_ack' => true, 'reason' => self::TYPED])->assertSessionHasErrors('reason_codes');
        $this->file($vl, ['2026-12-12'], ['late_filing_ack' => true, 'reason_codes' => ['personal_crisis']])->assertSessionHasNoErrors();

        $this->assertSame(LeaveReasonOptions::URGENT['personal_crisis'], LeaveApplication::sole()->reason);
    }

    public function test_an_ordinary_filing_still_types_its_reason(): void
    {
        $this->file($this->type('VL'), ['2026-12-21'], ['reason' => 'Family trip to Siargao', 'reason_codes' => ['mental_distress']])
            ->assertSessionHasNoErrors();

        $app = LeaveApplication::sole();
        $this->assertSame('Family trip to Siargao', $app->reason);
        $this->assertNull($app->reason_codes);
    }

    public function test_emergency_sick_leave_must_name_the_illness(): void
    {
        $sl = $this->type('SL', ['min_days_notice' => 5]);
        $base = ['late_filing_ack' => true, 'reason_codes' => ['physical_health']];

        $this->file($sl, ['2026-12-10'], $base)->assertSessionHasErrors(['leave_details', 'leave_details_specify']);
        $this->file($sl, ['2026-12-10'], $base + ['leave_details' => 'out_patient', 'leave_details_specify' => 'Influenza'])
            ->assertSessionHasNoErrors();
    }

    public function test_editing_an_old_wellness_leave_replaces_the_typed_reason(): void
    {
        $leave = $this->leave($this->type('WL'));

        $this->update($leave, ['reason' => self::TYPED])->assertSessionHasErrors('reason_codes');
        $this->update($leave, ['reason_codes' => ['planned_wellness']])->assertSessionHasNoErrors();

        $this->assertSame('Planned wellness day', $leave->fresh()->reason);
    }

    public function test_editing_an_old_same_day_wellness_leave_offers_the_urgent_list(): void
    {
        $leave = $this->leave($this->type('WL'), [
            'dates' => ['2026-12-07'], 'date_from' => '2026-12-07', 'date_to' => '2026-12-07', 'filed_at' => '2026-12-07 07:00:00',
        ]);

        $this->actingAs($this->employee)->get(route('hr.leave.edit', $leave))
            ->assertInertia(fn ($page) => $page->where('application.urgent_reason', true)->has('reasonOptions.urgent', 5));
        $this->update($leave, ['reason_codes' => ['work_exhaustion']])->assertSessionHasNoErrors();

        $this->assertSame(['work_exhaustion'], $leave->fresh()->reason_codes);
    }

    public function test_changing_an_edited_leave_to_an_ordinary_one_clears_the_codes(): void
    {
        $leave = $this->leave($this->type('WL'), ['reason' => 'Planned wellness day', 'reason_codes' => ['planned_wellness']]);

        $this->update($leave, ['leave_type_id' => $this->type('VL')->id, 'reason' => 'Family trip to Siargao'])->assertSessionHasNoErrors();

        $this->assertNull($leave->fresh()->reason_codes);
    }

    public function test_dyna_does_not_carry_a_typed_reason_for_wellness_leave(): void
    {
        $this->type('WL');

        $result = app(\App\Services\Atlas\Dyna\Tools\PrepareLeaveApplicationTool::class)
            ->execute($this->employee, ['leave_type' => 'WL', 'dates' => ['2026-12-21'], 'reason' => self::TYPED]);

        $this->assertStringNotContainsString('dyna_reason', $result['navigate']['url']);
    }
}
