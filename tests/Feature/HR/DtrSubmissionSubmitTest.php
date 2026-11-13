<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\DtrSubmission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DtrSubmissionSubmitTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function withPermission(User $u, string $perm): User
    {
        $p = Permission::firstOrCreate(['name' => $perm], ['module' => 'DTR', 'description' => $perm]);
        $role = Role::create(['name' => 'R_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function employee(string $category): User
    {
        return $this->withPermission(
            User::factory()->create(['emp_category' => $category, 'status' => 'active']),
            'dtr.view_own',
        );
    }

    private function record(User $u, string $date, array $over = []): DtrRecord
    {
        return DtrRecord::create($over + [
            'user_id' => $u->id, 'work_date' => $date, 'hours_worked' => 8, 'attendance_status' => 'present',
        ]);
    }

    public function test_plantilla_submits_month_with_no_penned_entries(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $u = $this->employee('Plantilla Non-Teaching');
        $a = $this->record($u, '2026-11-02');
        $b = $this->record($u, '2026-11-03');

        $this->actingAs($u)->post(route('hr.my-dtr.submit-penned'))->assertRedirect()->assertSessionHas('success');

        $s = DtrSubmission::where('user_id', $u->id)->firstOrFail();
        $this->assertSame('submitted', $s->status);
        $this->assertSame('2026-11-01', $s->date_from->toDateString());
        $this->assertSame('2026-11-30', $s->date_to->toDateString());
        $this->assertSame(0, $s->late_days);
        $this->assertSame(2, $s->totals['present']);
        $this->assertNotNull($a->fresh()->penned_submitted_at);
        $this->assertSame($u->id, (int) $b->fresh()->penned_submitted_by);
    }

    public function test_cos_cross_month_range_stamps_both_months_and_skips_payroll_locked(): void
    {
        Carbon::setTestNow('2026-12-06 09:00:00');
        $u = $this->employee('COS Teaching');
        DtrSubmission::create(['user_id' => $u->id, 'group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-15', 'status' => 'approved']);
        $nov = $this->record($u, '2026-11-20');
        $dec = $this->record($u, '2026-12-01');
        $payroll = $this->record($u, '2026-11-25', ['is_locked' => true]);

        $this->actingAs($u)->post(route('hr.my-dtr.submit-penned'), ['date_from' => '2026-11-16', 'date_to' => '2026-12-05'])
            ->assertSessionHas('success');

        $this->assertNotNull($nov->fresh()->penned_submitted_at);
        $this->assertNotNull($dec->fresh()->penned_submitted_at);
        $this->assertNull($payroll->fresh()->penned_submitted_at);
    }

    public function test_late_submission_records_late_days(): void
    {
        Carbon::setTestNow('2026-12-08 09:00:00'); // due 2026-12-05
        $u = $this->employee('Plantilla Teaching');

        $this->actingAs($u)->post(route('hr.my-dtr.submit-penned'))->assertSessionHas('success');

        $this->assertSame(3, DtrSubmission::where('user_id', $u->id)->value('late_days'));
    }

    public function test_gapped_or_future_range_is_rejected_with_message(): void
    {
        Carbon::setTestNow('2026-12-06 09:00:00');
        $u = $this->employee('COS Non Teaching');

        $this->actingAs($u)->post(route('hr.my-dtr.submit-penned'), ['date_from' => '2026-11-03', 'date_to' => '2026-11-14'])
            ->assertSessionHas('error');
        $this->actingAs($u)->post(route('hr.my-dtr.submit-penned'), ['date_from' => '2026-11-01', 'date_to' => '2026-12-20'])
            ->assertSessionHas('error');

        $this->assertSame(0, DtrSubmission::where('user_id', $u->id)->count());
    }

    public function test_locked_period_blocks_submit_and_employee_penned_edit(): void
    {
        Carbon::setTestNow('2026-12-12 09:00:00');
        $u = $this->employee('Plantilla Non-Teaching');
        $rec = $this->record($u, '2026-11-10');
        DtrSubmission::create(['user_id' => $u->id, 'group' => 'plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30',
            'status' => 'open', 'locked_at' => now(), 'lock_source' => 'auto']);

        $this->actingAs($u)->post(route('hr.my-dtr.submit-penned'))->assertSessionHas('error');
        $this->assertSame('open', DtrSubmission::where('user_id', $u->id)->value('status'));

        $this->actingAs($u)->patch(route('hr.my-dtr.penned', $rec->id), ['penned_time_in_am' => '08:00', 'penned_remarks' => 'forgot'])
            ->assertSessionHas('error');
        $this->assertNull($rec->fresh()->penned_time_in_am);
    }

    public function test_hr_can_still_edit_penned_on_a_locked_period(): void
    {
        Carbon::setTestNow('2026-12-12 09:00:00');
        $u = $this->employee('Plantilla Non-Teaching');
        $rec = $this->record($u, '2026-11-10');
        DtrSubmission::create(['user_id' => $u->id, 'group' => 'plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30',
            'status' => 'open', 'locked_at' => now(), 'lock_source' => 'manual']);
        $hr = $this->withPermission(User::factory()->create(), 'hr.dtr.manage');

        $this->actingAs($hr)->patch(route('hr.dtr.penned', $rec->id), ['penned_time_in_am' => '08:00', 'penned_remarks' => 'HR fix'])
            ->assertSessionHas('success');
        $this->assertSame('08:00:00', $rec->fresh()->penned_time_in_am);
    }

    public function test_my_dtr_exposes_submission_state_and_locked_ranges(): void
    {
        Carbon::setTestNow('2026-12-12 09:00:00');
        $u = $this->employee('COS Non Teaching');
        DtrSubmission::create(['user_id' => $u->id, 'group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-15',
            'status' => 'open', 'locked_at' => now(), 'lock_source' => 'manual']);

        $this->actingAs($u)->get(route('hr.my-dtr.index', ['month' => '2026-12']))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('HR/DTR/My')
                ->where('submission.state', 'locked')
                ->where('submission.can_submit', false)
                ->where('lockedRanges.0.from', '2026-11-01'));

        $other = $this->withPermission(User::factory()->create(['emp_category' => null, 'status' => 'active']), 'dtr.view_own');
        $this->actingAs($other)->get(route('hr.my-dtr.index', ['month' => '2026-12']))
            ->assertOk()->assertInertia(fn ($p) => $p->where('submission', null));
    }

    public function test_my_dtr_exposes_printed_dtr_state_and_when_it_can_be_filed(): void
    {
        Carbon::setTestNow('2026-12-02 09:00:00');
        $u = $this->employee('COS Non Teaching');
        $open = fn () => $this->actingAs($u)->get(route('hr.my-dtr.index', ['month' => '2026-12']));

        $open()->assertInertia(fn ($p) => $p->where('submission.printed', null));

        $sub = DtrSubmission::create(['user_id' => $u->id, 'group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'status' => 'submitted']);
        $open()->assertInertia(fn ($p) => $p
            ->where('submission.printed.stage', 'not_filed')
            ->where('submission.printed.can_file', true)
            ->where('submission.printed.submission_id', $sub->id));

        $type = \App\Models\DocumentType::create(['name' => 'T', 'code' => 'TT', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']);
        $doc = \App\Models\Document::create(['tracking_no' => 'DOC-9', 'document_type_id' => $type->id, 'subject' => 's', 'priority' => 'Normal', 'urgency' => 'Normal',
            'origin_type' => 'internal', 'created_by' => $u->id, 'overall_status' => 'In-Transit']);
        $sub->update(['document_id' => $doc->id]);
        $open()->assertInertia(fn ($p) => $p->where('submission.printed.can_file', false)->where('submission.printed.tracking_no', 'DOC-9'));

        $doc->update(['overall_status' => 'Rejected']);
        $open()->assertInertia(fn ($p) => $p->where('submission.printed.stage', 'rejected')->where('submission.printed.can_file', true));
    }
}
