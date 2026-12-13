<?php

namespace Tests\Feature\HR;

use App\Mail\CancellationRequestedMail;
use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The Campus Director (role OCD) decides cancellation requests only where the document went through him:
 * leave that is forwarded to him or approved, and gate passes that reached him (Division Approved / OCD Approved).
 * A regular gate pass ends at the Division Chief (status Approved), so its cancellation is not his.
 */
class OcdCancellationDecisionTest extends TestCase
{
    use RefreshDatabase;

    private User $chief;
    private User $employee;
    private User $ocd;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chief = $this->makeUser(['email' => 'chief@crc.pshs.edu.ph']);
        $division = Division::create(['division_name' => 'Curriculum Implementation Division', 'acronym' => 'CID', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->chief->update(['division_id' => $division->id]);
        $this->employee = $this->makeUser(['division_id' => $division->id, 'badge_id' => '7001', 'email' => 'employee@crc.pshs.edu.ph']);

        $this->ocd = $this->makeUser(['email' => 'ocd@crc.pshs.edu.ph', 'badge_id' => '9001']);
        $this->ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD'])->id);
    }

    private function tabs(User $user)
    {
        return collect((new ApprovalInboxService($user))->getPendingItems())->keyBy('type');
    }

    // ── Leave: which statuses ─────────────────────────────────────────────────

    public function test_the_ocd_sees_leave_cancellations_only_for_forwarded_and_approved_leave(): void
    {
        $forwarded = $this->leave('forwarded');
        $approved = $this->leave('approved');
        $this->leave('pending');
        $this->leave('hr_verified');
        $this->leave('auh_verified');

        $items = collect($this->tabs($this->ocd)['leave_cancellations']['items']);

        $this->assertEqualsCanonicalizing([$forwarded->id, $approved->id], $items->pluck('id')->all());
        $this->assertTrue($items->every(fn ($i) => $i['can_decline'] && $i['approve_label'] === 'Approve cancellation'));
    }

    public function test_the_ocd_has_no_leave_tab_when_nothing_has_reached_him(): void
    {
        $this->leave('pending');

        $this->assertFalse($this->tabs($this->ocd)->has('leave_cancellations'));
    }

    public function test_the_ocd_approves_and_declines_leave_cancellations_in_his_scope(): void
    {
        $forwarded = $this->leave('forwarded');
        $approved = $this->leave('approved');

        $this->actingAs($this->ocd)
            ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $forwarded->id]), ['remarks' => 'Approved after review'])
            ->assertRedirect();
        $this->assertSame('cancelled', $forwarded->fresh()->status);
        $this->assertSame($this->ocd->id, $forwarded->fresh()->cancellation_decided_by);

        $this->actingAs($this->ocd)
            ->post(route('approvals.decline', ['type' => 'leave_cancellations', 'id' => $approved->id]), ['reason' => 'Needed on that day'])
            ->assertRedirect();
        $this->assertSame('rejected', $approved->fresh()->cancellation_status);
        $this->assertSame('approved', $approved->fresh()->status);
    }

    public function test_the_ocd_approves_a_partial_leave_cancellation_through_the_leave_page(): void
    {
        // Two weekdays: a weekend date carries no leave day, so dropping the only weekday cancels the whole leave.
        $d1 = now()->addWeek()->startOfWeek()->toDateString();
        $d2 = now()->addWeek()->startOfWeek()->addDay()->toDateString();
        $leave = $this->leave('approved', ['dates' => [$d1, $d2], 'date_to' => $d2, 'days_applied' => 2, 'cancellation_dates' => [$d1]]);

        $this->actingAs($this->ocd)
            ->post(route('hr.leave.cancel.decide', $leave), ['action' => 'approve', 'remarks' => 'Approved after review'])
            ->assertRedirect();

        $this->assertSame('approved', $leave->fresh()->status, 'the rest of the leave stays');
        $this->assertSame([$d2], $leave->fresh()->leaveDates());
    }

    public function test_the_ocd_cannot_decide_leave_that_has_not_reached_him(): void
    {
        foreach (['pending', 'hr_verified', 'auh_verified'] as $status) {
            $leave = $this->leave($status);

            $this->actingAs($this->ocd)
                ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['remarks' => 'Approved after review'])
                ->assertForbidden();
            $this->actingAs($this->ocd)
                ->post(route('hr.leave.cancel.decide', $leave), ['action' => 'approve', 'remarks' => 'Approved after review'])
                ->assertForbidden();

            $this->assertSame('pending', $leave->fresh()->cancellation_status, $status);
        }
    }

    public function test_the_ocd_cannot_decide_his_own_leave_cancellation(): void
    {
        $own = $this->leave('approved', [], $this->ocd);

        $this->assertFalse($this->tabs($this->ocd)->has('leave_cancellations'));
        $this->actingAs($this->ocd)
            ->post(route('hr.leave.cancel.decide', $own), ['action' => 'approve', 'remarks' => 'Approved after review'])
            ->assertForbidden();
        $this->assertSame('pending', $own->fresh()->cancellation_status);
    }

    // ── Gate pass: which statuses ─────────────────────────────────────────────

    public function test_the_ocd_sees_gate_pass_cancellations_only_for_passes_that_went_through_him(): void
    {
        $waiting = $this->gatePass('Division Approved');
        $approved = $this->gatePass('OCD Approved');
        $this->gatePass('Approved');          // regular flow: the Division Chief's approval is final
        $this->gatePass('Pending');
        $this->gatePass('Unit Head Pending');

        $items = collect($this->tabs($this->ocd)['gate_pass_cancellations']['items']);

        $this->assertEqualsCanonicalizing([$waiting, $approved], $items->pluck('id')->all());
        $this->assertTrue($items->every(fn ($i) => $i['can_decline']));
    }

    public function test_the_ocd_approves_and_declines_gate_pass_cancellations_in_his_scope(): void
    {
        $waiting = $this->gatePass('Division Approved');
        $approved = $this->gatePass('OCD Approved');

        $this->actingAs($this->ocd)
            ->post(route('approvals.approve', ['type' => 'gate_pass_cancellations', 'id' => $waiting]), ['remarks' => 'Approved after review'])
            ->assertRedirect();
        $this->assertSame('Cancelled', DB::table('gatepass')->find($waiting)->status);

        $this->actingAs($this->ocd)
            ->post(route('approvals.decline', ['type' => 'gate_pass_cancellations', 'id' => $approved]), ['reason' => 'Already used today'])
            ->assertRedirect();
        $this->assertSame('rejected', DB::table('gatepass')->find($approved)->cancellation_status);
        $this->assertSame('OCD Approved', DB::table('gatepass')->find($approved)->status);
    }

    public function test_the_ocd_cannot_decide_a_regular_gate_pass_or_his_own(): void
    {
        foreach (['Approved', 'Pending', 'Unit Head Pending'] as $status) {
            $id = $this->gatePass($status);

            $this->actingAs($this->ocd)
                ->post(route('approvals.approve', ['type' => 'gate_pass_cancellations', 'id' => $id]), ['remarks' => 'Approved after review'])
                ->assertForbidden();
            $this->assertSame('pending', DB::table('gatepass')->find($id)->cancellation_status, $status);
        }

        $own = $this->gatePass('OCD Approved', badge: '9001');
        $this->assertFalse($this->tabs($this->ocd)->has('gate_pass_cancellations') && collect($this->tabs($this->ocd)['gate_pass_cancellations']['items'])->pluck('id')->contains($own));
        $this->actingAs($this->ocd)
            ->postJson(route('gatepass.cancel.decide', $own), ['action' => 'approve', 'remarks' => 'Approved after review'])
            ->assertForbidden();
    }

    // ── The Division Chief, HR and others are unchanged ───────────────────────

    public function test_someone_without_the_ocd_role_gains_nothing(): void
    {
        $leave = $this->leave('forwarded');
        $other = $this->makeUser();

        $this->assertFalse($this->tabs($other)->has('leave_cancellations'));
        $this->actingAs($other)
            ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['remarks' => 'Approved after review'])
            ->assertForbidden();
    }

    public function test_the_division_chief_still_decides_everything_in_their_division(): void
    {
        $pending = $this->leave('pending');
        $regularGate = $this->gatePass('Approved');

        $this->assertTrue(collect($this->tabs($this->chief)['leave_cancellations']['items'])->pluck('id')->contains($pending->id));
        $this->assertTrue(collect($this->tabs($this->chief)['gate_pass_cancellations']['items'])->pluck('id')->contains($regularGate));
    }

    // ── Email ─────────────────────────────────────────────────────────────────

    public function test_the_ocd_is_emailed_when_a_forwarded_or_approved_leave_cancellation_is_requested(): void
    {
        Mail::fake();
        $leave = $this->leave('forwarded', requested: false);

        $this->actingAs($this->employee)
            ->post(route('hr.leave.cancel.request', $leave), ['reason' => 'Plans have changed'])
            ->assertRedirect();

        Mail::assertSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('ocd@crc.pshs.edu.ph') && $m->audience === 'ocd' && $m->label === 'Leave Application');
        Mail::assertSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('chief@crc.pshs.edu.ph') && $m->audience === 'chief');
    }

    public function test_the_ocd_is_not_emailed_for_leave_that_has_not_reached_him(): void
    {
        Mail::fake();
        $leave = $this->leave('hr_verified', requested: false);

        $this->actingAs($this->employee)
            ->post(route('hr.leave.cancel.request', $leave), ['reason' => 'Plans have changed'])
            ->assertRedirect();

        Mail::assertNotSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('ocd@crc.pshs.edu.ph'));
    }

    public function test_the_ocd_is_emailed_for_gate_passes_that_went_through_him_but_not_regular_ones(): void
    {
        Mail::fake();
        $role = Role::create(['name' => 'Gate Pass Viewer '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hr.gatepass.view'], ['module' => 'HR', 'description' => 'hr.gatepass.view']));
        $this->employee->roles()->attach($role);

        $reached = $this->gatePass('Division Approved', requested: false);
        $regular = $this->gatePass('Approved', requested: false);

        $this->actingAs($this->employee)->postJson(route('gatepass.cancel.request', $reached), ['reason' => 'Trip was cancelled'])->assertOk();
        Mail::assertSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('ocd@crc.pshs.edu.ph') && $m->audience === 'ocd' && $m->label === 'Gate Pass');

        Mail::fake();
        $this->actingAs($this->employee)->postJson(route('gatepass.cancel.request', $regular), ['reason' => 'Trip was cancelled'])->assertOk();
        Mail::assertNotSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('ocd@crc.pshs.edu.ph'));
    }

    // ── Fixtures ──────────────────────────────────────────────────────────────

    private function makeUser(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['email' => 'user-'.uniqid().'@crc.pshs.edu.ph']);
    }

    private function leave(string $status, array $overrides = [], ?User $owner = null, bool $requested = true): LeaveApplication
    {
        $owner ??= $this->employee;
        $type = LeaveType::firstOrCreate(['code' => 'VL'], [
            'name' => 'Vacation Leave', 'days_per_year' => 15, 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => false, 'with_pay' => true, 'applicable_employment_types' => ['permanent'], 'is_active' => true,
        ]);
        $date = now()->addDays(5)->toDateString();

        return LeaveApplication::create($overrides + [
            'user_id' => $owner->id, 'leave_type_id' => $type->id, 'date_from' => $date, 'date_to' => $date, 'dates' => [$date],
            'days_applied' => 1, 'status' => $status,
            'cancellation_status' => $requested ? 'pending' : null,
            'cancellation_requested_by' => $requested ? $owner->id : null,
            'cancellation_requested_at' => $requested ? now() : null,
            'cancellation_reason' => $requested ? 'Plans changed' : null,
        ]);
    }

    private function gatePass(string $status, bool $requested = true, string $badge = '7001'): int
    {
        return DB::table('gatepass')->insertGetId([
            'controlno' => 'GP-TEST-'.uniqid(), 'badgeNumber' => $badge, 'gatepass_type' => 'Official Business',
            'gatepass_timeout' => '08:00', 'gatepass_timein' => '17:00', 'gatepass_date' => now()->addDay()->toDateString(),
            'destination' => 'DepEd Caraga', 'purpose' => 'Submit report', 'date_time_approved' => '', 'actual_timeout' => '',
            'actual_timein' => '', 'time_consumed' => '', 'status' => $status,
            'cancellation_status' => $requested ? 'pending' : null,
            'cancellation_requested_by' => $requested ? $this->employee->id : null,
            'cancellation_requested_at' => $requested ? now() : null,
            'cancellation_reason' => $requested ? 'Trip cancelled' : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
