<?php

namespace Tests\Feature\RequestCenter;

use App\Models\HR\Holiday;
use App\Services\RequestCenter\RequestNumber;
use App\Services\RequestCenter\WorkingDays;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NumberingAndDaysTest extends TestCase
{
    use RefreshDatabase;

    public function test_sequence_is_continuous_across_months_and_years_and_separate_per_series(): void
    {
        $n = new RequestNumber;

        $this->assertSame('A-2026-12-001', $n->next('A', Carbon::parse('2026-12-14')));
        $this->assertSame('A-2027-01-002', $n->next('A', Carbon::parse('2027-01-04')));
        $this->assertSame('S-2027-01-001', $n->next('S', Carbon::parse('2027-01-04')));

        DB::table('rc_sequences')->where('series', 'I')->update(['next_seq' => 1000]);
        $this->assertSame('I-2026-12-1000', $n->next('I', Carbon::parse('2026-12-14')));
    }

    public function test_working_days_skip_weekends_and_holidays(): void
    {
        Holiday::create(['holiday_date' => '2026-12-25', 'name' => 'Christmas Day', 'type' => 'regular', 'coverage' => 'full', 'is_active' => true]);
        $days = new WorkingDays;

        // Thursday + 1 skips the Friday holiday and the weekend
        $this->assertSame('2026-12-28', $days->add(Carbon::parse('2026-12-24'), 1)->toDateString());
        $this->assertSame(1, $days->between(Carbon::parse('2026-12-24'), Carbon::parse('2026-12-28')));
        $this->assertSame(0, $days->between(Carbon::parse('2026-12-24'), Carbon::parse('2026-12-27')));
    }
}
