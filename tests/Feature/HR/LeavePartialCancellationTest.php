<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeavePartialCancellation;
use App\Models\HR\LeaveType;
use App\Models\HR\Substitution;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\HR\LeaveCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cancelling only some dates of a multi-date leave (e.g. Wellness Leave filed for separate days),
 * with the credits for those dates given back. 2026-10-05, -07 and -09 are Mon, Wed and Fri.
 */
class LeavePartialCancellationTest extends TestCase
{
    use RefreshDatabase;

    private const D1 = '2026-10-05';
    private const D2 = '2026-10-07';
    private const D3 = '2026-10-09';
    private const D4 = '2026-10-12';

    private LeaveType $wl;
    private User $chief;
    private User $employee;
    private LeaveCreditService $credits;

    protected function setUp(): void
    {
        parent::setUp();

        $this->credits = app(LeaveCreditService::class);
        $this->wl = LeaveType::create([
            'code' => 'WL', 'name' => 'Wellness Leave', 'days_per_year' => 5, 'is_creditable' => true,
            'is_deductible' => true, 'auto_grant_annual' => true, 'requires_approval' => true, 'with_pay' => true,
            'applicable_employment_types' => ['permanent'], 'is_active' => true,
        ]);

        $this->chief = User::factory()->create();
        $division = Division::create([
            'division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active',
        ]);
        $this->chief->update(['division_id' => $division->id]);
        $this->employee = User::factory()->create(['division_id' => $division->id, 'emp_category' => 'Plantilla Non-Teaching']);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $user->fresh();
    }

    private function leave(array $dates, array $over = [], ?User $user = null, ?LeaveType $type = null): LeaveApplication
    {
        $user ??= $this->employee;

        return LeaveApplication::create($over + [
            'user_id' => $user->id, 'leave_type_id' => ($type ?? $this->wl)->id,
            'date_from' => $dates[0], 'date_to' => end($dates), 'dates' => $dates,
            'days_applied' => LeaveApplicationDays::of($dates), 'status' => 'approved',
        ]);
    }

    /** An approved leave whose credits have been deducted, like after final approval. */
    private function deducted(array $dates, array $over = [], ?User $user = null, ?LeaveType $type = null): LeaveApplication
    {
        $leave = $this->leave($dates, $over, $user, $type);
        $this->credits->applyLeaveDeduction($leave->id);

        return $leave->fresh();
    }

    private function used(?User $user = null, ?LeaveType $type = null): float
    {
        return (float) LeaveCredit::where('user_id', ($user ?? $this->employee)->id)
            ->where('leave_type_id', ($type ?? $this->wl)->id)->where('year', 2026)->value('used');
    }

    private function request(User $by, LeaveApplication $leave, ?array $dates, string $reason = 'Reporting for work on that day'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($by)->post(route('hr.leave.cancel.request', $leave), array_filter([
            'reason' => $reason, 'dates' => $dates,
        ], fn ($v) => $v !== null));
    }

    private function decide(User $by, LeaveApplication $leave, string $action = 'approve'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($by)->post(route('hr.leave.cancel.decide', $leave), [
            'action' => $action, 'remarks' => 'Decision recorded for the file',
        ]);
    }

    // ── The main case: one of three Wellness days ───────────────────────────

    public function test_owner_requests_one_date_and_approval_credits_it_back(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $this->assertSame(3.0, $this->used());

        $this->request($this->employee, $leave, [self::D2])->assertSessionHasNoErrors();

        $leave->refresh();
        $this->assertSame('pending', $leave->cancellation_status);
        $this->assertSame([self::D2], $leave->cancellation_dates);
        $this->assertSame([self::D1, self::D2, self::D3], $leave->leaveDates());   // nothing changes until decided
        $this->assertSame(3.0, $this->used());

        $this->decide($this->chief, $leave)->assertSessionHasNoErrors();

        $leave->refresh();
        $this->assertSame('approved', $leave->status);                     // the leave stays in force
        $this->assertSame([self::D1, self::D3], $leave->leaveDates());
        $this->assertEquals(2, (float) $leave->days_applied);
        $this->assertEquals(2, (float) $leave->days_deducted);
        $this->assertFalse($leave->is_without_pay);
        $this->assertSame([self::D1, self::D2, self::D3], $leave->original_dates);
        $this->assertEquals(3, (float) $leave->original_days_applied);
        $this->assertNull($leave->cancellation_status);
        $this->assertNull($leave->cancellation_dates);

        // The wellness day is back in the balance: 5 granted, 2 used, 3 left.
        $this->assertSame(2.0, $this->used());
        $balance = (float) LeaveCredit::where('user_id', $this->employee->id)->where('leave_type_id', $this->wl->id)->value('balance');
        $this->assertSame(3.0, $balance);

        $tx = LeaveCreditTransaction::where('type', 'RESTORATION')->where('referenceable_id', $leave->id)->first();
        $this->assertNotNull($tx);
        $this->assertEquals(1, (float) $tx->amount);
        $this->assertEquals(3, (float) $tx->balance_after);

        $record = LeavePartialCancellation::firstOrFail();
        $this->assertSame([self::D2], $record->dates);
        $this->assertEquals(1, (float) $record->credits_restored);
        $this->assertSame($this->chief->id, $record->decided_by);
        $this->assertSame($this->employee->id, $record->requested_by);
    }

