<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveTardinessDeductionLine;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTardinessModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_config_defaults(): void
    {
        $this->assertSame('2026-09', config('leave_tardiness.first_month'));
        $this->assertSame(22, config('leave_tardiness.daily_rate_divisor'));
    }

    public function test_deduction_has_lines_and_defaults(): void
    {
        $user = User::factory()->create();
        $d = LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9]);
        $d->lines()->create(['work_date' => '2026-09-03', 'late_minutes' => 12.5, 'undertime_minutes' => 0]);

        $d->refresh();
        $this->assertSame('draft', $d->status);
        $this->assertSame('leave_credit', $d->basis);
        $this->assertSame(1, (int) $d->revision);
        $this->assertSame(1, $d->lines()->count());
        $this->assertSame('2026-09-03', $d->lines->first()->work_date->toDateString());
        $this->assertSame('VL', $d->lines->first()->charge_to);
        $this->assertFalse((bool) $d->lines->first()->is_excluded);
    }

    public function test_one_row_per_user_month_revision(): void
    {
        $user = User::factory()->create();
        LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9]);

        LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9, 'revision' => 2]);
        $this->assertSame(2, LeaveTardinessDeduction::where('user_id', $user->id)->count());

        $this->expectException(QueryException::class);
        LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9, 'revision' => 2]);
    }

    public function test_one_line_per_deduction_and_day(): void
    {
        $user = User::factory()->create();
        $d = LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9]);
        $d->lines()->create(['work_date' => '2026-09-03', 'late_minutes' => 5]);

        $this->expectException(QueryException::class);
        LeaveTardinessDeductionLine::create(['deduction_id' => $d->id, 'work_date' => '2026-09-03', 'late_minutes' => 9]);
    }
}
