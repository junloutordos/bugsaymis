<?php

namespace Tests\Feature\Digests;

use App\Models\FacultyLoading\SchoolYear;
use App\Services\Digest\PeriodResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PeriodResolverSchoolYearTest extends TestCase
{
    use RefreshDatabase;

    private function at(string $when): CarbonImmutable
    {
        return CarbonImmutable::parse($when, 'Asia/Manila');
    }

    private function sy(string $name, string $start, string $end): SchoolYear
    {
        return SchoolYear::create(['name' => $name, 'start_date' => $start, 'end_date' => $end, 'is_current' => false, 'status' => 'active']);
    }

    public function test_annual_is_school_year_that_ended(): void
    {
        $this->sy('2025-2026', '2025-08-04', '2026-05-29');
        $p = (new PeriodResolver())->closedPeriod('annual', $this->at('2026-05-30 08:00'));

        $this->assertSame('2025-08-04', $p->start->toDateString());
        $this->assertSame('2026-05-29', $p->end->toDateString());
        $this->assertSame('SY 2025-2026', $p->label);
    }

    public function test_annual_null_when_no_school_year_ended(): void
    {
        $this->sy('2025-2026', '2025-08-04', '2026-05-29');
        $r = new PeriodResolver();

        $this->assertNull($r->closedPeriod('annual', $this->at('2026-05-29 09:00'))); // last day is still running
        $this->assertFalse($r->isDue('annual', $this->at('2026-05-29 09:00')));
    }

    public function test_annual_null_without_any_school_year(): void
    {
        $this->assertNull((new PeriodResolver())->closedPeriod('annual', $this->at('2026-06-01 08:00')));
        $this->assertNull((new PeriodResolver())->closedPeriod('quarterly', $this->at('2026-06-01 08:00')));
    }

    public function test_quarterly_blocks_from_school_year_start(): void
    {
        $this->sy('2025-2026', '2025-08-04', '2026-05-29');
        $r = new PeriodResolver();

        $q1 = $r->closedPeriod('quarterly', $this->at('2025-11-04 08:00'));
        $this->assertSame('2025-08-04..2025-11-03', $q1->start->toDateString().'..'.$q1->end->toDateString());
        $this->assertSame('SY 2025-2026 · Quarter 1', $q1->label);

        $q2 = $r->closedPeriod('quarterly', $this->at('2026-02-04 08:00'));
        $this->assertSame('2025-11-04..2026-02-03', $q2->start->toDateString().'..'.$q2->end->toDateString());

        $q3 = $r->closedPeriod('quarterly', $this->at('2026-05-04 08:00'));
        $this->assertSame('2026-02-04..2026-05-03', $q3->start->toDateString().'..'.$q3->end->toDateString());

        // Quarter 4 is the remainder, ending with the school year.
        $q4 = $r->closedPeriod('quarterly', $this->at('2026-05-30 08:00'));
        $this->assertSame('2026-05-04..2026-05-29', $q4->start->toDateString().'..'.$q4->end->toDateString());
        $this->assertSame('SY 2025-2026 · Quarter 4', $q4->label);
    }

    public function test_quarterly_and_annual_send_the_morning_after_close_at_0800(): void
    {
        $this->sy('2025-2026', '2025-08-04', '2026-05-29');
        $r = new PeriodResolver();

        $this->assertFalse($r->isDue('quarterly', $this->at('2025-11-04 07:59')));
        $this->assertTrue($r->isDue('quarterly', $this->at('2025-11-04 08:00')));
        $this->assertFalse($r->isDue('annual', $this->at('2026-05-30 07:59')));
        $this->assertTrue($r->isDue('annual', $this->at('2026-05-30 08:00')));
        $this->assertFalse($r->isDue('annual', $this->at('2026-06-10 08:00'))); // past the catch-up window
    }

    public function test_next_send_at_for_quarterly_and_annual(): void
    {
        $this->sy('2025-2026', '2025-08-04', '2026-05-29');
        $r = new PeriodResolver();

        $this->assertSame('2025-11-04 08:00', $r->nextSendAt('quarterly', $this->at('2025-09-01 10:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-02-04 08:00', $r->nextSendAt('quarterly', $this->at('2025-11-04 08:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-05-30 08:00', $r->nextSendAt('annual', $this->at('2025-09-01 10:00'))->format('Y-m-d H:i'));
        $this->assertNull($r->nextSendAt('annual', $this->at('2026-06-01 10:00')), 'no later school year is defined');
    }
}
