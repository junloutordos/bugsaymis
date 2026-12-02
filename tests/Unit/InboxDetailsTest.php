<?php

namespace Tests\Unit;

use App\Support\Approvals\InboxDetails;
use PHPUnit\Framework\TestCase;

class InboxDetailsTest extends TestCase
{
    public function test_ranges(): void
    {
        $this->assertSame('Dec 3 – 5, 2026', InboxDetails::range('2026-12-03', '2026-12-05'));
        $this->assertSame('Dec 30, 2026 – Jan 2, 2027', InboxDetails::range('2026-12-30', '2027-01-02'));
        $this->assertSame('Nov 30 – Dec 2, 2026', InboxDetails::range('2026-11-30', '2026-12-02'));
        $this->assertSame('Dec 3, 2026', InboxDetails::range('2026-12-03', '2026-12-03'));
        $this->assertSame('Dec 3, 2026', InboxDetails::range('2026-12-03', null));
        $this->assertNull(InboxDetails::range(null, null));
    }

    public function test_non_consecutive_dates_are_listed_and_long_lists_truncated(): void
    {
        $this->assertSame('Dec 3, 2026, Dec 5, 2026', InboxDetails::dates(['2026-12-05', '2026-12-03']));
        $many = InboxDetails::dates(array_map(fn ($d) => sprintf('2026-12-%02d', $d), range(1, 20)));
        $this->assertStringEndsWith('+14 more', $many);
        $this->assertNull(InboxDetails::dates([]));
    }

    public function test_unparsable_values_stay_raw(): void
    {
        $this->assertSame('TBA', InboxDetails::date('TBA'));
        $this->assertSame('tomorrow', InboxDetails::date('tomorrow'));
        $this->assertNull(InboxDetails::ymd('TBA'));
        $this->assertNull(InboxDetails::ymd('tomorrow'));
        $this->assertSame('after lunch', InboxDetails::time('after lunch'));
    }

    public function test_times_and_rows(): void
    {
        $this->assertSame('8:00 AM – 5:00 PM', InboxDetails::timeRange('08:00:00', '17:00'));
        $this->assertSame([['label' => 'A', 'value' => '1']], InboxDetails::rows(['A' => 1, 'B' => null, 'C' => '—', 'D' => '']));
        $this->assertCount(4, InboxDetails::rows(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5]));
    }
}
