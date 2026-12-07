<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\HR\StudyLeavePeriod;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\DTRService;
use App\Services\HR\StudyLeaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StudyLeaveTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string $permission, array $attrs = []): User
    {
        $p = Permission::firstOrCreate(['name' => $permission], ['module' => 'HR', 'description' => $permission]);
        $role = Role::create(['name' => 'R_'.uniqid()]);
        $role->permissions()->attach($p->id);
        $u = User::factory()->create($attrs + ['status' => 'active']);
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function hr(): User
    {
        return $this->userWith('hr.employees.manage');
    }

    private function employee(): User
    {
        $u = $this->userWith('dtr.view_own', ['emp_category' => 'Plantilla Teaching']);
        $day = ['time_in' => '07:30', 'time_out' => '16:30', 'lunch_start' => '12:00', 'lunch_end' => '13:00'];
        EmployeeSchedule::create([
            'user_id' => $u->id, 'name' => 'Regular', 'work_days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'daily_schedules' => array_fill_keys(['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], $day),
            'status' => 'approved', 'effective_date' => '2026-01-01',
        ]);

        return $u;
    }

    private function period(User $u, string $type, ?string $from, ?string $to, string $basis = 'manual'): StudyLeavePeriod
    {
        return StudyLeavePeriod::create([
            'user_id' => $u->id, 'type' => $type, 'basis' => $basis, 'date_from' => $from, 'date_to' => $to,
            'reference' => 'OO-12', 'approving_authority' => 'Director', 'approved_on' => '2026-10-01',
        ]);
    }

    private function manualPayload(array $over = []): array
    {
        return $over + [
            'type' => 'full', 'basis' => 'manual', 'date_from' => '2026-11-02', 'date_to' => '2026-11-06',
            'reference' => 'OO-12 s.2026', 'approving_authority' => 'Director', 'approved_on' => '2026-10-01',
        ];
    }

    // ── DTR plotting ─────────────────────────────────────────────────────────

    public function test_full_time_period_plots_study_leave_on_working_days_only_inside_the_dates(): void
    {
        $u = $this->employee();
        $this->period($u, 'full', '2026-11-03', '2026-11-05'); // Tue-Thu

        app(DTRService::class)->generate($u->id, '2026-11-02', '2026-11-06');

        $status = DtrRecord::where('user_id', $u->id)->orderBy('work_date')->pluck('attendance_status', 'work_date')
            ->mapWithKeys(fn ($v, $k) => [substr((string) $k, 0, 10) => $v])->all();
        $this->assertSame('absent', $status['2026-11-02']);
        $this->assertSame('on_study_leave', $status['2026-11-03']);
        $this->assertSame('on_study_leave', $status['2026-11-05']);
        $this->assertSame('absent', $status['2026-11-06']);
    }

    public function test_legacy_period_without_dates_plots_nothing(): void
    {
        $u = $this->employee();
        $this->period($u, 'full', null, null, 'legacy');

        app(DTRService::class)->generate($u->id, '2026-11-03', '2026-11-04');

        $this->assertSame(0, DtrRecord::where('user_id', $u->id)->where('attendance_status', 'on_study_leave')->count());
    }

    public function test_partial_day_needs_the_employees_tag_to_be_excused(): void
    {
        $u = $this->employee();
        $this->period($u, 'partial', '2026-11-02', '2026-11-06');
        $svc = app(DTRService::class);

        $svc->generate($u->id, '2026-11-03', '2026-11-03');
        $this->assertSame('absent', DtrRecord::where('user_id', $u->id)->first()->attendance_status);

        DtrRecord::where('user_id', $u->id)->update(['is_study_partial' => true]);
        $svc->generate($u->id, '2026-11-03', '2026-11-03');
        $this->assertSame('on_study_leave', DtrRecord::where('user_id', $u->id)->first()->attendance_status);
    }

    public function test_partial_tag_zeroes_late_and_undertime_but_untagged_day_keeps_them(): void
    {
        $u = $this->employee();
        $this->period($u, 'partial', '2026-11-02', '2026-11-06');
        $rec = DtrRecord::create([
            'user_id' => $u->id, 'work_date' => '2026-11-03', 'attendance_status' => 'present', 'hours_worked' => 0,
            'time_in_am' => '09:30:00', 'time_out_pm' => '15:00:00',
        ]);
        $svc = app(DTRService::class);

        $svc->recompute($rec->fresh());
        $this->assertGreaterThan(0, (float) $rec->fresh()->late_minutes);
        $this->assertGreaterThan(0, (float) $rec->fresh()->undertime_minutes);

        $rec->update(['is_study_partial' => true]);
        $svc->recompute($rec->fresh());
        $rec->refresh();
        $this->assertSame(0.0, (float) $rec->late_minutes);
        $this->assertSame(0.0, (float) $rec->undertime_minutes);
        $this->assertSame('present', $rec->attendance_status);
    }

    // ── Employee penned entry ────────────────────────────────────────────────

    public function test_employee_tagged_partial_can_flag_a_penned_day(): void
    {
        $u = $this->employee();
        $this->period($u, 'partial', '2026-11-02', '2026-11-06');
        $rec = DtrRecord::create(['user_id' => $u->id, 'work_date' => '2026-11-03', 'attendance_status' => 'absent', 'hours_worked' => 0]);

        $this->actingAs($u)->patch(route('hr.my-dtr.penned', $rec->id), [
            'is_study_partial' => true, 'penned_remarks' => 'Thesis class',
        ])->assertSessionHas('success');

        $rec->refresh();
        $this->assertTrue($rec->is_study_partial);
        $this->assertSame('on_study_leave', $rec->attendance_status);
    }

    public function test_employee_not_tagged_partial_cannot_flag_a_day(): void
    {
        $u = $this->employee();
        $rec = DtrRecord::create(['user_id' => $u->id, 'work_date' => '2026-11-03', 'attendance_status' => 'absent', 'hours_worked' => 0]);

        $this->actingAs($u)->patch(route('hr.my-dtr.penned', $rec->id), [
            'is_study_partial' => true, 'penned_remarks' => 'Class',
        ])->assertSessionHas('error');

        $this->assertFalse($rec->fresh()->is_study_partial);
    }

    public function test_partial_flag_needs_remarks_and_excludes_official_travel(): void
    {
        $u = $this->employee();
        $this->period($u, 'partial', '2026-11-02', '2026-11-06');
        $rec = DtrRecord::create(['user_id' => $u->id, 'work_date' => '2026-11-03', 'attendance_status' => 'absent', 'hours_worked' => 0]);

        $this->actingAs($u)->patch(route('hr.my-dtr.penned', $rec->id), ['is_study_partial' => true])
            ->assertSessionHas('error');
        $this->actingAs($u)->patch(route('hr.my-dtr.penned', $rec->id), [
            'is_study_partial' => true, 'is_travel' => true, 'penned_remarks' => 'x',
        ])->assertSessionHas('error');

        $this->assertFalse($rec->fresh()->is_study_partial);
    }

    // ── Tagging (HR) ─────────────────────────────────────────────────────────

    public function test_list_of_employees_exposes_each_employees_study_leave_periods(): void
    {
        $emp = $this->employee();
        $this->period($emp, 'partial', '2026-11-02', '2026-11-06');
        $this->period($this->employee(), 'full', null, null, 'legacy');

        $this->actingAs($this->hr())->get(route('hr.employees.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('users', fn ($users) => collect($users)->firstWhere('id', $emp->id)['study_leave'][0]['type'] === 'partial'
                    && collect($users)->contains(fn ($u) => ($u['study_leave'][0]['needs_details'] ?? false) === true)));
    }

    public function test_faculty_list_can_no_longer_set_the_old_study_leave_flag(): void
    {
        $fl = $this->userWith('faculty_loading.manage');
        $target = $this->employee();

        $this->actingAs($fl)->put(route('faculty-loading.faculty-list.update', $target->id), [
            'name' => $target->name, 'on_study_leave' => true,
        ]);

        $this->assertFalse((bool) $target->fresh()->on_study_leave);
    }

    public function test_tagging_requires_the_hr_dtr_manage_permission(): void
    {
        $target = $this->employee();
        $plain = $this->userWith('faculty_loading.manage');

        $this->actingAs($plain)->post(route('hr.employees.study-leave.store', $target->id), $this->manualPayload())
            ->assertForbidden();
        $this->assertSame(0, StudyLeavePeriod::count());
    }

    public function test_manual_tag_records_the_period_replots_the_dtr_and_syncs_the_flag(): void
    {
        $target = $this->employee();
        DtrRecord::create(['user_id' => $target->id, 'work_date' => '2026-11-03', 'attendance_status' => 'absent', 'hours_worked' => 0]);

        $this->actingAs($this->hr())->post(route('hr.employees.study-leave.store', $target->id), $this->manualPayload())
            ->assertSessionHasNoErrors();

        $this->assertSame(1, StudyLeavePeriod::where('user_id', $target->id)->count());
        $this->assertSame('on_study_leave', DtrRecord::where('user_id', $target->id)->whereDate('work_date', '2026-11-03')->value('attendance_status'));
        // The window ended before today, so the exclusion flag is not on.
        $this->assertFalse((bool) $target->fresh()->on_study_leave);
    }

    public function test_manual_basis_requires_reference_authority_and_approval_date(): void
    {
        $target = $this->employee();

        $this->actingAs($this->hr())->post(route('hr.employees.study-leave.store', $target->id), $this->manualPayload(['reference' => '']))
            ->assertSessionHasErrors('reference');
        $this->assertSame(0, StudyLeavePeriod::count());
    }

    public function test_dates_are_required_for_partial_too(): void
    {
        $target = $this->employee();

        $this->actingAs($this->hr())->post(route('hr.employees.study-leave.store', $target->id), ['type' => 'partial', 'basis' => 'manual'])
            ->assertSessionHasErrors(['date_from', 'date_to']);
    }

    public function test_system_basis_must_link_an_approved_study_leave_application_of_that_employee(): void
    {
        $target = $this->employee();
        $study = LeaveType::create(['code' => 'STUDY', 'name' => 'Study Leave', 'is_active' => true, 'sort_order' => 1]);
        $vl    = LeaveType::create(['code' => 'VL', 'name' => 'Vacation', 'is_active' => true, 'sort_order' => 2]);
        $mk = fn (LeaveType $t, string $status) => LeaveApplication::create([
            'user_id' => $target->id, 'leave_type_id' => $t->id, 'date_from' => '2026-11-02', 'date_to' => '2026-11-13',
            'days_applied' => 10, 'days_deducted' => 0, 'is_without_pay' => false, 'status' => $status,
        ]);
        $hr = $this->hr();
        $url = route('hr.employees.study-leave.store', $target->id);

        $this->actingAs($hr)->post($url, ['type' => 'full', 'basis' => 'system', 'leave_application_id' => $mk($vl, 'approved')->id])
            ->assertSessionHasErrors('leave_application_id');
        $this->actingAs($hr)->post($url, ['type' => 'full', 'basis' => 'system', 'leave_application_id' => $mk($study, 'pending')->id])
            ->assertSessionHasErrors('leave_application_id');

        $ok = $mk($study, 'approved');
        $this->actingAs($hr)->post($url, ['type' => 'full', 'basis' => 'system', 'leave_application_id' => $ok->id])
            ->assertSessionHasNoErrors();
        $p = StudyLeavePeriod::first();
        $this->assertSame('2026-11-02', $p->date_from->toDateString());
        $this->assertSame('2026-11-13', $p->date_to->toDateString());
    }

    public function test_overlapping_periods_are_refused(): void
    {
        $target = $this->employee();
        $this->period($target, 'full', '2026-11-02', '2026-11-13');

        $this->actingAs($this->hr())->post(route('hr.employees.study-leave.store', $target->id), $this->manualPayload(['date_from' => '2026-11-10', 'date_to' => '2026-11-20']))
            ->assertSessionHasErrors('date_from');
    }

    public function test_optional_scan_is_stored_in_s3_and_streamed_back(): void
    {
        Storage::fake('s3');
        $target = $this->employee();
        $uri = 'data:application/pdf;base64,'.base64_encode('%PDF-1.4 order');

        $this->actingAs($this->hr())->post(route('hr.employees.study-leave.store', $target->id), $this->manualPayload([
            'document_base64' => $uri, 'document_name' => 'order.pdf',
        ]))->assertSessionHasNoErrors();

        $p = StudyLeavePeriod::first();
        Storage::disk('s3')->assertExists($p->document_path);
        $this->actingAs($this->hr())->get(route('hr.employees.study-leave.document', $p->id))->assertOk();
    }

    public function test_scan_is_checked_by_its_bytes_not_its_declared_type(): void
    {
        Storage::fake('s3');
        $target = $this->employee();

        $this->actingAs($this->hr())->post(route('hr.employees.study-leave.store', $target->id), $this->manualPayload([
            'document_base64' => 'data:application/pdf;base64,'.base64_encode('<html><script>alert(1)</script></html>'),
        ]))->assertSessionHasErrors('document_base64');
        $this->assertSame(0, StudyLeavePeriod::count());
    }

    public function test_scan_is_served_as_a_download_with_nosniff(): void
    {
        Storage::fake('s3');
        $target = $this->employee();
        $this->actingAs($this->hr())->post(route('hr.employees.study-leave.store', $target->id), $this->manualPayload([
            'document_base64' => 'data:application/pdf;base64,'.base64_encode('%PDF-1.4 order'), 'document_name' => 'order.pdf',
        ]));

        $res = $this->actingAs($this->hr())->get(route('hr.employees.study-leave.document', StudyLeavePeriod::first()->id));

        $res->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', (string) $res->headers->get('Content-Disposition'));
    }

    public function test_scan_must_be_pdf_or_image(): void
    {
        Storage::fake('s3');
        $target = $this->employee();

        $this->actingAs($this->hr())->post(route('hr.employees.study-leave.store', $target->id), $this->manualPayload([
            'document_base64' => 'data:text/html;base64,'.base64_encode('<b>x</b>'),
        ]))->assertSessionHasErrors('document_base64');
        $this->assertSame(0, StudyLeavePeriod::count());
    }

    // ── on_study_leave flag (Faculty Loading + hazard exclusions) ─────────────

    public function test_flag_is_on_for_full_time_in_force_or_legacy_but_never_for_partial(): void
    {
        $svc = app(StudyLeaveService::class);
        $today = now()->toDateString();
        $full = User::factory()->create(); $partial = User::factory()->create();
        $future = User::factory()->create(); $legacy = User::factory()->create();
        $this->period($full, 'full', now()->subDay()->toDateString(), now()->addDay()->toDateString());
        $this->period($partial, 'partial', now()->subDay()->toDateString(), now()->addDay()->toDateString());
        $this->period($future, 'full', now()->addDays(5)->toDateString(), now()->addDays(9)->toDateString());
        $this->period($legacy, 'full', null, null, 'legacy');

        $svc->syncAllFlags();

        $this->assertTrue((bool) $full->fresh()->on_study_leave);
        $this->assertFalse((bool) $partial->fresh()->on_study_leave);
        $this->assertFalse((bool) $future->fresh()->on_study_leave);
        $this->assertTrue((bool) $legacy->fresh()->on_study_leave);
    }

    public function test_removing_the_period_clears_the_plotted_day(): void
    {
        $target = $this->employee();
        $p = $this->period($target, 'full', '2026-11-03', '2026-11-03');
        app(DTRService::class)->generate($target->id, '2026-11-03', '2026-11-03');
        $this->assertSame('on_study_leave', DtrRecord::where('user_id', $target->id)->value('attendance_status'));

        $this->actingAs($this->hr())->delete(route('hr.employees.study-leave.destroy', $p->id));

        $this->assertSame('absent', DtrRecord::where('user_id', $target->id)->value('attendance_status'));
    }
}