    public function test_the_cancelled_day_goes_back_to_an_ordinary_dtr_day_and_the_others_stay_on_leave(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        foreach ([self::D1, self::D2] as $d) {
            DtrRecord::create(['user_id' => $this->employee->id, 'work_date' => $d, 'attendance_status' => 'on_leave', 'leave_application_id' => $leave->id]);
        }

        $this->request($this->employee, $leave, [self::D2]);
        $this->decide($this->chief, $leave);

        $kept = DtrRecord::where('work_date', self::D1)->firstOrFail();
        $this->assertSame('on_leave', $kept->attendance_status);
        $this->assertSame($leave->id, $kept->leave_application_id);

        $released = DtrRecord::where('work_date', self::D2)->firstOrFail();
        $this->assertNull($released->leave_application_id);
        $this->assertSame('absent', $released->attendance_status);   // no punches that day
    }

    public function test_a_locked_dtr_day_is_left_alone_with_a_warning(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        DtrRecord::create([
            'user_id' => $this->employee->id, 'work_date' => self::D2, 'attendance_status' => 'on_leave',
            'leave_application_id' => $leave->id, 'is_locked' => true,
        ]);

        $this->request($this->employee, $leave, [self::D2]);
        $this->decide($this->chief, $leave)->assertSessionHas('warning');

        $this->assertSame('on_leave', DtrRecord::where('work_date', self::D2)->value('attendance_status'));
        $this->assertSame([self::D1], $leave->fresh()->leaveDates());   // the leave itself is still trimmed
    }

    // ── Who can do it, and how ──────────────────────────────────────────────

    public function test_hr_or_admin_can_cancel_selected_dates_immediately(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);

        $this->request($this->admin(), $leave, [self::D1, self::D3])->assertSessionHas('success', 'Selected dates cancelled.');

