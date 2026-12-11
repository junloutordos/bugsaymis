<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveType;
use App\Services\HR\LeaveDayCounter;
use App\Services\HR\LeaveFilingRules;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveFilingRulesTest extends TestCase
{
    use RefreshDatabase;

    private LeaveFilingRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = new LeaveFilingRules();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private int $seq = 0;

    private function type(array $over = []): LeaveType
    {
        return LeaveType::create(array_merge([
            'code' => 'T'.(++$this->seq), 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
            'min_days_notice' => 5, 'max_days_after' => 30, 'allows_late_filing' => true,
        ], $over));
    }

    public function test_filing_far_enough_ahead_is_on_time(): void
    {
        $r = $this->rules->evaluate($this->type(), ['2026-12-15']);

        $this->assertTrue($r['ok']);
        $this->assertNull($r['flag']);
        $this->assertFalse($r['needs_ack']);
    }

    public function test_exactly_the_notice_period_is_on_time_and_one_day_less_is_short_notice(): void
    {
        $this->assertNull($this->rules->evaluate($this->type(), ['2026-12-15'])['flag']);

        $r = $this->rules->evaluate($this->type(), ['2026-12-14']);
        $this->assertSame('short_notice', $r['flag']);
        $this->assertTrue($r['needs_ack']);
        $this->assertTrue($r['ok']);
    }

    public function test_the_emergency_tick_clears_the_requirement_but_keeps_the_flag(): void
    {
        $r = $this->rules->evaluate($this->type(), ['2026-12-11'], null, true);

        $this->assertFalse($r['needs_ack']);
        $this->assertSame('short_notice', $r['flag']);
    }

    public function test_a_past_date_on_a_notice_type_needs_the_tick(): void
    {
        $r = $this->rules->evaluate($this->type(), ['2026-12-08']);

        $this->assertSame('late', $r['flag']);
        $this->assertTrue($r['needs_ack']);
        $this->assertFalse($r['blocked']);
    }

    public function test_a_past_date_on_a_no_notice_type_is_filed_on_return_without_the_tick(): void
    {
        $r = $this->rules->evaluate($this->type(['code' => 'SL', 'name' => 'Sick Leave', 'min_days_notice' => 0]), ['2026-12-07']);

        $this->assertSame('late', $r['flag']);
        $this->assertFalse($r['needs_ack']);
        $this->assertFalse($r['blocked']);
    }

    public function test_a_first_date_beyond_the_window_is_refused(): void
    {
        $type = $this->type(['code' => 'SL', 'name' => 'Sick Leave', 'min_days_notice' => 0, 'max_days_after' => 30]);

        $this->assertFalse($this->rules->evaluate($type, ['2026-11-10'])['blocked']);   // 30 days back
        $this->assertTrue($this->rules->evaluate($type, ['2026-11-09'])['blocked']);    // 31 days back
    }

    public function test_a_zero_window_refuses_any_past_date(): void
    {
        $type = $this->type(['code' => 'STUDY', 'name' => 'Study Leave', 'min_days_notice' => 30, 'max_days_after' => 0]);

        $this->assertTrue($this->rules->evaluate($type, ['2026-12-09'])['blocked']);
    }

    public function test_a_type_that_does_not_allow_late_filing_refuses_short_notice_and_past_dates(): void
    {
        $type = $this->type(['allows_late_filing' => false]);

        $this->assertTrue($this->rules->evaluate($type, ['2026-12-12'])['blocked']);
        $this->assertTrue($this->rules->evaluate($type, ['2026-12-09'])['blocked']);
        $this->assertFalse($this->rules->evaluate($type, ['2026-12-20'])['blocked']);
    }

    public function test_the_earliest_of_several_dates_decides(): void
    {
        $r = $this->rules->evaluate($this->type(), ['2026-12-30', '2026-12-11', '2027-01-04']);

        $this->assertSame('short_notice', $r['flag']);
        $this->assertSame('2026-12-11', $r['first_date']);
    }

    public function test_today_is_counted_from_the_manila_date_at_the_day_boundary(): void
    {
        // 23:30 in Manila on Dec 10 is still Dec 10 (it is already Dec 11 in no other zone that matters here).
        Carbon::setTestNow(Carbon::parse('2026-12-10 23:30', 'Asia/Manila'));
        $type = $this->type(['code' => 'SL', 'name' => 'Sick Leave', 'min_days_notice' => 0]);

        $this->assertNull($this->rules->evaluate($type, ['2026-12-10'])['flag']);
        $this->assertSame('late', $this->rules->evaluate($type, ['2026-12-09'])['flag']);
    }

    public function test_describe_reads_as_one_plain_sentence(): void
    {
        $this->assertStringContainsString('at least 5 day(s) before', $this->rules->describe($this->type()));
        $this->assertStringContainsString('filed on return', $this->rules->describe($this->type(['code' => 'SL', 'min_days_notice' => 0])));
        $this->assertStringContainsString('cannot be in the past', $this->rules->describe($this->type(['code' => 'X1', 'min_days_notice' => 0, 'max_days_after' => 0])));
    }

    private function wellness(array $over = []): LeaveType
    {
        return $this->type(array_merge(['name' => 'Wellness Leave', 'min_days_notice' => 0, 'emergency_declaration' => 'required'], $over));
    }

    public function test_the_emergency_setting_follows_the_notice_period_until_hr_chooses(): void
    {
        $this->assertSame('required', $this->type()->emergencyMode());
        $this->assertSame('off', $this->type(['min_days_notice' => 0])->emergencyMode());
        $this->assertSame('optional', $this->type(['emergency_declaration' => 'optional'])->emergencyMode());
    }

    public function test_a_required_no_notice_type_asks_for_the_tick_on_the_same_day_and_after(): void
    {
        $type = $this->wellness();

        $sameDay = $this->rules->evaluate($type, ['2026-12-10']);
        $this->assertTrue($sameDay['show_emergency']);
        $this->assertTrue($sameDay['needs_ack']);
        $this->assertNull($sameDay['flag']);

        $past = $this->rules->evaluate($type, ['2026-12-07']);
        $this->assertTrue($past['show_emergency']);
        $this->assertTrue($past['needs_ack']);
        $this->assertSame('late', $past['flag']);

        $ahead = $this->rules->evaluate($type, ['2026-12-11']);
        $this->assertFalse($ahead['show_emergency']);
        $this->assertFalse($ahead['needs_ack']);
    }

    public function test_the_optional_setting_shows_the_box_without_requiring_it(): void
    {
        $r = $this->rules->evaluate($this->type(['emergency_declaration' => 'optional']), ['2026-12-12']);

        $this->assertTrue($r['show_emergency']);
        $this->assertFalse($r['needs_ack']);
        $this->assertSame('short_notice', $r['flag']);
    }

    public function test_the_off_setting_never_shows_the_box(): void
    {
        $type = $this->type(['emergency_declaration' => 'off']);

        foreach (['2026-12-08', '2026-12-10', '2026-12-12'] as $date) {
            $r = $this->rules->evaluate($type, [$date]);
            $this->assertFalse($r['show_emergency'], $date);
            $this->assertFalse($r['needs_ack'], $date);
        }
    }

    public function test_a_blocked_filing_never_shows_the_box(): void
    {
        $this->assertFalse($this->rules->evaluate($this->wellness(), ['2026-11-01'])['show_emergency']);
        $this->assertFalse($this->rules->evaluate($this->type(['allows_late_filing' => false]), ['2026-12-12'])['show_emergency']);
    }

    public function test_describe_mentions_the_emergency_box_for_a_required_no_notice_type(): void
    {
        $this->assertStringContainsString('on the day of the leave or later needs the emergency box', $this->rules->describe($this->wellness()));
        $this->assertStringNotContainsString('emergency box', $this->rules->describe($this->type(['emergency_declaration' => 'off'])));
    }

    public function test_day_counter_uses_calendar_days_only_where_the_type_says_so(): void
    {
        $counter = new LeaveDayCounter();
        $dates = ['2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14']; // Fri, Sat, Sun, Mon

        $this->assertSame(2.0, $counter->count($dates, $this->type()));
        $this->assertSame(4.0, $counter->count($dates, $this->type(['code' => 'ML', 'name' => 'Maternity', 'counts_calendar_days' => true])));
        $this->assertSame(2.0, $counter->count($dates));
        $this->assertSame(2.0, $counter->count(['2026-12-11', '2026-12-11', '2026-12-14'], null));
    }
}
