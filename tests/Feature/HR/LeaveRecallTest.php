<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveRecall;
use App\Models\HR\LeaveType;
use App\Models\HR\Substitution;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\LeaveCreditService;
use App\Services\HR\LeaveRecallService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Today is pinned to Fri 2026-12-18; D1..D3 are Mon..Wed of the next week. */
class LeaveRecallTest extends TestCase
{
    use RefreshDatabase;

    private const D1 = '2026-12-21';
    private const D2 = '2026-12-22';
    private const D3 = '2026-12-23';
    private const EXIGENCY = 'Year-end audit and liquidation deadline need this employee on site.';

    private LeaveType $vl;
    private User $chief;
    private User $employee;
    private User $ocd;
    private LeaveCreditService $credits;
    private LeaveRecallService $recalls;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 09:00:00');

        $this->credits = app(LeaveCreditService::class);
        $this->recalls = app(LeaveRecallService::class);
        $this->vl = $this->type('VL', 15);

        $this->chief = User::factory()->create();
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->chief->update(['division_id' => $division->id]);
        $this->employee = User::factory()->create(['division_id' => $division->id, 'emp_category' => 'Plantilla Non-Teaching']);
        $this->ocd = $this->withRole('OCD');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function type(string $code, float $days, bool $recallable = true): LeaveType
    {
        return LeaveType::create([
            'code' => $code, 'name' => $code.' Leave', 'days_per_year' => $days, 'is_creditable' => true, 'is_deductible' => true,
            'auto_grant_annual' => true, 'requires_approval' => true, 'with_pay' => true,
            'applicable_employment_types' => ['permanent'], 'is_active' => true, 'recallable' => $recallable,
        ]);
    }

    private function withRole(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);

