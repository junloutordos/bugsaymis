<?php

namespace Tests\Feature\HR;

use App\Mail\CancellationRequestedMail;
use App\Mail\GatePassCancellationRequestedMail;
use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\HR\CancellationRequestNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Leave / gate pass cancellation requests reach the Approvals Inbox, and everyone who can act on one
 * (Division Chief, HR, an Administrator when no chief can decide) is told about it.
 */
class CancellationInboxTest extends TestCase
{
    use RefreshDatabase;

    private Division $division;
    private User $chief;
    private User $employee;
    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chief = $this->makeUser(['email' => 'chief@crc.pshs.edu.ph']);
        $this->division = Division::create([
            'division_name' => 'Curriculum Implementation Division',
            'acronym' => 'CID',
            'division_chief_id' => $this->chief->id,
            'status' => 'active',
        ]);
        $this->chief->update(['division_id' => $this->division->id]);

        $this->employee = $this->makeUser([
            'division_id' => $this->division->id,
            'badge_id' => '7001',
            'email' => 'employee@crc.pshs.edu.ph',
        ]);

        $this->hr = $this->userWithPermissions(['hr.leave.cancel.force', 'hr.gatepass.cancel.force', 'hr.leave.approve', 'hr.employees.manage'], ['email' => 'hr@crc.pshs.edu.ph']);
    }

    // ── Inbox visibility ──────────────────────────────────────────────────────

    public function test_the_division_chief_sees_cancellation_requests_from_their_division_and_can_decline(): void
    {
        $leave = $this->leave('approved');
        $gate = $this->gatePass('OCD Approved');

        $tabs = collect((new ApprovalInboxService($this->chief))->getPendingItems())->keyBy('type');

        $this->assertSame([$leave->id], collect($tabs['leave_cancellations']['items'])->pluck('id')->all());
        $this->assertSame([$gate], collect($tabs['gate_pass_cancellations']['items'])->pluck('id')->all());
        $this->assertTrue($tabs['leave_cancellations']['items'][0]['can_decline']);
        $this->assertSame('Approve cancellation', $tabs['leave_cancellations']['items'][0]['approve_label']);
    }

    public function test_another_divisions_chief_does_not_see_them(): void
    {
        $this->leave('approved');
        $this->gatePass('OCD Approved');

        $otherChief = $this->makeUser();
        Division::create(['division_name' => 'Other Division', 'acronym' => 'OTH', 'division_chief_id' => $otherChief->id, 'status' => 'active']);

        $tabs = collect((new ApprovalInboxService($otherChief))->getPendingItems())->pluck('type');

        $this->assertFalse($tabs->contains('leave_cancellations'));
        $this->assertFalse($tabs->contains('gate_pass_cancellations'));
    }

    public function test_hr_sees_every_request_but_can_only_cancel_now(): void
    {
        $this->leave('approved');
        $this->gatePass('OCD Approved');

        $tabs = collect((new ApprovalInboxService($this->hr))->getPendingItems())->keyBy('type');

        $this->assertSame('Cancel now', $tabs['leave_cancellations']['items'][0]['approve_label']);
        $this->assertFalse($tabs['leave_cancellations']['items'][0]['can_decline']);
        $this->assertFalse($tabs['gate_pass_cancellations']['items'][0]['can_decline']);
    }

    public function test_a_chiefs_own_request_is_not_in_their_own_inbox(): void
    {
        LeaveApplication::create([
            'user_id' => $this->chief->id,
            'leave_type_id' => $this->leaveType()->id,
            'date_from' => now()->addDays(3)->toDateString(),
            'date_to' => now()->addDays(3)->toDateString(),
            'dates' => [now()->addDays(3)->toDateString()],
            'days_applied' => 1,
            'status' => 'approved',
            'cancellation_status' => 'pending',
            'cancellation_requested_by' => $this->chief->id,
            'cancellation_requested_at' => now(),
        ]);

        $types = collect((new ApprovalInboxService($this->chief))->getPendingItems())->pluck('type');

        $this->assertFalse($types->contains('leave_cancellations'));
    }

    public function test_a_still_pending_leave_with_a_cancellation_request_is_flagged_in_its_normal_row(): void
    {
        $this->leave('pending');

        $tabs = collect((new ApprovalInboxService($this->hr))->getPendingItems())->keyBy('type');
        $row = collect($tabs['leave_applications']['items'])->first();

        $this->assertTrue($row['cancellation_requested']);
    }

    public function test_the_inbox_page_opens_for_a_chief_who_holds_no_other_approver_role(): void
    {
        $this->leave('approved');

        $this->actingAs($this->chief)->get(route('approvals.inbox'))->assertOk();
    }

    // ── Deciding from the inbox ───────────────────────────────────────────────

    public function test_the_chief_approves_a_leave_cancellation_from_the_inbox(): void
    {
        $leave = $this->leave('pending');

        $this->actingAs($this->chief)
            ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['remarks' => 'Approved after review'])
            ->assertRedirect();

        $leave->refresh();
        $this->assertSame('cancelled', $leave->status);
        $this->assertSame('approved', $leave->cancellation_status);
        $this->assertSame($this->chief->id, $leave->cancellation_decided_by);
    }

    public function test_the_chief_declines_a_gate_pass_cancellation_with_a_reason(): void
    {
        $id = $this->gatePass('OCD Approved');

        $this->actingAs($this->chief)
            ->post(route('approvals.decline', ['type' => 'gate_pass_cancellations', 'id' => $id]), ['reason' => 'Already used today'])
            ->assertRedirect();

        $row = DB::table('gatepass')->find($id);
        $this->assertSame('rejected', $row->cancellation_status);
        $this->assertSame('OCD Approved', $row->status);
        $this->assertSame('Already used today', $row->cancellation_decision_remarks);
    }

    public function test_approving_without_remarks_is_rejected(): void
    {
        $leave = $this->leave('approved');

        $this->actingAs($this->chief)
            ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['remarks' => 'too short'])
            ->assertSessionHasErrors('remarks');

        $this->assertSame('pending', $leave->fresh()->cancellation_status);
    }

    public function test_hr_cancel_now_stores_the_remarks_as_the_decision_remark(): void
    {
        $leave = $this->leave('approved');

        $this->actingAs($this->hr)
            ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['remarks' => 'Duplicate of another filing'])
            ->assertRedirect();

        $leave->refresh();
        $this->assertSame('cancelled', $leave->status);
        $this->assertSame('Duplicate of another filing', $leave->cancellation_decision_remarks);
    }

    public function test_declining_without_a_reason_is_rejected(): void
    {
        $leave = $this->leave('approved');

        $this->actingAs($this->chief)
            ->post(route('approvals.decline', ['type' => 'leave_cancellations', 'id' => $leave->id]))
            ->assertSessionHasErrors('reason');

        $this->assertSame('pending', $leave->fresh()->cancellation_status);
    }

    public function test_hr_cancels_a_leave_now_but_cannot_decline_it(): void
    {
        $leave = $this->leave('approved');

        $this->actingAs($this->hr)
            ->post(route('approvals.decline', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['reason' => 'Not allowed here'])
            ->assertForbidden();
        $this->assertSame('pending', $leave->fresh()->cancellation_status);

        $this->actingAs($this->hr)
            ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['remarks' => 'Approved after review'])
            ->assertRedirect();

        $this->assertSame('cancelled', $leave->fresh()->status);
    }

    public function test_hr_cancels_a_gate_pass_now(): void
    {
        $id = $this->gatePass('Pending');

        $this->actingAs($this->hr)
            ->post(route('approvals.approve', ['type' => 'gate_pass_cancellations', 'id' => $id]), ['remarks' => 'Approved after review'])
            ->assertRedirect();

        $this->assertSame('Cancelled', DB::table('gatepass')->find($id)->status);
    }

    public function test_someone_without_authority_cannot_decide(): void
    {
        $leave = $this->leave('approved');
        $bystander = $this->makeUser();

        $this->actingAs($bystander)
            ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['remarks' => 'Approved after review'])
            ->assertForbidden();

        $this->assertSame('pending', $leave->fresh()->cancellation_status);
    }

    public function test_an_already_decided_request_returns_409(): void
    {
        $leave = $this->leave('approved');
        $leave->update(['cancellation_status' => 'approved']);

        $this->actingAs($this->chief)
            ->post(route('approvals.approve', ['type' => 'leave_cancellations', 'id' => $leave->id]), ['remarks' => 'Approved after review'])
            ->assertStatus(409);
    }

    public function test_cancellations_cannot_be_bulk_approved(): void
    {
        $leave = $this->leave('approved');

        $this->actingAs($this->chief)
            ->postJson(route('approvals.bulk-approve'), ['type' => 'leave_cancellations', 'ids' => [$leave->id]])
            ->assertStatus(422);

        $this->assertSame('pending', $leave->fresh()->cancellation_status);
    }

    // ── Who gets told ─────────────────────────────────────────────────────────

    public function test_recipients_are_the_chief_and_hr_but_not_admins_when_a_chief_can_decide(): void
    {
        $admin = $this->userWithRole('Administrator');

        $recipients = app(CancellationRequestNotifier::class)->recipients($this->employee, 'hr.leave.cancel.force');

        $this->assertEqualsCanonicalizing([$this->chief->id, $this->hr->id], $recipients->pluck('user.id')->all());
        $this->assertNotContains($admin->id, $recipients->pluck('user.id')->all());
        $this->assertSame('chief', $recipients->firstWhere('user.id', $this->chief->id)['role']);
        $this->assertSame('hr', $recipients->firstWhere('user.id', $this->hr->id)['role']);
    }

    public function test_administrators_are_told_when_the_requester_is_their_own_chief(): void
    {
        $admin = $this->userWithRole('Administrator');

        $recipients = app(CancellationRequestNotifier::class)->recipients($this->chief, 'hr.leave.cancel.force');

        $this->assertEqualsCanonicalizing([$this->hr->id, $admin->id], $recipients->pluck('user.id')->all());
        $this->assertSame('admin', $recipients->firstWhere('user.id', $admin->id)['role']);
    }

    public function test_administrators_are_told_when_the_division_has_no_chief(): void
    {
        $admin = $this->userWithRole('Administrator');
        $this->division->update(['division_chief_id' => null]);

        $recipients = app(CancellationRequestNotifier::class)->recipients($this->employee, 'hr.leave.cancel.force');

        $this->assertContains($admin->id, $recipients->pluck('user.id')->all());
    }

    public function test_requesting_a_leave_cancellation_emails_the_chief_and_hr(): void
    {
        Mail::fake();
        $leave = $this->leave('pending', requested: false);

        $this->actingAs($this->employee)
            ->post(route('hr.leave.cancel.request', $leave), ['reason' => 'Plans have changed'])
            ->assertRedirect();

        Mail::assertSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('chief@crc.pshs.edu.ph') && $m->audience === 'chief' && $m->reason === 'Plans have changed');
        Mail::assertSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('hr@crc.pshs.edu.ph') && $m->audience === 'hr');
        Mail::assertNotSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('employee@crc.pshs.edu.ph'));
    }

    public function test_requesting_a_gate_pass_cancellation_keeps_the_chiefs_signed_links_and_adds_hr(): void
    {
        Mail::fake();
        $id = $this->gatePass('OCD Approved', requested: false);

        // Employees reach the gate pass screens through hr.gatepass.view.
        $role = Role::create(['name' => 'Gate Pass Viewer '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hr.gatepass.view'], ['module' => 'HR', 'description' => 'hr.gatepass.view']));
        $this->employee->roles()->attach($role);

        $this->actingAs($this->employee)
            ->postJson(route('gatepass.cancel.request', $id), ['reason' => 'Trip was cancelled'])
            ->assertOk();

        Mail::assertSent(GatePassCancellationRequestedMail::class, fn ($m) => $m->hasTo('chief@crc.pshs.edu.ph'));
        Mail::assertSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('hr@crc.pshs.edu.ph') && $m->label === 'Gate Pass');
        Mail::assertNotSent(CancellationRequestedMail::class, fn ($m) => $m->hasTo('chief@crc.pshs.edu.ph'));
    }

    // ── Fixtures ──────────────────────────────────────────────────────────────

    /** The app only lets @crc.pshs.edu.ph accounts through, so every test user needs one. */
    private function makeUser(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['email' => 'user-'.uniqid().'@crc.pshs.edu.ph']);
    }

    private function leaveType(): LeaveType
    {
        return LeaveType::firstOrCreate(['code' => 'VL'], [
            'name' => 'Vacation Leave',
            'days_per_year' => 15,
            'is_creditable' => true,
            'is_deductible' => true,
            'requires_approval' => false,
            'with_pay' => true,
            'applicable_employment_types' => ['permanent'],
            'is_active' => true,
        ]);
    }

    private function leave(string $status, bool $requested = true): LeaveApplication
    {
        $date = now()->addDays(5)->toDateString();

        return LeaveApplication::create([
            'user_id' => $this->employee->id,
            'leave_type_id' => $this->leaveType()->id,
            'date_from' => $date,
            'date_to' => $date,
            'dates' => [$date],
            'days_applied' => 1,
            'status' => $status,
            'cancellation_status' => $requested ? 'pending' : null,
            'cancellation_requested_by' => $requested ? $this->employee->id : null,
            'cancellation_requested_at' => $requested ? now() : null,
            'cancellation_reason' => $requested ? 'Plans changed' : null,
        ]);
    }

    private function gatePass(string $status, bool $requested = true): int
    {
        return DB::table('gatepass')->insertGetId([
            'controlno' => 'GP-TEST-'.uniqid(),
            'badgeNumber' => 7001,
            'gatepass_type' => 'Official Business',
            'gatepass_timeout' => '08:00',
            'gatepass_timein' => '17:00',
            'gatepass_date' => now()->addDay()->toDateString(),
            'destination' => 'DepEd Caraga',
            'purpose' => 'Submit report',
            'date_time_approved' => '',
            'actual_timeout' => '',
            'actual_timein' => '',
            'time_consumed' => '',
            'status' => $status,
            'cancellation_status' => $requested ? 'pending' : null,
            'cancellation_requested_by' => $requested ? $this->employee->id : null,
            'cancellation_requested_at' => $requested ? now() : null,
            'cancellation_reason' => $requested ? 'Trip cancelled' : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function userWithRole(string $roleName): User
    {
        $user = $this->makeUser(['email' => strtolower($roleName).'-'.uniqid().'@crc.pshs.edu.ph']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $roleName])->id);

        return $user;
    }

    private function userWithPermissions(array $permissionNames, array $attributes = []): User
    {
        $role = Role::create(['name' => 'Cancellation Test '.uniqid()]);

        foreach ($permissionNames as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name]);
            $role->permissions()->attach($permission);
        }

        $user = $this->makeUser($attributes);
        $user->roles()->attach($role);

        return $user;
    }
}
