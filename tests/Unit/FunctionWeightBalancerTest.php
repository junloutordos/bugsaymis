<?php

namespace Tests\Unit;

use App\Models\EmployeeFunction;
use App\Services\FunctionWeightBalancer;
use PHPUnit\Framework\TestCase;

class FunctionWeightBalancerTest extends TestCase
{
    private function row(int $id, string $mode, ?float $weight = null): EmployeeFunction
    {
        $f = new EmployeeFunction(['weight_mode' => $mode, 'weight_percent' => $weight]);
        $f->id = $id;

        return $f;
    }

    public function test_auto_rows_share_equally_and_sum_to_exactly_100(): void
    {
        foreach ([1, 2, 3, 4, 7, 9] as $n) {
            $rows = collect(range(1, $n))->map(fn ($i) => $this->row($i, 'auto'));
            $out = FunctionWeightBalancer::compute($rows);
            $this->assertEquals(100.0, round(array_sum($out), 2), "n={$n}");
            $this->assertCount($n, $out);
        }
    }

    public function test_three_auto_rows_put_the_leftover_cent_on_the_last_row(): void
    {
        $out = FunctionWeightBalancer::compute(collect([1, 2, 3])->map(fn ($i) => $this->row($i, 'auto')));
        $this->assertSame([33.33, 33.33, 33.34], array_values($out));
    }

    public function test_locked_rows_are_kept_and_auto_rows_share_the_rest(): void
    {
        $out = FunctionWeightBalancer::compute(collect([
            $this->row(1, 'locked', 40),
            $this->row(2, 'auto'),
            $this->row(3, 'auto'),
            $this->row(4, 'auto'),
        ]));
        $this->assertSame(40.0, $out[1]);
        $this->assertSame([20.0, 20.0, 20.0], [$out[2], $out[3], $out[4]]);
    }

    public function test_by_units_rows_scale_proportionally_into_what_is_left(): void
    {
        $out = FunctionWeightBalancer::compute(collect([
            $this->row(1, 'locked', 20),
            $this->row(2, 'by_units', 75),
            $this->row(3, 'by_units', 25),
        ]));
        $this->assertSame([20.0, 60.0, 20.0], [$out[1], $out[2], $out[3]]);
    }

    public function test_auto_row_counts_as_an_average_row_next_to_by_units_rows(): void
    {
        $out = FunctionWeightBalancer::compute(collect([
            $this->row(1, 'by_units', 60),
            $this->row(2, 'by_units', 40),
            $this->row(3, 'auto'),
        ]));
        // shares 60 / 40 / 50 (the mean) of 150
        $this->assertSame(40.0, $out[1]);
        $this->assertSame(26.67, $out[2]);
        $this->assertSame(33.33, $out[3]);
        $this->assertEquals(100.0, round(array_sum($out), 2));
    }

    public function test_locked_rows_over_100_leave_nothing_for_the_others(): void
    {
        $out = FunctionWeightBalancer::compute(collect([
            $this->row(1, 'locked', 70),
            $this->row(2, 'locked', 50),
            $this->row(3, 'auto'),
        ]));
        $this->assertSame(0.0, $out[3]);
    }

    public function test_only_locked_rows_are_left_untouched_even_when_under_100(): void
    {
        $out = FunctionWeightBalancer::compute(collect([$this->row(1, 'locked', 30)]));
        $this->assertSame([1 => 30.0], $out);
    }
}
