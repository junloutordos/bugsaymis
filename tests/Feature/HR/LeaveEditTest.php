<?php

namespace Tests\Feature\HR;

use App\Models\DigitalSignature;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** An employee may edit their own leave until HR certifies it; approvers sign only the version they saw. */
class LeaveEditTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;
    use RefreshDatabase;

    private const STALE = 'This application was edited, please review it again.';

    private User $employee;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Asia/Manila'));

        $this->employee = $this->userWith(['hr.leave.file', 'hr.leave.view']);
        $this->hr = $this->userWith(['hr.leave.approve', 'hr.leave.view', 'hr.employees.manage']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        if ($permissions) {
            $role = Role::create(['name' => 'Leave Edit '.uniqid()]);
            foreach ($permissions as $name) {
                $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name]));
            }
            $user->roles()->attach($role);
        }

        return $user;
    }

    private function type(string $code, array $over = []): LeaveType
    {
        return LeaveType::create(array_merge([
            'code' => $code, 'name' => $code.' Leave', 'is_creditable' => false, 'is_deductible' => false,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
            'min_days_notice' => 0, 'max_days_after' => 30, 'allows_late_filing' => true,
        ], $over));
    }

    private function leave(array $over = []): LeaveApplication
    {
        $dates = $over['dates'] ?? ['2026-12-21'];

        return LeaveApplication::create(array_merge([
            'user_id' => $this->employee->id,
            'leave_type_id' => $over['leave_type_id'] ?? $this->type('T'.substr(uniqid(), -6))->id,
            'date_from' => $dates[0],
            'date_to' => $dates[count($dates) - 1],
            'dates' => $dates,
            'days_applied' => count($dates),
            'reason' => 'Family matter that needs my attention',
            'status' => 'pending',
        ], $over))->refresh();
    }

    private function certify(LeaveApplication $leave, array $over = [])
    {
        return $this->actingAs($this->hr)->post(route('hr.leave.approve', $leave), array_merge([
            'stage' => 'hr_officer', 'action' => 'certified', 'remarks' => '',
        ], $over));
    }

    // ── Task 1: who may edit, and the stale-version guard ────────────────────

    public function test_editability(): void
    {
        $leave = $this->leave();

        $this->assertTrue($leave->isEditableBy($this->employee));
        $this->assertFalse($leave->isEditableBy($this->hr));

        foreach (['hr_verified', 'forwarded', 'approved', 'rejected', 'cancelled'] as $status) {
            $leave->status = $status;
            $this->assertFalse($leave->isEditableBy($this->employee), $status);
        }

        $leave->status = 'pending';
        $leave->cancellation_status = 'pending';
        $this->assertFalse($leave->isEditableBy($this->employee));
    }

    public function test_certifying_an_outdated_version_is_refused(): void
    {
        $leave = $this->leave(['revision' => 1]);

        $this->certify($leave)->assertSessionHasErrors(['revision' => self::STALE]);
        $this->certify($leave, ['seen_revision' => 0])->assertSessionHasErrors('revision');
        $this->assertSame('pending', $leave->fresh()->status);
        $this->assertSame(0, DigitalSignature::count());

        $this->certify($leave, ['seen_revision' => 1])->assertSessionHasNoErrors();
        $this->assertSame('hr_verified', $leave->fresh()->status);
    }

    public function test_rejecting_an_outdated_version_is_refused(): void
    {
        $leave = $this->leave(['revision' => 1]);

        $this->certify($leave, ['action' => 'rejected', 'remarks' => 'Not enough detail provided'])->assertSessionHasErrors('revision');
        $this->assertSame('pending', $leave->fresh()->status);
    }

    public function test_auh_recommender_can_open_the_supporting_document(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('hr/leave_documents/1/a.pdf', '%PDF-1.4 test');
        $auh = $this->userWith(['hr.leave.view']);
        $leave = $this->leave(['auh_id' => $auh->id, 'supporting_document' => 'hr/leave_documents/1/a.pdf']);

        $this->actingAs($auh)->get(route('hr.leave.document', $leave))->assertOk();
    }

    // ── Task 2: edit and update ──────────────────────────────────────────────

    private function payload(LeaveApplication $leave, array $over = []): array
    {
        return array_merge([
            'leave_type_id' => $leave->leave_type_id,
            'dates' => $leave->leaveDates(),
            'reason' => $leave->reason,
            'seen_revision' => $leave->revision,
        ], $over);
    }

    private function edit(LeaveApplication $leave, array $over = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->employee)->put(route('hr.leave.update', $leave), $this->payload($leave, $over));
    }

    private function pdf(): string
    {
        return 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    }

    public function test_owner_updates_type_dates_reason(): void
    {
        $leave = $this->leave(['filed_at' => '2026-12-01 08:00:00']);
        $vl = $this->type('VL');

        $this->edit($leave, ['leave_type_id' => $vl->id, 'dates' => ['2026-12-23', '2026-12-22'], 'reason' => 'Moved the trip by a day'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('hr.leave.show', $leave));

        $fresh = $leave->fresh();
        $this->assertSame($vl->id, $fresh->leave_type_id);
        $this->assertSame(['2026-12-22', '2026-12-23'], $fresh->leaveDates());
        $this->assertSame('2026-12-22', $fresh->date_from->toDateString());
        $this->assertSame('2026-12-23', $fresh->date_to->toDateString());
        $this->assertSame(2.0, (float) $fresh->days_applied);
        $this->assertSame('Moved the trip by a day', $fresh->reason);
        $this->assertSame(1, $fresh->revision);
        $this->assertNotNull($fresh->edited_at);
        $this->assertSame($leave->control_no, $fresh->control_no);
        $this->assertEquals($leave->filed_at, $fresh->filed_at);

        $signature = DigitalSignature::sole();
        $this->assertSame('submission', $signature->metadata['stage']);
        $this->assertSame(1, $signature->metadata['revision']);
    }

    public function test_the_edit_form_is_prefilled(): void
    {
        $leave = $this->leave(['supporting_document' => 'hr/leave_documents/1/a.pdf']);

        $this->actingAs($this->employee)->get(route('hr.leave.edit', $leave))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('HR/Leave/Create')
                ->where('application.id', $leave->id)
                ->where('application.revision', 0)
                ->where('application.leave_type_code', $leave->leaveType->code)
                ->where('application.dates', ['2026-12-21'])
                ->where('application.has_document', true));
        $this->actingAs($this->employee)->get(route('hr.leave.show', $leave))
            ->assertInertia(fn ($page) => $page->where('canEdit', true));
        $this->actingAs($this->hr)->get(route('hr.leave.show', $leave))
            ->assertInertia(fn ($page) => $page->where('canEdit', false));
    }

    public function test_only_owner_with_permission_can_edit(): void
    {
        $leave = $this->leave();
        $other = $this->userWith(['hr.leave.file', 'hr.leave.approve']);

        $this->actingAs($other)->get(route('hr.leave.edit', $leave))->assertForbidden();
        $this->edit($leave, [], $other)->assertForbidden();

        $noPermission = $this->leave(['user_id' => $this->hr->id]);
        $this->actingAs($this->hr)->get(route('hr.leave.edit', $noPermission))->assertForbidden();
        $this->edit($noPermission, [], $this->hr)->assertForbidden();
    }

    public function test_cannot_edit_once_certified_or_cancellation_pending(): void
    {
        foreach ([['status' => 'hr_verified', 'hr_officer_id' => $this->hr->id], ['cancellation_status' => 'pending']] as $state) {
            $leave = $this->leave($state);

            $this->actingAs($this->employee)->get(route('hr.leave.edit', $leave))->assertStatus(409);
            $this->edit($leave, ['reason' => 'A different reason entirely'])->assertStatus(409);
            $this->assertSame('Family matter that needs my attention', $leave->fresh()->reason);
        }
    }

    public function test_changed_dates_are_checked_as_of_today(): void
    {
        $vl = $this->type('VL', ['min_days_notice' => 5, 'max_days_after' => 3]);
        $leave = $this->leave(['leave_type_id' => $vl->id]);

        $this->edit($leave, ['dates' => ['2026-12-12']])->assertSessionHasErrors('late_filing_ack');
        $this->edit($leave, ['dates' => ['2026-12-01']])->assertSessionHasErrors('dates');
        $this->assertSame(0, $leave->fresh()->revision);

        $this->edit($leave, ['dates' => ['2026-12-12'], 'late_filing_ack' => true, 'reason_codes' => ['personal_crisis']])->assertSessionHasNoErrors();
        $this->assertSame('short_notice', $leave->fresh()->filing_flag);
        $this->assertTrue($leave->fresh()->emergency_declared);
    }

    public function test_unchanged_dates_keep_the_flag_after_the_window_closes(): void
    {
        $sl = $this->type('SL');
        $leave = $this->leave(['leave_type_id' => $sl->id, 'dates' => ['2026-12-07'], 'filing_flag' => 'late', 'emergency_declared' => true]);
        Carbon::setTestNow(Carbon::parse('2027-02-10 09:00', 'Asia/Manila'));

        $this->edit($leave, ['reason_codes' => ['physical_health'], 'leave_details' => 'out_patient', 'leave_details_specify' => 'Influenza'])
            ->assertSessionHasNoErrors();

        $fresh = $leave->fresh();
        $this->assertSame(['physical_health'], $fresh->reason_codes);
        $this->assertSame('late', $fresh->filing_flag);
        $this->assertTrue($fresh->emergency_declared);
    }

    public function test_type_change_recounts_days(): void
    {
        $ml = $this->type('ML', ['counts_calendar_days' => true]);
        $leave = $this->leave(['leave_type_id' => $ml->id, 'dates' => ['2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21']]);

        $this->edit($leave, ['leave_type_id' => $this->type('VL')->id])->assertSessionHasNoErrors();

        $this->assertSame(2.0, (float) $leave->fresh()->days_applied);
    }

    public function test_stale_edit_is_refused(): void
    {
        $leave = $this->leave(['revision' => 1]);

        $this->edit($leave, ['seen_revision' => 0, 'reason' => 'From an old browser tab'])
            ->assertSessionHasErrors(['revision' => self::STALE]);
        $this->assertSame('Family matter that needs my attention', $leave->fresh()->reason);
    }

    public function test_wrong_pin_changes_nothing(): void
    {
        Storage::fake('s3');
        $this->employee->update(['signature_pin' => bcrypt('123456')]);
        $leave = $this->leave();

        $this->edit($leave, ['pin' => '999999', 'reason' => 'A different reason entirely', 'supporting_document_base64' => $this->pdf()])
            ->assertSessionHasErrors('pin');

        $this->assertSame(0, $leave->fresh()->revision);
        $this->assertSame('Family matter that needs my attention', $leave->fresh()->reason);
        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_document_keep_replace_remove(): void
    {
        Storage::fake('s3');
        $old = 'hr/leave_documents/1/a.pdf';
        Storage::disk('s3')->put($old, '%PDF-1.4 old');
        $leave = $this->leave(['supporting_document' => $old]);

        $this->edit($leave)->assertSessionHasNoErrors();
        $this->assertSame($old, $leave->fresh()->supporting_document);

        $this->edit($leave->fresh(), ['supporting_document_base64' => $this->pdf()])->assertSessionHasNoErrors();
        $new = $leave->fresh()->supporting_document;
        $this->assertNotSame($old, $new);
        Storage::disk('s3')->assertExists($new);

        $this->edit($leave->fresh(), ['remove_document' => true])->assertSessionHasNoErrors();
        $this->assertNull($leave->fresh()->supporting_document);
        Storage::disk('s3')->assertExists($old);
        Storage::disk('s3')->assertExists($new);
    }

    public function test_head_of_agency_can_edit_until_hr_certifies(): void
    {
        $this->employee->roles()->attach(Role::firstOrCreate(['name' => 'OCD']));
        $leave = $this->leave();

        $this->edit($leave, ['reason' => 'Updated before certification'])->assertSessionHasNoErrors();
        $this->certify($leave, ['seen_revision' => 1])->assertSessionHasNoErrors();

        $this->assertSame('approved', $leave->fresh()->status);
        $this->edit($leave->fresh())->assertStatus(409);
    }

    // ── Task 3: Approvals Inbox ──────────────────────────────────────────────

    private function inboxItem(LeaveApplication $leave): array
    {
        $tabs = (new \App\Services\ApprovalInboxService($this->hr))->getPendingItems();

        return collect(collect($tabs)->firstWhere('type', 'leave_applications')['items'])->firstWhere('id', $leave->id);
    }

    public function test_inbox_item_shows_revision_and_edited_date(): void
    {
        $plain = $this->leave();
        $edited = $this->leave(['revision' => 2, 'edited_at' => '2026-12-09 15:30:00']);
        $labels = fn (array $item) => collect($item['sections'][0]['fields'])->pluck('value', 'label');

        $this->assertSame(0, $this->inboxItem($plain)['revision']);
        $this->assertArrayNotHasKey('Edited', $labels($this->inboxItem($plain))->all());
        $this->assertSame(2, $this->inboxItem($edited)['revision']);
        $this->assertSame('Dec 09, 2026 03:30 PM', $labels($this->inboxItem($edited))['Edited']);
        $this->assertStringContainsString('Dec 09, 2026', json_encode($this->inboxItem($edited)['details']));
    }

    public function test_inbox_approve_and_decline_refuse_an_outdated_version(): void
    {
        $leave = $this->leave(['revision' => 1]);
        $target = ['type' => 'leave_applications', 'id' => $leave->id];

        $this->actingAs($this->hr)->post(route('approvals.approve', $target))->assertSessionHasErrors('revision');
        $this->actingAs($this->hr)->post(route('approvals.decline', $target), ['reason' => 'Not enough detail'])
            ->assertSessionHasErrors('revision');
        $this->assertSame('pending', $leave->fresh()->status);

        $this->actingAs($this->hr)->post(route('approvals.approve', $target), ['seen_revision' => 1])->assertSessionHasNoErrors();
        $this->assertSame('hr_verified', $leave->fresh()->status);
    }

    public function test_bulk_approve_skips_only_the_edited_item(): void
    {
        $plain = $this->leave();
        $edited = $this->leave(['revision' => 2]);

        $response = $this->actingAs($this->hr)->postJson(route('approvals.bulk-approve'), [
            'type' => 'leave_applications', 'ids' => [$plain->id, $edited->id], 'revisions' => [$edited->id => 1],
        ])->assertOk();

        $this->assertSame([$plain->id], $response->json('approved'));
        $this->assertSame([['id' => $edited->id, 'reason' => self::STALE, 'stale' => true]], $response->json('skipped'));

        $this->actingAs($this->hr)->postJson(route('approvals.bulk-approve'), [
            'type' => 'leave_applications', 'ids' => [$edited->id], 'revisions' => [$edited->id => 2],
        ])->assertOk()->assertJsonPath('approved', [$edited->id]);
    }
}
