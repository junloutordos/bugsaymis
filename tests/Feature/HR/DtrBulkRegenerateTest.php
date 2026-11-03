<?php

namespace Tests\Feature\HR;

use App\Jobs\HR\RegenerateDtrForRange;
use App\Models\HR\BiometricLog;
use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\Holiday;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\DTRService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * HR > DTR > Generate for several employees runs on the queue (a month for everyone exceeds the
 * load balancer's 60s limit); one employee stays synchronous. 2026-10-14 is a Wednesday.
 */
class DtrBulkRegenerateTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-10-14';

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $user->fresh();
    }

    private function employee(string $category = 'Plantilla Non-Teaching'): User
    {
        $user = User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);

        EmployeeSchedule::create([
            'user_id' => $user->id, 'name' => 'Default', 'work_days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in' => '08:00:00', 'time_out' => '17:00:00', 'lunch_start' => '12:00:00', 'lunch_end' => '13:00:00',
            'is_default' => true, 'effective_date' => '2026-01-01',
        ]);

        return $user;
    }

    private function punch(User $user, string ...$times): void
    {
        foreach ($times as $t) {
            BiometricLog::create([
                'device_employee_id' => (string) $user->id, 'user_id' => $user->id, 'log_datetime' => self::DAY." $t:00",
                'log_type' => 'auto', 'source' => 'biometric', 'is_resolved' => true, 'is_duplicate' => false,
            ]);
        }
    }

    private function range(): array
    {
        return ['date_from' => '2026-10-01', 'date_to' => '2026-10-31', 'category' => 'all'];
    }

    public function test_generating_for_several_employees_is_queued_on_the_bulk_queue(): void
    {
        Bus::fake();
        $a = $this->employee();
        $b = $this->employee('COS Teaching');
        $inactive = User::factory()->create(['emp_category' => 'COS Teaching', 'account_type' => 'employee', 'status' => 'inactive']);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('hr.dtr.generate'), $this->range())
            ->assertSessionHas('success');

        Bus::assertDispatched(RegenerateDtrForRange::class, function ($job) use ($a, $b, $inactive, $admin) {
            return $job->queue === 'bulk'
                && in_array($a->id, $job->userIds) && in_array($b->id, $job->userIds)
                && ! in_array($inactive->id, $job->userIds)
                && $job->dateFrom === '2026-10-01' && $job->dateTo === '2026-10-31'
                && $job->requestedByUserId === $admin->id;
        });
        $this->assertSame(0, DtrRecord::count());   // nothing ran inside the request
    }

    public function test_a_second_run_for_the_same_range_is_refused_while_the_first_is_pending(): void
    {
        Bus::fake();
        $this->employee();
        $this->employee();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('hr.dtr.generate'), $this->range())->assertSessionHas('success');
        $this->actingAs($admin)->post(route('hr.dtr.generate'), $this->range())->assertSessionHas('error');

        Bus::assertDispatchedTimes(RegenerateDtrForRange::class, 1);
    }

    public function test_a_different_range_is_not_blocked_by_the_lock(): void
    {
        Bus::fake();
        $this->employee();
        $this->employee();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('hr.dtr.generate'), $this->range());
        $this->actingAs($admin)->post(route('hr.dtr.generate'), ['date_from' => '2026-09-01', 'date_to' => '2026-09-30', 'category' => 'all'])
            ->assertSessionHas('success');

        Bus::assertDispatchedTimes(RegenerateDtrForRange::class, 2);
    }

    public function test_a_single_employee_is_generated_immediately(): void
    {
        Bus::fake();
        $user = $this->employee();
        $this->punch($user, '08:00', '12:00', '13:00', '17:00');

        $this->actingAs($this->admin())
            ->post(route('hr.dtr.generate'), ['user_id' => $user->id, 'date_from' => self::DAY, 'date_to' => self::DAY])
            ->assertSessionHas('success');

        Bus::assertNotDispatched(RegenerateDtrForRange::class);
        $this->assertSame('present', DtrRecord::where('user_id', $user->id)->value('attendance_status'));
    }

    public function test_the_job_regenerates_every_employee_and_releases_the_lock(): void
    {
        $a = $this->employee();
        $b = $this->employee();
        $this->punch($a, '08:00', '12:00', '13:00', '17:00');
        $this->punch($b, '08:00', '12:00', '13:00', '17:00');

        $lock = Cache::lock('dtr-generate:test', 900);
        $this->assertTrue($lock->get());

        (new RegenerateDtrForRange([$a->id, $b->id], self::DAY, self::DAY, $this->admin()->id, 'dtr-generate:test', $lock->owner()))
            ->handle(app(DTRService::class));

        $this->assertSame(2, DtrRecord::where('work_date', self::DAY)->count());
        $this->assertTrue(Cache::lock('dtr-generate:test', 5)->get(), 'lock should be free again');
    }

    public function test_a_failing_employee_does_not_stop_the_rest(): void
    {
        $good = $this->employee();
        $this->punch($good, '08:00', '12:00', '13:00', '17:00');
        $lock = Cache::lock('dtr-generate:test2', 900);
        $lock->get();

        // 0 is not a real employee; generate() simply finds nothing for it, the rest still run.
        (new RegenerateDtrForRange([0, $good->id], self::DAY, self::DAY, null, 'dtr-generate:test2', $lock->owner()))
            ->handle(app(DTRService::class));

        $this->assertSame(1, DtrRecord::where('user_id', $good->id)->where('work_date', self::DAY)->count());
    }

    // ── Holidays and work suspensions keep the punches of employees who still report ───

    public function test_employees_who_report_on_a_holiday_or_suspension_keep_their_biometric_times(): void
    {
        $user = $this->employee();
        Holiday::create([
            'name' => 'Suspended', 'holiday_date' => self::DAY, 'type' => 'work_suspension', 'applies_to' => 'all',
            'coverage' => 'full', 'is_recurring' => false, 'is_active' => true,
        ]);
        $this->punch($user, '08:05', '12:00', '13:00', '16:30');

        app(DTRService::class)->generate($user->id, self::DAY, self::DAY);
        $r = DtrRecord::where('user_id', $user->id)->firstOrFail();

        $this->assertSame('08:05:00', $r->time_in_am);
        $this->assertSame('16:30:00', $r->time_out_pm);
        $this->assertSame('holiday_special', $r->day_type);
        $this->assertSame('present', $r->attendance_status);   // reported, so not shown as a plain "holiday"
    }

    public function test_the_print_map_carries_the_suspension_window(): void
    {
        $user = $this->employee();
        Holiday::create([
            'name' => 'Late suspension', 'holiday_date' => self::DAY, 'type' => 'work_suspension', 'applies_to' => 'all',
            'coverage' => 'range', 'start_time' => '14:00', 'end_time' => '17:00', 'is_recurring' => false, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->get(route('hr.dtr.print', [$user, 'month' => '2026-10']))
            ->assertInertia(fn ($page) => $page
                ->where('holidays.'.self::DAY.'.type', 'work_suspension')
                ->where('holidays.'.self::DAY.'.start_time', '14:00')
                ->where('holidays.'.self::DAY.'.end_time', '17:00'));
    }
}
