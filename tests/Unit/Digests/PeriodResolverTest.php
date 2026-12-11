<?php

namespace Tests\Unit\Digests;

use App\Services\Digest\PeriodResolver;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class PeriodResolverTest extends TestCase
{
    private function at(string $when): CarbonImmutable
    {
        return CarbonImmutable::parse($when, 'Asia/Manila');
    }

    private function range(?\App\Services\Digest\DigestPeriod $p): ?string
    {
        return $p ? $p->start->toDateString().'..'.$p->end->toDateString() : null;
    }

    public function test_daily_skips_weekend(): void
    {
        $r = new PeriodResolver();
        $this->assertNull($r->closedPeriod('daily', $this->at('2026-12-05 07:00'))); // Saturday
        $this->assertNull($r->closedPeriod('daily', $this->at('2026-12-06 07:00'))); // Sunday
        $this->assertFalse($r->isDue('daily', $this->at('2026-12-06 07:00')));
    }

    public function test_daily_monday_covers_the_whole_weekend_and_midweek_covers_previous_day(): void
    {
        $r = new PeriodResolver();
        $this->assertSame('2026-12-04..2026-12-06', $this->range($r->closedPeriod('daily', $this->at('2026-12-07 07:00')))); // Mon => Fri to Sun
        $this->assertSame('2026-12-07..2026-12-07', $this->range($r->closedPeriod('daily', $this->at('2026-12-08 07:00')))); // Tue => Mon
    }

    public function test_weekly_is_previous_monday_to_sunday(): void
    {
        $r = new PeriodResolver();
        $this->assertSame('2026-11-30..2026-12-06', $this->range($r->closedPeriod('weekly', $this->at('2026-12-07 07:00'))));
        $this->assertSame('2026-11-30..2026-12-06', $this->range($r->closedPeriod('weekly', $this->at('2026-12-09 12:00'))));
    }

    public function test_weekly_across_new_year(): void
    {
        $r = new PeriodResolver();
        $this->assertSame('2026-12-28..2027-01-03', $this->range($r->closedPeriod('weekly', $this->at('2027-01-04 07:00'))));
    }

    public function test_monthly_closes_previous_month(): void
    {
        $r = new PeriodResolver();
        $this->assertSame('2026-12-01..2026-12-31', $this->range($r->closedPeriod('monthly', $this->at('2027-01-01 07:30'))));
        $this->assertSame('2026-02-01..2026-02-28', $this->range($r->closedPeriod('monthly', $this->at('2026-03-01 07:30'))));
    }

    public function test_labels_are_readable(): void
    {
        $r = new PeriodResolver();
        $this->assertSame('Mon 7 Dec 2026', $r->closedPeriod('daily', $this->at('2026-12-07 07:00'))->label); // the day it arrives
        $this->assertSame('2026-12-07', $r->closedPeriod('daily', $this->at('2026-12-07 07:00'))->arrivalDay()->toDateString());
        $this->assertSame('30 Nov – 6 Dec 2026', $r->closedPeriod('weekly', $this->at('2026-12-07 07:00'))->label);
        $this->assertSame('December 2026', $r->closedPeriod('monthly', $this->at('2027-01-01 07:30'))->label);
    }

    public function test_is_due_respects_send_times(): void
    {
        $r = new PeriodResolver();
        $this->assertFalse($r->isDue('daily', $this->at('2026-12-08 06:59')));
        $this->assertTrue($r->isDue('daily', $this->at('2026-12-08 07:00')));
        $this->assertFalse($r->isDue('weekly', $this->at('2026-12-07 06:59')));
        $this->assertTrue($r->isDue('weekly', $this->at('2026-12-07 07:00')));
        $this->assertFalse($r->isDue('monthly', $this->at('2027-01-01 07:29')));
        $this->assertTrue($r->isDue('monthly', $this->at('2027-01-01 07:30')));
    }

    public function test_is_due_stops_after_the_catch_up_window(): void
    {
        $r = new PeriodResolver();
        // A missed Monday weekly may still go out within 3 days, but enabling a type mid-month must not blast a stale report.
        $this->assertTrue($r->isDue('weekly', $this->at('2026-12-09 20:00')));
        $this->assertFalse($r->isDue('weekly', $this->at('2026-12-10 12:00')));
        $this->assertFalse($r->isDue('monthly', $this->at('2027-01-20 09:00')));
    }

    public function test_unknown_type_is_never_due(): void
    {
        $r = new PeriodResolver();
        $this->assertNull($r->closedPeriod('hourly', $this->at('2026-12-07 07:00')));
        $this->assertFalse($r->isDue('hourly', $this->at('2026-12-07 07:00')));
    }

    public function test_next_send_at_for_daily_weekly_and_monthly(): void
    {
        $r = new PeriodResolver();

        $this->assertSame('2026-12-07 07:00', $r->nextSendAt('daily', $this->at('2026-12-04 12:00'))->format('Y-m-d H:i')); // Friday noon => Monday
        $this->assertSame('2026-12-08 07:00', $r->nextSendAt('daily', $this->at('2026-12-07 07:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-12-14 07:00', $r->nextSendAt('weekly', $this->at('2026-12-07 07:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-12-07 07:00', $r->nextSendAt('weekly', $this->at('2026-12-06 20:00'))->format('Y-m-d H:i'));
        $this->assertSame('2027-01-01 07:30', $r->nextSendAt('monthly', $this->at('2026-12-07 09:00'))->format('Y-m-d H:i'));
        $this->assertNull($r->nextSendAt('hourly', $this->at('2026-12-07 09:00')));
    }
}
