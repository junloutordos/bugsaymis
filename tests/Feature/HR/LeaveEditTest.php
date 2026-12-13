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
        $this->hr = $this->userWith(['hr.leave.approve', 'hr.leave.view']);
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

        $this->certify($leave, ['action' => 'rejected'])->assertSessionHasErrors('revision');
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
}
