<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Filing a leave: the reason is required and the date-of-filing rules of the leave type apply. */
class LeaveFilingHttpTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;
    use RefreshDatabase;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Asia/Manila'));

        $role = Role::firstOrCreate(['name' => 'Filer']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'hr.leave.file'], ['module' => 'HR', 'description' => 'file'])->id]);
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
        return LeaveType::create(array_merge([
            'code' => $code, 'name' => $code.' Leave', 'is_creditable' => false, 'is_deductible' => false,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
            'min_days_notice' => 0, 'max_days_after' => 30, 'allows_late_filing' => true,
        ], $over));
    }

    private function file(LeaveType $type, array $dates, array $over = [])
    {
        return $this->actingAs($this->employee)->post(route('hr.leave.store'), array_merge([
            'leave_type_id' => $type->id, 'dates' => $dates, 'reason' => 'Family matter that needs my attention', 'reason_codes' => ['personal_crisis'],
        ], $over));
    }

    public function test_the_reason_is_required(): void
    {
        $vl = $this->type('VL');

        $this->file($vl, ['2026-12-21'], ['reason' => ''])->assertSessionHasErrors('reason');
        $this->file($vl, ['2026-12-21'], ['reason' => null])->assertSessionHasErrors('reason');
        $this->assertSame(0, LeaveApplication::count());
    }

    public function test_the_reason_must_be_at_least_ten_characters(): void
    {
        $vl = $this->type('VL');

        $this->file($vl, ['2026-12-21'], ['reason' => 'sick'])->assertSessionHasErrors('reason');
        $this->file($vl, ['2026-12-21'], ['reason' => '          '])->assertSessionHasErrors('reason');
        $this->file($vl, ['2026-12-21'], ['reason' => 'Family trip'])->assertSessionHasNoErrors();
        $this->assertSame(1, LeaveApplication::count());
    }

    public function test_filing_on_time_has_no_flag(): void
    {
        $vl = $this->type('VL', ['min_days_notice' => 5]);

        $this->file($vl, ['2026-12-17'])->assertSessionHasNoErrors();

        $this->assertNull(LeaveApplication::firstOrFail()->filing_flag);
    }

    public function test_short_notice_needs_the_emergency_tick_and_is_flagged(): void
    {
        $vl = $this->type('VL', ['min_days_notice' => 5]);

        $this->file($vl, ['2026-12-12'])->assertSessionHasErrors('late_filing_ack');
        $this->assertSame(0, LeaveApplication::count());

        $this->file($vl, ['2026-12-12'], ['late_filing_ack' => true])->assertSessionHasNoErrors();
        $this->assertSame('short_notice', LeaveApplication::firstOrFail()->filing_flag);
    }

    public function test_a_past_date_on_a_notice_type_needs_the_tick_and_is_flagged_late(): void
    {
        $vl = $this->type('VL', ['min_days_notice' => 5]);

        $this->file($vl, ['2026-12-07'])->assertSessionHasErrors('late_filing_ack');
        $this->file($vl, ['2026-12-07'], ['late_filing_ack' => true])->assertSessionHasNoErrors();

        $this->assertSame('late', LeaveApplication::firstOrFail()->filing_flag);
    }

    public function test_sick_leave_can_be_filed_on_return_without_the_tick(): void
    {
        $sl = $this->type('SL');

        $this->file($sl, ['2026-12-07', '2026-12-08'])->assertSessionHasNoErrors();

        $app = LeaveApplication::firstOrFail();
        $this->assertSame('late', $app->filing_flag);
        $this->assertSame('2026-12-07', $app->date_from->toDateString());
    }

    public function test_a_first_date_beyond_the_limit_is_refused_even_with_the_tick(): void
    {
        $sl = $this->type('SL', ['max_days_after' => 30]);

        $this->file($sl, ['2026-11-01'], ['late_filing_ack' => true])->assertSessionHasErrors('dates');
        $this->assertSame(0, LeaveApplication::count());
    }

    public function test_a_type_that_refuses_late_filing_refuses_it(): void
    {
        $study = $this->type('STUDY', ['min_days_notice' => 30, 'max_days_after' => 0, 'allows_late_filing' => false]);

        $this->file($study, ['2026-12-20'], ['late_filing_ack' => true])->assertSessionHasErrors('dates');
    }

    public function test_maternity_counts_calendar_days_and_other_types_count_weekdays(): void
    {
        $ml = $this->type('ML', ['counts_calendar_days' => true]);
        $vl = $this->type('VL');
        $dates = ['2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21']; // Fri Sat Sun Mon

        $this->file($ml, $dates)->assertSessionHasNoErrors();
        $this->file($vl, $dates)->assertSessionHasNoErrors();

        $this->assertSame(4.0, (float) LeaveApplication::where('leave_type_id', $ml->id)->firstOrFail()->days_applied);
        $this->assertSame(2.0, (float) LeaveApplication::where('leave_type_id', $vl->id)->firstOrFail()->days_applied);
    }

    public function test_the_filing_check_endpoint_reports_the_same_result_as_the_store(): void
    {
        $vl = $this->type('VL', ['min_days_notice' => 5]);

        $this->actingAs($this->employee)
            ->getJson(route('hr.leave.filing-check', ['leave_type_id' => $vl->id, 'dates' => ['2026-12-12']]))
            ->assertOk()
            ->assertJsonPath('flag', 'short_notice')
            ->assertJsonPath('needs_ack', true)
            ->assertJsonPath('level', 'warning');

        $this->actingAs($this->employee)
            ->getJson(route('hr.leave.filing-check', ['leave_type_id' => $vl->id, 'dates' => ['2026-12-30']]))
            ->assertOk()
            ->assertJsonPath('flag', null)
            ->assertJsonPath('days_counted', 1);
    }

    public function test_a_same_day_emergency_is_recorded_and_labelled(): void
    {
        $wl = $this->type('WLX', ['emergency_declaration' => 'required']);

        $this->file($wl, ['2026-12-10'])->assertSessionHasErrors('late_filing_ack');
        $this->file($wl, ['2026-12-10'], ['late_filing_ack' => true])->assertSessionHasNoErrors();

        $app = LeaveApplication::firstOrFail();
        $this->assertTrue($app->emergency_declared);
        $this->assertNull($app->filing_flag);
        $this->assertSame('Emergency — filed on the day of the leave', $app->filing_label);
    }

    public function test_a_declared_emergency_is_labelled_for_late_and_short_notice(): void
    {
        $vl = $this->type('VL', ['min_days_notice' => 5]);

        $this->file($vl, ['2026-12-07'], ['late_filing_ack' => true])->assertSessionHasNoErrors();
        $this->file($vl, ['2026-12-12'], ['late_filing_ack' => true])->assertSessionHasNoErrors();

        $this->assertSame(
            ['Emergency — filed after the first leave date', 'Emergency — filed inside the notice period'],
            LeaveApplication::orderBy('id')->get()->pluck('filing_label')->all(),
        );
    }

    public function test_a_tick_sent_when_no_box_applies_is_not_recorded(): void
    {
        $vl = $this->type('VL', ['min_days_notice' => 5]);

        $this->file($vl, ['2026-12-21'], ['late_filing_ack' => true])->assertSessionHasNoErrors();

        $app = LeaveApplication::firstOrFail();
        $this->assertFalse($app->emergency_declared);
        $this->assertNull($app->filing_label);
    }

    public function test_an_optional_box_left_unticked_files_as_an_ordinary_late_filing(): void
    {
        $sl = $this->type('SL', ['emergency_declaration' => 'optional']);

        $this->file($sl, ['2026-12-07'])->assertSessionHasNoErrors();

        $app = LeaveApplication::firstOrFail();
        $this->assertFalse($app->emergency_declared);
        $this->assertSame('Late filing — filed after the first leave date', $app->filing_label);
    }

    public function test_the_form_gets_the_holidays_and_each_types_emergency_setting(): void
    {
        $this->type('VL', ['min_days_notice' => 5]);
        \App\Models\HR\Holiday::create(['name' => 'Rizal Day', 'holiday_date' => '2020-12-30', 'type' => 'regular', 'is_recurring' => true, 'is_active' => true]);

        $this->actingAs($this->employee)->get(route('hr.leave.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('today', '2026-12-10')
                ->where('holidays', fn ($h) => collect($h)->contains(fn ($row) => $row['date'] === '2026-12-30' && $row['name'] === 'Rizal Day'))
                ->where('leaveTypes', fn ($types) => collect($types)->firstWhere('code', 'VL')['emergency_mode'] === 'required'));
    }

    public function test_the_filing_check_endpoint_needs_the_file_permission(): void
    {
        $vl = $this->type('VL');

        $this->actingAs(User::factory()->create())
            ->getJson(route('hr.leave.filing-check', ['leave_type_id' => $vl->id, 'dates' => ['2026-12-30']]))
            ->assertForbidden();
    }
}
