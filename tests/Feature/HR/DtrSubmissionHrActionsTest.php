<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\DtrSubmission;
use App\Models\HR\DtrSubmissionSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DtrSubmissionHrActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-06 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hr(): User
    {
        $p = Permission::firstOrCreate(['name' => 'hr.dtr.manage'], ['module' => 'DTR', 'description' => 'Manage DTR']);
        $role = Role::create(['name' => 'HR_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $u = User::factory()->create();
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function emp(string $cat = 'COS Non Teaching'): User
    {
        return User::factory()->create(['emp_category' => $cat, 'status' => 'active']);
    }

    private function sub(User $u, string $from, string $to, string $status = 'submitted', array $over = []): DtrSubmission
    {
        return DtrSubmission::create($over + [
            'user_id' => $u->id, 'group' => str_starts_with($u->emp_category, 'COS') ? 'non_plantilla' : 'plantilla',
            'date_from' => $from, 'date_to' => $to, 'status' => $status, 'submitted_at' => $status === 'submitted' ? now() : null,
        ]);
    }

    private function rec(User $u, string $date, array $over = []): DtrRecord
    {
        return DtrRecord::create($over + ['user_id' => $u->id, 'work_date' => $date, 'hours_worked' => 8, 'attendance_status' => 'present']);
    }

    public function test_approve_sets_status_and_stamps_submitted_records(): void
    {
        $u = $this->emp();
        $s = $this->sub($u, '2026-11-01', '2026-11-15');
        $r = $this->rec($u, '2026-11-05', ['penned_submitted_at' => now(), 'penned_submitted_by' => $u->id]);
        $hr = $this->hr();

        $this->actingAs($hr)->post(route('hr.dtr-submissions.approve', $s->id))->assertRedirect();

        $this->assertSame('approved', $s->fresh()->status);
        $this->assertSame($hr->id, (int) $s->fresh()->reviewed_by);
        $this->assertNotNull($r->fresh()->penned_reviewed_at);
    }

    public function test_unlock_submitted_period_returns_it_and_clears_stamps_but_needs_reason(): void
    {
        $u = $this->emp();
        $s = $this->sub($u, '2026-11-01', '2026-11-15', 'approved', ['locked_at' => now(), 'lock_source' => 'manual']);
        $ok = $this->rec($u, '2026-11-05', ['penned_submitted_at' => now(), 'penned_reviewed_at' => now()]);
        $payroll = $this->rec($u, '2026-11-06', ['penned_submitted_at' => now(), 'is_locked' => true]);
        $hr = $this->hr();

        $this->actingAs($hr)->post(route('hr.dtr-submissions.unlock', $s->id), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertNotNull($s->fresh()->locked_at);

        $this->actingAs($hr)->post(route('hr.dtr-submissions.unlock', $s->id), ['reason' => 'Missed a leave filing'])->assertRedirect();

        $s = $s->fresh();
        $this->assertSame('returned', $s->status);
        $this->assertNull($s->locked_at);
        $this->assertSame($hr->id, (int) $s->unlocked_by);
        $this->assertSame('Missed a leave filing', $s->unlock_reason);
        $this->assertNull($ok->fresh()->penned_submitted_at);
        $this->assertNull($ok->fresh()->penned_reviewed_at);
        $this->assertNotNull($payroll->fresh()->penned_submitted_at, 'payroll-locked record must not be changed');
    }

    public function test_lock_creates_placeholder_for_unsubmitted_period(): void
    {
        $u = $this->emp();
        $hr = $this->hr();

        $this->actingAs($hr)->post(route('hr.dtr-submissions.lock'), [
            'user_id' => $u->id, 'date_from' => '2026-11-01', 'date_to' => '2026-11-15', 'reason' => 'Late filer',
        ])->assertRedirect();

        $s = DtrSubmission::where('user_id', $u->id)->firstOrFail();
        $this->assertSame('open', $s->status);
        $this->assertNotNull($s->locked_at);
        $this->assertSame('manual', $s->lock_source);
        $this->assertSame($hr->id, (int) $s->locked_by);
    }

    public function test_bulk_lock_skips_submitted_and_dry_run_changes_nothing(): void
    {
        $a = $this->emp();
        $b = $this->emp();
        $c = $this->emp();
        $this->emp('Plantilla Teaching'); // other group, untouched
        $this->sub($c, '2026-11-01', '2026-11-15', 'submitted');
        $hr = $this->hr();
        $payload = ['group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-15'];

        $this->actingAs($hr)->postJson(route('hr.dtr-submissions.bulk-lock'), $payload + ['dry_run' => true])
            ->assertOk()->assertJson(['count' => 2]);
        $this->assertSame(1, DtrSubmission::count());

        $this->actingAs($hr)->post(route('hr.dtr-submissions.bulk-lock'), $payload)->assertRedirect();
        $this->assertSame(2, DtrSubmission::whereNotNull('locked_at')->count());
        $this->assertTrue(DtrSubmission::where('user_id', $a->id)->whereNotNull('locked_at')->exists());
        $this->assertTrue(DtrSubmission::where('user_id', $b->id)->whereNotNull('locked_at')->exists());
    }

    public function test_bulk_unlock_needs_reason_and_unlocks_group(): void
    {
        $a = $this->emp();
        $this->sub($a, '2026-11-01', '2026-11-15', 'open', ['locked_at' => now(), 'lock_source' => 'auto']);
        $hr = $this->hr();
        $payload = ['group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-15'];

        $this->actingAs($hr)->post(route('hr.dtr-submissions.bulk-unlock'), $payload)->assertSessionHasErrors('reason');
        $this->actingAs($hr)->postJson(route('hr.dtr-submissions.bulk-unlock'), $payload + ['dry_run' => true, 'reason' => 'x'])
            ->assertJson(['count' => 1]);
        $this->actingAs($hr)->post(route('hr.dtr-submissions.bulk-unlock'), $payload + ['reason' => 'Extension granted'])->assertRedirect();

        $this->assertNull(DtrSubmission::first()->locked_at);
    }

    public function test_adjust_range_restamps_records_and_blocks_approved(): void
    {
        $u = $this->emp();
        $s = $this->sub($u, '2026-11-01', '2026-11-14');
        $old = $this->rec($u, '2026-11-14', ['penned_submitted_at' => now()]);
        $new = $this->rec($u, '2026-11-15');
        $hr = $this->hr();

        $this->actingAs($hr)->patch(route('hr.dtr-submissions.adjust', $s->id), ['date_from' => '2026-11-01', 'date_to' => '2026-11-13'])
            ->assertRedirect();
        $this->assertSame('2026-11-13', $s->fresh()->date_to->toDateString());
        $this->assertNull($old->fresh()->penned_submitted_at);

        $s->update(['status' => 'approved']);
        $this->actingAs($hr)->patch(route('hr.dtr-submissions.adjust', $s->id), ['date_from' => '2026-11-01', 'date_to' => '2026-11-15'])
            ->assertSessionHas('error');
        $this->assertSame('2026-11-13', $s->fresh()->date_to->toDateString());
    }

    public function test_settings_update_validates_and_saves(): void
    {
        $hr = $this->hr();

        $this->actingAs($hr)->put(route('hr.dtr-submissions.settings', 'non_plantilla'), [
            'due_days_after_period_end' => 3, 'expected_cycle_days' => 16, 'auto_lock_working_days' => 7, 'required_from' => '2026-11-01',
        ])->assertRedirect();
        $this->assertSame(16, (int) DtrSubmissionSetting::forGroup('non_plantilla')->expected_cycle_days);

        $this->actingAs($hr)->put(route('hr.dtr-submissions.settings', 'plantilla'), ['due_days_after_period_end' => -1])
            ->assertSessionHasErrors('due_days_after_period_end');
    }

    public function test_non_hr_gets_403_on_every_action(): void
    {
        $u = $this->emp();
        $s = $this->sub($u, '2026-11-01', '2026-11-15');

        $this->actingAs($u)->post(route('hr.dtr-submissions.approve', $s->id))->assertForbidden();
        $this->actingAs($u)->post(route('hr.dtr-submissions.unlock', $s->id), ['reason' => 'abcdef'])->assertForbidden();
        $this->actingAs($u)->post(route('hr.dtr-submissions.lock'), ['user_id' => $u->id, 'date_from' => '2026-11-01', 'date_to' => '2026-11-15'])->assertForbidden();
        $this->actingAs($u)->post(route('hr.dtr-submissions.bulk-lock'), ['group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-15'])->assertForbidden();
        $this->actingAs($u)->patch(route('hr.dtr-submissions.adjust', $s->id), ['date_from' => '2026-11-01', 'date_to' => '2026-11-10'])->assertForbidden();
        $this->actingAs($u)->put(route('hr.dtr-submissions.settings', 'plantilla'), ['due_days_after_period_end' => 4])->assertForbidden();
    }

    public function test_legacy_approve_and_unlock_delegate_to_submissions(): void
    {
        $u = $this->emp();
        $s = $this->sub($u, '2026-11-01', '2026-11-15');
        $this->rec($u, '2026-11-05', ['penned_submitted_at' => now()]);
        $hr = $this->hr();

        $this->actingAs($hr)->post(route('hr.dtr.approve-penned', $u->id), ['month' => '2026-11'])->assertRedirect();
        $this->assertSame('approved', $s->fresh()->status);

        $this->actingAs($hr)->post(route('hr.dtr.unlock-penned', $u->id), ['month' => '2026-11'])->assertRedirect();
        $this->assertSame('returned', $s->fresh()->status);
    }
}
