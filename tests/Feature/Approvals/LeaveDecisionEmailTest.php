<?php

namespace Tests\Feature\Approvals;

use App\Mail\ApprovalDecisionMail;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\ApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class LeaveDecisionEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function leave(string $status, ?User $applicant = null): LeaveApplication
    {
        $type = LeaveType::first() ?? LeaveType::create(['name' => 'Vacation Leave', 'code' => 'VL']);

        return LeaveApplication::create(['user_id' => ($applicant ?? User::factory()->create())->id, 'leave_type_id' => $type->id,
            'date_from' => '2026-12-03', 'date_to' => '2026-12-03', 'days_applied' => 1, 'status' => $status]);
    }

    private function process(LeaveApplication $l, string $stage, string $action): void
    {
        app(ApprovalService::class)->processLeave($l, $stage, $action, 'Remarks here', User::factory()->create());
    }

    private function assertOneDecision(string $outcome): void
    {
        Mail::assertQueued(ApprovalDecisionMail::class, 1);
        Mail::assertQueued(ApprovalDecisionMail::class, fn ($m) => $m->outcome === $outcome);
    }

    public function test_final_approval_emails_the_applicant(): void
    {
        $this->process($this->leave('forwarded'), 'campus_director', 'approved');
        $this->assertOneDecision('approved');
    }

    public function test_rejection_at_hr_emails_declined(): void
    {
        $this->process($this->leave('pending'), 'hr_officer', 'rejected');
        $this->assertOneDecision('declined');
    }

    public function test_rejection_at_division_chief_emails_declined(): void
    {
        $this->process($this->leave('hr_verified'), 'division_chief', 'rejected');
        $this->assertOneDecision('declined');
    }

    public function test_rejection_at_director_emails_declined(): void
    {
        $this->process($this->leave('forwarded'), 'campus_director', 'rejected');
        $this->assertOneDecision('declined');
    }

    public function test_intermediate_approval_sends_nothing(): void
    {
        $this->process($this->leave('pending'), 'hr_officer', 'certified');
        Mail::assertNotQueued(ApprovalDecisionMail::class);
    }

    public function test_head_of_agency_auto_approval_emails_once(): void
    {
        $ocd = User::factory()->create();
        $ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD']));
        $this->process($this->leave('pending', $ocd), 'hr_officer', 'certified');
        $this->assertOneDecision('approved');
    }
}