        $leave->refresh();
        $this->assertSame('approved', $leave->status);
        $this->assertSame([self::D2], $leave->leaveDates());
        $this->assertSame(1.0, $this->used());
    }

    public function test_ticking_every_date_is_the_ordinary_full_cancellation(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);

        $this->request($this->employee, $leave, [self::D1, self::D2, self::D3]);
        $this->assertNull($leave->fresh()->cancellation_dates);          // stored as "whole application"
        $this->decide($this->chief, $leave);

        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertSame(0.0, $this->used());
        $this->assertSame(0, LeavePartialCancellation::count());
    }

    public function test_leaving_out_the_dates_still_cancels_the_whole_application(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);

        $this->request($this->employee, $leave, null);
        $this->decide($this->chief, $leave);

        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertSame(0.0, $this->used());
    }

    public function test_a_date_that_is_not_part_of_the_leave_is_refused(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);

        $this->request($this->employee, $leave, [self::D3])->assertSessionHasErrors('dates');

        $this->assertNull($leave->fresh()->cancellation_status);
    }

    public function test_rejecting_keeps_every_date_and_credit(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);

        $this->request($this->employee, $leave, [self::D2]);
        $this->decide($this->chief, $leave, 'reject');

        $leave->refresh();
        $this->assertSame('rejected', $leave->cancellation_status);
        $this->assertSame([self::D1, self::D2, self::D3], $leave->leaveDates());
        $this->assertSame(3.0, $this->used());
        $this->assertSame(0, LeavePartialCancellation::count());
    }

    public function test_withdrawing_clears_the_selected_dates(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        $this->request($this->employee, $leave, [self::D2]);

        $this->actingAs($this->employee)->post(route('hr.leave.cancel.withdraw', $leave));

        $leave->refresh();
        $this->assertNull($leave->cancellation_status);
        $this->assertNull($leave->cancellation_dates);
    }

    public function test_hr_cancelling_a_pending_request_from_the_inbox_cancels_only_the_requested_dates(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $this->request($this->employee, $leave, [self::D3]);

        // Inbox "Cancel now" by HR posts a reason only; the dates come from the pending request.
        $this->request($this->admin(), $leave->fresh(), null, 'Cancelled by HR on the employee request');

        $leave->refresh();
        $this->assertSame('approved', $leave->status);
        $this->assertSame([self::D1, self::D2], $leave->leaveDates());
        $this->assertSame(2.0, $this->used());
    }

    // ── Several rounds ──────────────────────────────────────────────────────

    public function test_cancelling_in_two_rounds_then_the_last_date_ends_the_leave(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $admin = $this->admin();

        $this->request($admin, $leave, [self::D2]);
        $this->request($admin, $leave->fresh(), [self::D3]);

        $leave->refresh();
        $this->assertSame([self::D1], $leave->leaveDates());
        $this->assertEquals(1, (float) $leave->days_deducted);
        $this->assertSame([self::D1, self::D2, self::D3], $leave->original_dates);   // first filing kept
        $this->assertSame(2, LeavePartialCancellation::count());
        $this->assertSame(1.0, $this->used());

        // Asking for the same date again is refused.
        $this->request($admin, $leave, [self::D2])->assertSessionHasErrors('dates');

        // Dropping the last date is a normal full cancellation.
        $this->request($admin, $leave->fresh(), [self::D1]);
        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertSame(0.0, $this->used());
    }

    // ── Credit rules ────────────────────────────────────────────────────────

    public function test_without_pay_days_are_dropped_before_any_credit_is_given_back(): void
    {
        $vl = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'days_per_year' => 15, 'is_creditable' => true,
            'is_deductible' => true, 'requires_approval' => true, 'with_pay' => true,
            'applicable_employment_types' => ['permanent'], 'is_active' => true,
        ]);
        $this->credits->initializeLeaveCredits($this->employee->id, ['VL' => 2.0], 'Init', 2026);

        // 4 days filed against 2 credits: 2 paid, 2 without pay.
        $leave = $this->deducted([self::D1, self::D2, self::D3, self::D4], [], null, $vl);
        $this->assertEquals(2, (float) $leave->days_deducted);
        $this->assertTrue($leave->is_without_pay);
        $admin = $this->admin();

        // Dropping one day still leaves 3 days against 2 credits: nothing to credit back.
        $this->request($admin, $leave, [self::D4]);
        $leave->refresh();
        $this->assertEquals(2, (float) $leave->days_deducted);
        $this->assertTrue($leave->is_without_pay);
        $this->assertSame(2.0, $this->used(null, $vl));

        // Dropping two more leaves 1 day: one credit goes back and nothing is without pay any more.
        $this->request($admin, $leave, [self::D2, self::D3]);
        $leave->refresh();
        $this->assertEquals(1, (float) $leave->days_deducted);
        $this->assertFalse($leave->is_without_pay);
        $this->assertSame(1.0, $this->used(null, $vl));
        $this->assertEquals(0, (float) LeavePartialCancellation::first()->credits_restored);
        $this->assertEquals(1, (float) LeavePartialCancellation::latest('id')->first()->credits_restored);
    }

    public function test_cos_leave_can_be_trimmed_without_touching_any_credit(): void
    {
        $cos = User::factory()->create(['emp_category' => 'COS Non Teaching']);
        $leave = $this->deducted([self::D1, self::D2], [], $cos);
        $this->assertTrue($leave->is_without_pay);

        $this->request($this->admin(), $leave, [self::D2]);

        $leave->refresh();
        $this->assertSame([self::D1], $leave->leaveDates());
        $this->assertTrue($leave->is_without_pay);
        $this->assertSame(0, LeaveCreditTransaction::where('type', 'RESTORATION')->count());
    }

    public function test_teaching_sick_leave_credits_are_restored_whole_only(): void
    {
        $sl = LeaveType::create([
            'code' => 'SL', 'name' => 'Sick Leave', 'days_per_year' => 15, 'is_creditable' => true,
            'is_deductible' => true, 'requires_approval' => true, 'with_pay' => true,
            'applicable_employment_types' => ['permanent'], 'is_active' => true,
        ]);
        $teacher = User::factory()->create(['emp_category' => 'Plantilla Teaching']);
        $leave = $this->leave([self::D1, self::D2], [], $teacher, $sl);

        $this->request($this->admin(), $leave, [self::D2])->assertSessionHasErrors('dates');
        $this->assertSame([self::D1, self::D2], $leave->fresh()->leaveDates());

        // Before approval nothing is deducted yet, so dates may be dropped.
        $pending = $this->leave([self::D1, self::D2], ['status' => 'forwarded'], $teacher, $sl);
        $this->request($this->admin(), $pending, [self::D2])->assertSessionHasNoErrors();
        $this->assertSame([self::D1], $pending->fresh()->leaveDates());
    }

    public function test_a_legacy_leave_without_per_date_data_cannot_be_trimmed(): void
    {
        $leave = $this->leave([self::D1, self::D2], ['dates' => null, 'source' => 'legacy', 'date_to' => self::D3, 'days_applied' => 3, 'days_deducted' => 3]);

        $this->request($this->admin(), $leave, [self::D2])->assertSessionHasErrors('dates');
    }

    public function test_dates_can_be_dropped_before_approval_without_touching_credits(): void
    {
        $leave = $this->leave([self::D1, self::D2, self::D3], ['status' => 'forwarded']);

        $this->request($this->employee, $leave, [self::D3]);
        $this->decide($this->chief, $leave);

        $leave->refresh();
        $this->assertSame('forwarded', $leave->status);
        $this->assertSame([self::D1, self::D2], $leave->leaveDates());
        $this->assertEquals(2, (float) $leave->days_applied);
        $this->assertSame(0, LeaveCreditTransaction::count());
        $this->assertEquals(0, (float) LeavePartialCancellation::firstOrFail()->credits_restored);
    }

    // ── Other things that follow the leave's dates ──────────────────────────

    public function test_a_substitution_is_revoked_only_when_none_of_its_dates_stay_on_leave(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $substitute = User::factory()->create();
        $make = fn (string $day) => Substitution::create([
            'original_user_id' => $this->employee->id, 'substitute_user_id' => $substitute->id,
            'absentable_type' => LeaveApplication::class, 'absentable_id' => $leave->id,
            'start_date' => $day, 'end_date' => $day, 'status' => 'approved', 'nominated_by' => $this->employee->id,
        ]);
        $onD2 = $make(self::D2);
        $onD1 = $make(self::D1);

        $this->request($this->admin(), $leave, [self::D2]);

        $this->assertSame('revoked', $onD2->fresh()->status);
        $this->assertSame('approved', $onD1->fresh()->status);
    }

    public function test_full_cancellation_now_releases_the_dtr_days_too(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        foreach ([self::D1, self::D2] as $d) {
            DtrRecord::create(['user_id' => $this->employee->id, 'work_date' => $d, 'attendance_status' => 'on_leave', 'leave_application_id' => $leave->id]);
        }

        $this->request($this->admin(), $leave, null);

        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertSame(0, DtrRecord::where('leave_application_id', $leave->id)->count());
        $this->assertSame(0, DtrRecord::where('attendance_status', 'on_leave')->count());
    }

    public function test_the_approvals_inbox_shows_which_dates_are_asked_for(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $this->request($this->employee, $leave, [self::D2]);

        $tabs = collect((new ApprovalInboxService($this->chief))->getPendingItems())->keyBy('type');
        $item = $tabs['leave_cancellations']['items'][0];

        $this->assertStringContainsString('cancel 1 date(s) only', $item['summary']);
        $fields = collect($item['sections'][0]['fields'])->keyBy('label');
        $this->assertStringContainsString('Oct 07, 2026', $fields['Dates to cancel']['value']);
        $this->assertStringNotContainsString('Oct 05, 2026', $fields['Dates to cancel']['value']);
    }

    public function test_the_printed_form_carries_the_cancelled_dates(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $this->request($this->admin(), $leave, [self::D2]);

        $this->actingAs($this->admin())->get(route('hr.leave.print', $leave))
            ->assertInertia(fn ($page) => $page
                ->where('application.dates', [self::D1, self::D3])
                ->where('application.partial_cancellations.0.dates', [self::D2]));
    }

    public function test_the_show_page_offers_the_dates_and_the_history(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $this->request($this->admin(), $leave, [self::D2]);

        $this->actingAs($this->admin())->get(route('hr.leave.show', $leave))
            ->assertInertia(fn ($page) => $page
                ->where('cancellableDates.0.date', self::D1)
                ->where('cancellableDates.0.days', 1)
                ->where('partialCancelBlockedReason', null)
                ->where('application.partial_cancellations.0.dates', [self::D2]));
    }
}

/** Weekday count, the way a filing computes days_applied. */
final class LeaveApplicationDays
{
    public static function of(array $dates): float
    {
        return \App\Services\HR\LeavePartialCancellationService::daysFor($dates);
    }
}
