<?php

namespace Tests\Unit;

use App\Support\HR\HabitualTardinessQuery;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class HabitualTardinessQueryTest extends TestCase
{
    private function months(array $nums): Collection
    {
        return collect($nums)->map(fn ($m) => ['month' => $m, 'days_late' => 10]);
    }

    public function test_no_qualifying_months_is_not_flagged(): void
    {
        $result = HabitualTardinessQuery::evaluate(collect());

        $this->assertFalse($result['flagged']);
        $this->assertNull($result['trigger']);
        $this->assertSame([], $result['qualifying_months']);
    }

    public function test_a_single_qualifying_month_is_not_flagged(): void
    {
        $result = HabitualTardinessQuery::evaluate($this->months([3]));

        $this->assertFalse($result['flagged']);
    }

    public function test_two_months_in_the_same_csc_semester_triggers(): void
    {
        $result = HabitualTardinessQuery::evaluate($this->months([2, 5])); // both Jan–Jun

        $this->assertTrue($result['flagged']);
        $this->assertSame('semester', $result['trigger']);
        $this->assertSame([2, 5], $result['qualifying_months']);
    }

    public function test_two_months_across_semesters_but_not_consecutive_does_not_trigger(): void
    {
        $result = HabitualTardinessQuery::evaluate($this->months([5, 8])); // May (H1) + Aug (H2), not consecutive

        $this->assertFalse($result['flagged']);
    }

    public function test_two_consecutive_months_across_the_semester_boundary_triggers(): void
    {
        $result = HabitualTardinessQuery::evaluate($this->months([6, 7])); // Jun (H1) + Jul (H2), consecutive

        $this->assertTrue($result['flagged']);
        $this->assertSame('consecutive', $result['trigger']);
    }

    public function test_two_consecutive_months_within_the_same_semester_reports_consecutive(): void
    {
        // Both conditions independently hold (same semester AND consecutive) — consecutive takes
        // precedence as it is the stronger, unambiguous signal.
        $result = HabitualTardinessQuery::evaluate($this->months([3, 4]));

        $this->assertTrue($result['flagged']);
        $this->assertSame('consecutive', $result['trigger']);
    }

    public function test_three_months_two_in_the_same_semester_still_triggers_with_all_three_listed(): void
    {
        $result = HabitualTardinessQuery::evaluate($this->months([1, 4, 9]));

        $this->assertTrue($result['flagged']);
        $this->assertSame([1, 4, 9], $result['qualifying_months']);
    }

    public function test_below_threshold_months_are_the_callers_responsibility_not_filtered_here(): void
    {
        // evaluate() trusts its input is already filtered to days_late >= 10; it only applies
        // the semester/consecutive rule to whatever collection it is given.
        $result = HabitualTardinessQuery::evaluate($this->months([1]));

        $this->assertFalse($result['flagged']);
    }
}
