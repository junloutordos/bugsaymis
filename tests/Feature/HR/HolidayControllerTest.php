<?php

namespace Tests\Feature\HR;

use App\Jobs\HR\RegenerateDtrForHoliday;
use App\Models\HR\BiometricLog;
use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\Holiday;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class HolidayControllerTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $user->fresh();
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'name'         => 'Christmas Eve',
            'holiday_date' => '2026-12-24',
            'type'         => 'special_non_working',
            'coverage'     => 'full',
            'is_recurring' => false,
            'is_active'    => true,
        ];
    }

    public function test_a_half_day_holiday_can_be_added(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('hr.holidays.store'), $this->payload(['coverage' => 'pm']))
            ->assertRedirect();

        $h = Holiday::firstOrFail();
        $this->assertSame('pm', $h->coverage);
        $this->assertNull($h->start_time);
        $this->assertSame('Afternoon only', $h->coverage_label);
    }

    public function test_a_time_range_holiday_stores_its_window(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('hr.holidays.store'), $this->payload([
                'type' => 'work_suspension', 'coverage' => 'range', 'start_time' => '13:00', 'end_time' => '17:00',
            ]))
            ->assertSessionHasNoErrors();

        $h = Holiday::firstOrFail();
        $this->assertSame('work_suspension', $h->type);
        $this->assertSame('13:00', $h->start_time);
        $this->assertSame('17:00', $h->end_time);
        $this->assertSame('1:00 PM - 5:00 PM', $h->coverage_label);
    }

    public function test_times_are_dropped_unless_coverage_is_a_range(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('hr.holidays.store'), $this->payload(['coverage' => 'am', 'start_time' => '13:00', 'end_time' => '17:00']))
            ->assertSessionHasNoErrors();

        $h = Holiday::firstOrFail();
        $this->assertNull($h->start_time);
        $this->assertNull($h->end_time);
    }

    public function test_a_range_needs_both_times_and_the_end_after_the_start(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)
            ->post(route('hr.holidays.store'), $this->payload(['coverage' => 'range']))
            ->assertSessionHasErrors(['start_time', 'end_time']);

        $this->actingAs($admin)
            ->post(route('hr.holidays.store'), $this->payload(['coverage' => 'range', 'start_time' => '15:00', 'end_time' => '13:00']))
            ->assertSessionHasErrors('end_time');

        $this->assertSame(0, Holiday::count());
    }

    public function test_unknown_coverage_or_type_is_rejected(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('hr.holidays.store'), $this->payload(['coverage' => 'evening', 'type' => 'bogus']))
            ->assertSessionHasErrors(['coverage', 'type']);
    }

    public function test_a_duplicate_date_and_type_gets_a_validation_message(): void
    {
        $admin = $this->administrator();
        Holiday::create($this->payload());

        $this->actingAs($admin)
            ->post(route('hr.holidays.store'), $this->payload(['name' => 'Again']))
            ->assertSessionHasErrors(['holiday_date' => 'A holiday of this type is already recorded on that date for the same employees.']);

        // Same date but another type is fine, and editing a row does not clash with itself.
        $this->actingAs($admin)
            ->post(route('hr.holidays.store'), $this->payload(['type' => 'work_suspension', 'coverage' => 'pm']))
            ->assertSessionHasNoErrors();

        $existing = Holiday::where('type', 'special_non_working')->firstOrFail();
        $this->actingAs($admin)
            ->put(route('hr.holidays.update', $existing), $this->payload(['coverage' => 'am']))
            ->assertSessionHasNoErrors();
        $this->assertSame('am', $existing->fresh()->coverage);
    }

    public function test_users_without_dtr_manage_permission_are_refused(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('hr.holidays.store'), $this->payload())
            ->assertForbidden();

        $this->assertSame(0, Holiday::count());
    }

    public function test_the_index_lists_coverage(): void
    {
        Holiday::create($this->payload(['coverage' => 'am']));

        $this->actingAs($this->administrator())
            ->get(route('hr.holidays.index'))
            ->assertInertia(fn ($page) => $page
                ->component('HR/Holidays/Index')
                ->where('holidays.0.coverage', 'am')
                ->where('holidays.0.coverage_label', 'Morning only'));
    }

    // ── DTR refresh ─────────────────────────────────────────────────────────

    public function test_saving_a_past_holiday_queues_a_dtr_refresh_on_the_bulk_queue(): void
    {
        Bus::fake();

        $this->actingAs($this->administrator())
            ->post(route('hr.holidays.store'), $this->payload(['holiday_date' => '2026-10-14', 'coverage' => 'pm']));

        Bus::assertDispatched(RegenerateDtrForHoliday::class, function ($job) {
            return $job->dates === ['2026-10-14'] && $job->queue === 'bulk';
        });
    }

    public function test_a_future_holiday_does_not_queue_a_refresh(): void
    {
        Bus::fake();

        $this->actingAs($this->administrator())
            ->post(route('hr.holidays.store'), $this->payload(['holiday_date' => now()->addMonths(2)->toDateString()]));

        Bus::assertNotDispatched(RegenerateDtrForHoliday::class);
    }

    public function test_moving_a_holiday_refreshes_both_the_old_and_the_new_date(): void
    {
        $holiday = Holiday::create($this->payload(['holiday_date' => '2026-10-14']));
        Bus::fake();

        $this->actingAs($this->administrator())
            ->put(route('hr.holidays.update', $holiday), $this->payload(['holiday_date' => '2026-10-15']));

        Bus::assertDispatched(RegenerateDtrForHoliday::class, function ($job) {
            return collect($job->dates)->sort()->values()->all() === ['2026-10-14', '2026-10-15'];
        });
    }

    public function test_the_job_rederives_existing_dtr_rows_for_the_holiday_date(): void
    {
        $date = '2026-10-14';
        $user = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);
        EmployeeSchedule::create([
            'user_id' => $user->id, 'name' => 'Default', 'work_days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in' => '08:00:00', 'time_out' => '17:00:00', 'lunch_start' => '12:00:00', 'lunch_end' => '13:00:00',
            'is_default' => true, 'effective_date' => '2026-01-01',
        ]);
        foreach (['08:00', '12:00'] as $t) {
            BiometricLog::create([
                'device_employee_id' => (string) $user->id, 'user_id' => $user->id, 'log_datetime' => "$date $t:00",
                'log_type' => 'auto', 'source' => 'biometric', 'is_resolved' => true, 'is_duplicate' => false,
            ]);
        }

        // Before the holiday exists the 12:00 departure is 5h of undertime.
        app(\App\Services\HR\DTRService::class)->generate($user->id, $date, $date);
        $this->assertEquals(300, (float) DtrRecord::where('user_id', $user->id)->firstOrFail()->undertime_minutes);

        // Adding the afternoon holiday refreshes that row (queue runs sync under test).
        $this->actingAs($this->administrator())
            ->post(route('hr.holidays.store'), $this->payload(['holiday_date' => $date, 'coverage' => 'pm']))
            ->assertSessionHasNoErrors();

        $record = DtrRecord::where('user_id', $user->id)->firstOrFail();
        $this->assertEquals(0, (float) $record->undertime_minutes);
        $this->assertNotNull($record->holiday_id);

        // Removing it restores the old result and clears the link.
        $this->actingAs($this->administrator())
            ->delete(route('hr.holidays.destroy', Holiday::firstOrFail()));

        $record->refresh();
        $this->assertEquals(300, (float) $record->undertime_minutes);
        $this->assertNull($record->holiday_id);
    }
}