        return $user->fresh();
    }

    private function deducted(array $dates, ?User $user = null, ?LeaveType $type = null, array $over = []): LeaveApplication
    {
        $leave = LeaveApplication::create($over + [
            'user_id' => ($user ?? $this->employee)->id, 'leave_type_id' => ($type ?? $this->vl)->id,
            'date_from' => $dates[0], 'date_to' => end($dates), 'dates' => $dates,
            'days_applied' => LeavePartialCancellationDays::of($dates), 'status' => 'approved',
        ]);
        $this->credits->applyLeaveDeduction($leave->id);

        return $leave->fresh();
    }

    private function used(?LeaveType $type = null): float
    {
        return (float) LeaveCredit::where('user_id', $this->employee->id)->where('leave_type_id', ($type ?? $this->vl)->id)->where('year', 2026)->value('used');
    }

    public function test_chief_can_recommend_for_own_division_recallable_leave(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);

        $this->assertTrue($this->recalls->canRecommend($this->chief, $leave));
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D2, self::D3], self::EXIGENCY);

        $this->assertSame('recommended', $recall->status);
        $this->assertSame([self::D2, self::D3], $recall->dates);
        $this->assertEquals(2, (float) $recall->days);
        $this->assertSame($this->chief->id, $recall->recommended_by);
        $this->assertSame('RC-2026-0001', $recall->recall_no);
        $this->assertSame('RC-2026-0002', $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY)->recall_no);
    }

    public function test_hr_and_other_division_chief_cannot_recommend(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        $hr = $this->withRole('HR Officer');
        $other = User::factory()->create();
        Division::create(['division_name' => 'Other', 'acronym' => 'OT', 'division_chief_id' => $other->id, 'status' => 'active']);

        foreach ([$hr, $other, $this->employee] as $who) {
            $this->assertFalse($this->recalls->canRecommend($who, $leave));
            try {
                $this->recalls->recommend($leave, $who, [self::D1], self::EXIGENCY);
                $this->fail('recommend must refuse');
            } catch (AuthorizationException) {
                $this->assertSame(0, LeaveRecall::count());
            }
        }
    }

    public function test_non_recallable_type_is_refused(): void
    {
        $sl = $this->type('SL', 15, recallable: false);
        $leave = $this->deducted([self::D1], type: $sl);

        $this->assertFalse($this->recalls->canRecommend($this->chief, $leave));
    }

    public function test_leave_that_is_not_approved_is_refused(): void
    {
        $leave = $this->deducted([self::D1]);
        LeaveApplication::whereKey($leave->id)->update(['status' => 'forwarded']);

        $this->assertFalse($this->recalls->canRecommend($this->chief, $leave->fresh()));
    }

    public function test_past_dates_are_rejected(): void
    {
        $leave = $this->deducted(['2026-12-16', self::D1]);

        $this->expectException(ValidationException::class);
        $this->recalls->recommend($leave, $this->chief, ['2026-12-16'], self::EXIGENCY);
    }

    public function test_leave_whose_dates_are_all_past_cannot_be_recommended(): void
    {
        $leave = $this->deducted(['2026-12-15', '2026-12-16']);

        $this->assertFalse($this->recalls->canRecommend($this->chief, $leave));
    }

    public function test_overlapping_open_recall_is_rejected(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $this->recalls->recommend($leave, $this->chief, [self::D1, self::D2], self::EXIGENCY);

        $this->expectException(ValidationException::class);
        $this->recalls->recommend($leave, $this->chief, [self::D2], self::EXIGENCY);
    }

    public function test_short_exigency_is_rejected(): void
    {
        $leave = $this->deducted([self::D1]);

        $this->expectException(ValidationException::class);
        $this->recalls->recommend($leave, $this->chief, [self::D1], 'urgent');
    }

    public function test_dates_not_on_the_leave_are_rejected(): void
    {
        $leave = $this->deducted([self::D1]);

        $this->expectException(ValidationException::class);
        $this->recalls->recommend($leave, $this->chief, [self::D3], self::EXIGENCY);
    }

    public function test_head_of_agency_leave_is_not_recallable(): void
    {
        $leave = $this->deducted([self::D1], $this->ocd);
        $admin = $this->withRole('Administrator');

        $this->assertFalse($this->recalls->canRecommend($admin, $leave));
        $this->assertFalse($this->recalls->canRecommend($this->chief, $leave));
    }

    public function test_approve_subset_restores_credits_and_keeps_rest(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $this->assertSame(3.0, $this->used());
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D2], self::EXIGENCY);

        $done = $this->recalls->approve($recall, $this->ocd, 'Approved for the audit.');

        $this->assertSame('approved', $done->status);
        $this->assertSame($this->ocd->id, $done->decided_by);
        $this->assertEquals(1, (float) $done->credits_restored);
        $leave->refresh();
        $this->assertSame('approved', $leave->status);
        $this->assertSame([self::D1, self::D3], $leave->leaveDates());
        $this->assertSame(2.0, $this->used());
    }

    public function test_approve_all_dates_cancels_whole_leave_and_restores_all_credits(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1, self::D2], self::EXIGENCY);

        $done = $this->recalls->approve($recall, $this->ocd, null);

        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertEquals(2, (float) $done->credits_restored);
        $this->assertSame(0.0, $this->used());
    }

    public function test_force_leave_credits_are_restored(): void
    {
        $fl = $this->type('FL', 5);
        $leave = $this->deducted([self::D1, self::D2], type: $fl);
        $this->assertSame(2.0, $this->used($fl));
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY);

        $this->recalls->approve($recall, $this->ocd, null);

        $this->assertSame(1.0, $this->used($fl));
    }

    public function test_approve_releases_dtr_and_revokes_substitution(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        foreach ([self::D1, self::D2] as $d) {
            DtrRecord::create(['user_id' => $this->employee->id, 'work_date' => $d, 'attendance_status' => 'on_leave', 'leave_application_id' => $leave->id]);
        }
        $sub = Substitution::create([
            'original_user_id' => $this->employee->id, 'substitute_user_id' => User::factory()->create()->id,
            'absentable_type' => LeaveApplication::class, 'absentable_id' => $leave->id,
            'start_date' => self::D2, 'end_date' => self::D2, 'status' => 'approved', 'nominated_by' => $this->employee->id,
        ]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D2], self::EXIGENCY);

        $this->recalls->approve($recall, $this->ocd, null);

        $this->assertNull(DtrRecord::where('work_date', self::D2)->value('leave_application_id'));
        $this->assertSame('on_leave', DtrRecord::where('work_date', self::D1)->value('attendance_status'));
        $this->assertSame('revoked', $sub->fresh()->status);
    }

    public function test_approve_clears_a_pending_employee_cancellation(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        LeaveApplication::whereKey($leave->id)->update(['cancellation_status' => 'pending', 'cancellation_requested_by' => $this->employee->id, 'cancellation_reason' => 'Changed my plans', 'cancellation_dates' => [self::D1]]);
        $recall = $this->recalls->recommend($leave->fresh(), $this->chief, [self::D2], self::EXIGENCY);

        $this->recalls->approve($recall, $this->ocd, null);

        $this->assertNull($leave->fresh()->cancellation_status);
    }

    public function test_approve_fails_when_employee_already_cancelled_those_dates(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D2], self::EXIGENCY);
        app(\App\Services\HR\LeavePartialCancellationService::class)->apply($leave->fresh(), [self::D2], $this->employee, 'Not needed anymore', null);

        try {
            $this->recalls->approve($recall, $this->ocd, null);
            $this->fail('approve must refuse');
        } catch (ValidationException) {
            $this->assertSame('recommended', $recall->fresh()->status);
        }
    }

    public function test_approve_fails_when_the_whole_leave_was_cancelled(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY);
        app(\App\Services\HR\LeaveCancellationService::class)->cancelWhole($leave->fresh(), $this->employee, 'Cancelled by me');

        $this->expectException(ValidationException::class);
        $this->recalls->approve($recall, $this->ocd, null);
    }

    public function test_approve_refuses_once_a_recalled_date_has_passed(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1, self::D2], self::EXIGENCY);

        Carbon::setTestNow('2026-12-22 08:00:00');   // D1 is now behind us: that day was taken

        try {
            $this->recalls->approve($recall, $this->ocd, null);
            $this->fail('approve must refuse');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('dates', $e->errors());
        }
        $this->assertSame('recommended', $recall->fresh()->status);
        $this->assertSame(3.0, $this->used());
    }

    public function test_approve_refuses_when_the_type_is_no_longer_recallable(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY);
        $this->vl->update(['recallable' => false]);

        $this->expectException(ValidationException::class);
        $this->recalls->approve($recall, $this->ocd, null);
    }

    public function test_a_decided_recall_cannot_be_withdrawn_or_rejected_from_a_stale_copy(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY);
        $stale = LeaveRecall::find($recall->id);   // loaded while still open

        $this->recalls->approve($recall, $this->ocd, null);

        foreach ([fn () => $this->recalls->withdraw($stale, $this->chief), fn () => $this->recalls->reject($stale, $this->ocd, 'Changed my mind later.')] as $try) {
            try {
                $try();
                $this->fail('must refuse a decided recall');
            } catch (ValidationException) {
            }
        }
        $this->assertSame('approved', $recall->fresh()->status);
    }

    public function test_only_the_campus_director_can_decide(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY);

        foreach ([$this->chief, $this->withRole('HR Officer'), $this->employee] as $who) {
            try {
                $this->recalls->approve($recall, $who, null);
                $this->fail('approve must refuse');
            } catch (AuthorizationException) {
                $this->assertSame('recommended', $recall->fresh()->status);
            }
        }
    }

    public function test_reject_and_withdraw_leave_the_leave_untouched(): void
    {
        $leave = $this->deducted([self::D1, self::D2, self::D3]);
        $a = $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY);
        $b = $this->recalls->recommend($leave, $this->chief, [self::D2], self::EXIGENCY);

        $this->recalls->reject($a, $this->ocd, 'The deliverable can wait for his return.');
        $this->recalls->withdraw($b, $this->chief);

        $this->assertSame('rejected', $a->fresh()->status);
        $this->assertSame('withdrawn', $b->fresh()->status);
        $this->assertSame([self::D1, self::D2, self::D3], $leave->fresh()->leaveDates());
        $this->assertSame(3.0, $this->used());
        // A rejected or withdrawn recall frees its dates for a new one.
        $this->recalls->recommend($leave, $this->chief, [self::D1, self::D2], self::EXIGENCY);
    }

    public function test_reject_needs_remarks_and_only_withdrawn_by_the_recommender(): void
    {
        $leave = $this->deducted([self::D1]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY);

        try {
            $this->recalls->reject($recall, $this->ocd, 'no');
            $this->fail('short remarks must be refused');
        } catch (ValidationException) {
        }
        $this->expectException(AuthorizationException::class);
        $this->recalls->withdraw($recall, $this->employee);
    }

    public function test_acknowledge_only_by_owner_after_approval(): void
    {
        $leave = $this->deducted([self::D1, self::D2]);
        $recall = $this->recalls->recommend($leave, $this->chief, [self::D1], self::EXIGENCY);

        try {
            $this->recalls->acknowledge($recall, $this->employee);   // not approved yet
            $this->fail('must refuse before approval');
        } catch (ValidationException) {
        }

        $this->recalls->approve($recall, $this->ocd, null);
        try {
            $this->recalls->acknowledge($recall->fresh(), $this->chief);
            $this->fail('must refuse a non-owner');
        } catch (AuthorizationException) {
        }

        $this->recalls->acknowledge($recall->fresh(), $this->employee);
        $this->assertNotNull($recall->fresh()->acknowledged_at);
    }
}

final class LeavePartialCancellationDays
{
    public static function of(array $dates): float
    {
        return \App\Services\HR\LeavePartialCancellationService::daysFor($dates);
    }
}
