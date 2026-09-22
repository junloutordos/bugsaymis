<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class LeaveTardinessPrepareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);
    }

    private function service(): LeaveTardinessService
    {
        return app(LeaveTardinessService::class);
    }

    private function employee(?string $category = 'Plantilla Non-Teaching', array $attrs = []): User
    {
        return User::factory()->create($attrs + ['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
    }

    private function dtr(User $user, string $date, float $late, float $undertime = 0, bool $locked = true): DtrRecord
    {
        return DtrRecord::create([
            'user_id' => $user->id, 'work_date' => $date,
            'late_minutes' => $late, 'undertime_minutes' => $undertime, 'is_locked' => $locked,
        ]);
    }

    public function test_eligible_employees_are_active_plantilla_only(): void
    {
        $pnt      = $this->employee('Plantilla Non-Teaching');
        $pt       = $this->employee('Plantilla Teaching');
        $this->employee('COS Non Teaching');
        $this->employee('COS Teaching');
        $this->employee(null);
        $this->employee('Plantilla Non-Teaching', ['status' => 'inactive']);
        $this->employee('Plantilla Non-Teaching', ['account_type' => 'student']);

        $ids = $this->service()->eligibleEmployees()->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$pnt->id, $pt->id], $ids);
    }

    public function test_prepare_builds_a_draft_with_lines_only_for_late_days_inside_the_month(): void
    {
        $user = $this->employee();
        $this->dtr($user, '2026-09-01', 10);
        $this->dtr($user, '2026-09-03', 12.5, 20);
        $this->dtr($user, '2026-09-05', 0, 0);       // on time — no line
        $this->dtr($user, '2026-08-31', 30);          // outside the month
        $this->dtr($user, '2026-10-01', 40);          // outside the month

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame('draft', $d->status);
        $this->assertSame(1, (int) $d->revision);
        $this->assertSame(2, $d->lines()->count());
        $this->assertEquals(22.5, (float) $d->late_minutes);
        $this->assertEquals(20.0, (float) $d->undertime_minutes);
        $this->assertSame(2, (int) $d->days_late);
        $this->assertSame(43, (int) $d->chargeable_minutes_vl);   // round(42.5)
        $this->assertSame(0, (int) $d->chargeable_minutes_sl);
    }

    public function test_basis_follows_vl_entitlement(): void
    {
        $pnt = $this->employee('Plantilla Non-Teaching');
        $pt  = $this->employee('Plantilla Teaching');
        $chief = $this->employee('Plantilla Teaching');
        Division::create(['division_name' => 'SSD Division', 'acronym' => 'SSD', 'division_chief_id' => $chief->id, 'status' => 'active']);

        $this->assertSame('leave_credit', $this->service()->prepareFor($pnt, 2026, 9)->basis);
        $this->assertSame('salary', $this->service()->prepareFor($pt, 2026, 9)->basis);
        $this->assertSame('leave_credit', $this->service()->prepareFor($chief, 2026, 9)->basis);
    }

    public function test_preparing_again_refreshes_minutes_but_keeps_hr_edits_and_never_duplicates(): void
    {
        $user = $this->employee();
        $keep = $this->dtr($user, '2026-09-03', 12.5, 20);
        $gone = $this->dtr($user, '2026-09-01', 10);

        $d = $this->service()->prepareFor($user, 2026, 9);
        $d->lines()->where('work_date', '2026-09-03')->first()->update(['is_excluded' => true, 'exclusion_reason' => 'OB']);

        $keep->update(['late_minutes' => 15]);           // DTR corrected
        $gone->update(['late_minutes' => 0]);            // no longer late
        $this->dtr($user, '2026-09-10', 5);              // new late day

        $again = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame($d->id, $again->id);
        $this->assertSame(1, LeaveTardinessDeduction::where('user_id', $user->id)->count());
        $this->assertSame(['2026-09-03', '2026-09-10'], $again->lines->map(fn ($l) => $l->work_date->toDateString())->all());

        $line = $again->lines->firstWhere(fn ($l) => $l->work_date->toDateString() === '2026-09-03');
        $this->assertTrue($line->is_excluded);
        $this->assertSame('OB', $line->exclusion_reason);
        $this->assertEquals(15.0, (float) $line->late_minutes);
        $this->assertEquals(35.0, (float) $again->excluded_minutes);   // 15 late + 20 undertime on the excluded day
        $this->assertSame(5, (int) $again->chargeable_minutes_vl);
    }

    public function test_prepare_covers_every_eligible_employee(): void
    {
        $a = $this->employee();
        $b = $this->employee('Plantilla Teaching');
        $this->employee('COS Teaching');

        $rows = $this->service()->prepare(2026, 9);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $rows->pluck('user_id')->all());
    }

    public function test_months_before_go_live_cannot_be_prepared(): void
    {
        $user = $this->employee();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('September 2026');
        $this->service()->prepareFor($user, 2026, 8);
    }
}
