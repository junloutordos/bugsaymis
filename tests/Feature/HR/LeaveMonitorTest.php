<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveRecall;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Today is pinned to Fri 2026-12-18. */
class LeaveMonitorTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private LeaveType $sl;
    private User $chiefA;
    private User $chiefB;
    private User $empA;
    private User $empB;
    private User $ocd;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 09:00:00');

        $mk = fn (string $c, bool $recallable) => LeaveType::create(['code' => $c, 'name' => $c.' Leave', 'is_creditable' => false, 'is_deductible' => false, 'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'recallable' => $recallable]);
        $this->vl = $mk('VL', true);
        $this->sl = $mk('SL', false);

        [$this->chiefA, $this->empA] = $this->division('Alpha');
        [$this->chiefB, $this->empB] = $this->division('Beta');
        $this->ocd = $this->withRole('OCD');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function division(string $name): array
    {
        $chief = User::factory()->create();
        $d = Division::create(['division_name' => $name, 'acronym' => strtoupper(substr($name, 0, 2)), 'division_chief_id' => $chief->id, 'status' => 'active']);
        $chief->update(['division_id' => $d->id]);

        return [$chief, User::factory()->create(['division_id' => $d->id])];
    }

    private function withRole(string $role, array $perms = []): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($perms as $p) {
            $r->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['name' => $p], ['module' => 'HR', 'description' => $p])->id);
        }
        $u = User::factory()->create();
        $u->roles()->attach($r->id);

        return $u->fresh();
    }

    private function leave(User $u, array $dates, ?LeaveType $type = null, string $status = 'approved'): LeaveApplication
    {
        return LeaveApplication::create([
            'user_id' => $u->id, 'leave_type_id' => ($type ?? $this->vl)->id, 'date_from' => $dates[0], 'date_to' => end($dates),
            'dates' => $dates, 'days_applied' => count($dates), 'status' => $status,
        ]);
    }

    private function props(User $as, array $query = []): array
    {
        return $this->actingAs($as)->get(route('hr.leave.monitor', $query))->assertOk()->viewData('page')['props'];
    }

    public function test_chief_sees_only_own_division(): void
    {
        $this->leave($this->empA, ['2026-12-21']);
        $this->leave($this->empB, ['2026-12-21']);

        $p = $this->props($this->chiefA);

        $this->assertSame('division', $p['scope']['type']);
        $this->assertSame([$this->empA->id], array_column($p['rows'], 'user_id'));
        $this->assertArrayNotHasKey('divisions_breakdown', $p);
    }

    public function test_ocd_sees_campus_and_division_breakdown(): void
    {
        $this->leave($this->empA, ['2026-12-21']);
        $this->leave($this->empB, ['2026-12-22']);

        $p = $this->props($this->ocd);

        $this->assertSame('campus', $p['scope']['type']);
        $this->assertEqualsCanonicalizing([$this->empA->id, $this->empB->id], array_column($p['rows'], 'user_id'));
        $this->assertCount(2, array_filter($p['divisions_breakdown'], fn ($d) => $d['upcoming_7'] === 1));
    }

    public function test_hr_with_view_permission_sees_campus_but_cannot_recall(): void
    {
        $this->leave($this->empA, ['2026-12-21']);
        $hr = $this->withRole('HR Officer', ['hr.leave.monitor.view']);

        $p = $this->props($hr);

        $this->assertSame('campus', $p['scope']['type']);
        $this->assertCount(1, $p['rows']);
        $this->assertFalse($p['rows'][0]['can_recall']);
    }

    public function test_plain_employee_gets_403(): void
    {
        $this->actingAs($this->empA)->get(route('hr.leave.monitor'))->assertForbidden();
    }

    public function test_kpis_count_today_next7_pending_and_recalled_this_month(): void
    {
        $this->leave($this->empA, ['2026-12-17', '2026-12-18', '2026-12-21']);   // on leave today
        $this->leave($this->empB, ['2026-12-22']);                               // starts within 7 days
        $this->leave($this->empA, ['2027-01-12']);                               // far away
        $this->leave($this->empB, ['2026-12-22'], status: 'pending');            // not approved: ignored
        $pending = $this->leave($this->empA, ['2026-12-23']);
        $this->recall($pending, 'recommended');
        $this->recall($this->leave($this->empB, ['2026-12-24']), 'approved', decidedAt: '2026-12-10 10:00:00');
        $this->recall($this->leave($this->empB, ['2026-12-28']), 'approved', decidedAt: '2026-11-30 10:00:00');

        $k = $this->props($this->ocd)['kpis'];

        $this->assertSame(1, $k['on_leave_today']);
        $this->assertSame(3, $k['starting_7_days']);   // 12-22, 12-23, 12-24
        $this->assertSame(1, $k['recalls_pending']);
        $this->assertSame(1, $k['recalled_this_month']);
    }

    private function recall(LeaveApplication $leave, string $status, ?string $decidedAt = null): LeaveRecall
    {
        return LeaveRecall::create([
            'recall_no' => 'RC-2026-'.str_pad((string) (LeaveRecall::count() + 1), 4, '0', STR_PAD_LEFT), 'leave_application_id' => $leave->id,
            'dates' => [$leave->date_from->toDateString()], 'days' => 1, 'exigency' => 'Year-end audit needs this employee on site.',
            'status' => $status, 'recommended_by' => $this->chiefA->id, 'recommended_at' => now(), 'decided_at' => $decidedAt,
        ]);
    }

    public function test_can_recall_only_for_the_chief_on_recallable_future_leave(): void
    {
        $this->leave($this->empA, ['2026-12-21']);                     // recallable, upcoming
        $this->leave($this->empA, ['2026-12-22'], $this->sl);          // not recallable type
        $this->leave($this->empA, ['2026-12-10']);                     // all past (outside window)
        $this->leave($this->empB, ['2026-12-21']);                     // other division

        $byChief = collect($this->props($this->chiefA)['rows'])->pluck('can_recall', 'type_code');
        $this->assertTrue($byChief['VL']);
        $this->assertFalse($byChief['SL']);
        $this->assertCount(2, $this->props($this->chiefA)['rows']);

        $b = $this->props($this->chiefB)['rows'];
        $this->assertCount(1, $b);
        $this->assertTrue($b[0]['can_recall']);
        $this->assertSame([false, false, false], collect($this->props($this->ocd)['rows'])->pluck('can_recall')->all());   // the Director decides; she does not recommend
    }

    public function test_filters_narrow_the_rows(): void
    {
        $this->leave($this->empA, ['2026-12-21']);
        $this->leave($this->empB, ['2026-12-21'], $this->sl);

        $this->assertCount(1, $this->props($this->ocd, ['leave_type_id' => $this->sl->id])['rows']);
        $this->assertCount(1, $this->props($this->ocd, ['division_id' => $this->empA->division_id])['rows']);
        $this->assertCount(1, $this->props($this->ocd, ['q' => $this->empB->name])['rows']);
        // A chief cannot widen the scope through the filter.
        $this->assertSame([], $this->props($this->chiefA, ['division_id' => $this->empB->division_id])['rows']);
    }

    public function test_recall_lists_carry_the_actions_each_viewer_may_take(): void
    {
        $open = $this->recall($this->leave($this->empA, ['2026-12-21']), 'recommended');
        $this->recall($this->leave($this->empA, ['2026-12-22']), 'rejected', decidedAt: '2026-12-17 09:00:00');

        $asOcd = $this->props($this->ocd)['recalls'];
        $this->assertCount(1, $asOcd['pending']);
        $this->assertTrue($asOcd['pending'][0]['can_decide']);
        $this->assertCount(1, $asOcd['history']);

        $asChief = $this->props($this->chiefA)['recalls'];
        $this->assertFalse($asChief['pending'][0]['can_decide']);
        $this->assertTrue($asChief['pending'][0]['can_withdraw']);
        $this->assertSame($open->id, $asChief['pending'][0]['id']);
    }

    public function test_query_count_does_not_grow_with_the_number_of_leaves(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->chiefA)->get(route('hr.leave.monitor'))->assertOk();

            return count(DB::getQueryLog());
        };
        $add = function (int $n): void {
            foreach (range(1, $n) as $i) {
                $this->leave(User::factory()->create(['division_id' => $this->empA->division_id]), ['2026-12-21', '2026-12-22']);
            }
        };

        $add(3);
        $few = $count();
        $add(27);
        $many = $count();

        $this->assertLessThanOrEqual($few + 4, $many, "3 leaves took {$few} queries, 30 took {$many}");
    }
}
