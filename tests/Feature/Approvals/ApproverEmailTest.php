<?php

namespace Tests\Feature\Approvals;

use App\Mail\ApprovalActionNeededMail;
use App\Models\Division;
use App\Models\FacilityRequest;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Models\VehicleRequest;
use App\Services\Approvals\ApproverEmailService;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ApproverEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function hr(): User
    {
        $u = User::factory()->create(['email' => 'hr@example.com']);
        $role = Role::create(['name' => 'HR Test']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hr.leave.approve'], ['module' => 'HR', 'description' => 'x']));
        $u->roles()->attach($role);

        return $u;
    }

    private function leave(): LeaveApplication
    {
        $type = LeaveType::first() ?? LeaveType::create(['name' => 'Vacation Leave', 'code' => 'VL']);

        return LeaveApplication::create(['user_id' => User::factory()->create()->id, 'leave_type_id' => $type->id,
            'date_from' => '2026-12-03', 'date_to' => '2026-12-03', 'days_applied' => 1, 'status' => 'pending']);
    }

    private function run_(): void
    {
        app(ApproverEmailService::class)->run();
    }

    public function test_first_run_records_backlog_without_mail(): void
    {
        $this->hr();
        $this->leave();
        $this->run_();
        $this->run_();
        Mail::assertNothingQueued();
    }

    public function test_first_run_with_empty_backlog_still_sends_next_time(): void
    {
        $this->hr();
        $this->run_();
        $this->leave();
        $this->run_();
        Mail::assertQueued(ApprovalActionNeededMail::class, fn ($m) => $m->hasTo('hr@example.com'));
    }

    public function test_new_item_is_emailed_once_with_its_details(): void
    {
        $this->hr();
        $this->run_();
        $this->leave();
        $this->run_();
        $this->run_();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(ApprovalActionNeededMail::class, function ($m) {
            $html = $m->render();

            return str_contains($html, 'Dec 3, 2026') && str_contains($html, 'tab=leave_applications') && str_contains($m->envelopeSubject(), 'For your approval:');
        });
    }

    public function test_several_new_items_make_one_email_each(): void
    {
        $this->hr();
        $this->run_();
        $this->leave();
        $this->leave();
        $this->leave();
        $this->run_();
        Mail::assertQueuedCount(3);
    }

    public function test_resubmitted_item_is_emailed_again(): void
    {
        $this->hr();
        $this->run_();
        $leave = $this->leave();
        $this->run_();
        $leave->forceFill(['created_at' => now()->addHour()])->save(); // filed again
        $this->run_();
        Mail::assertQueuedCount(2);
    }

    public function test_admin_is_not_emailed_for_stages_they_do_not_hold(): void
    {
        User::factory()->create()->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        $this->run_();
        $this->leave();
        $this->run_();
        Mail::assertNothingQueued();
    }

    public function test_covered_vehicle_stage_is_not_emailed_but_facility_gsu_stage_is(): void
    {
        $chief = User::factory()->create(['email' => 'chief@example.com']);
        $chief->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief']));
        $division = Division::create(['division_name' => 'D', 'acronym' => 'D', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $gsu = User::factory()->create(['email' => 'gsu@example.com']);
        $gsu->roles()->attach(Role::firstOrCreate(['name' => 'GSU Head']));
        $requester = User::factory()->create(['division_id' => $division->id]);
        $this->run_();

        VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Pending', 'division_chief_id' => $chief->id]);
        FacilityRequest::create(['requestor_id' => $requester->id, 'activity' => 'A', 'status' => 'Pending FAD Approval', 'date_filed' => now()]);
        $this->run_();

        Mail::assertNotQueued(ApprovalActionNeededMail::class, fn ($m) => $m->hasTo('chief@example.com'));
        Mail::assertQueued(ApprovalActionNeededMail::class, fn ($m) => $m->hasTo('gsu@example.com') && $m->tabType === 'facility_requests');
    }

    public function test_email_preference_off_sends_nothing(): void
    {
        $hr = $this->hr();
        $this->run_();
        $category = NotificationPreferenceService::categoryFor('Leave Application');
        if (NotificationPreferenceService::isMandatory($category)) {
            $this->markTestSkipped('Leave mail category is mandatory.');
        }
        UserNotificationPreference::create(['user_id' => $hr->id, 'category' => $category, 'email' => false, 'in_app' => true]);
        $this->leave();
        $this->run_();
        Mail::assertNothingQueued();
    }

    public function test_one_failing_inbox_does_not_stop_the_rest(): void
    {
        $bad = User::factory()->create();
        $this->hr();
        $this->run_();
        $this->leave();
        $service = new class($bad->id) extends ApproverEmailService
        {
            public function __construct(private int $badId) {}

            protected function itemsFor(User $user): array
            {
                return $user->id === $this->badId ? throw new \RuntimeException('boom') : parent::itemsFor($user);
            }
        };

        $this->assertSame(1, $service->run()['emailed']);
    }

    public function test_kill_switch_sends_nothing(): void
    {
        $this->hr();
        $this->run_();
        config(['approvals.emails_enabled' => false]);
        $this->leave();
        $this->artisan('approvals:email-pending')->assertSuccessful();
        Mail::assertNothingQueued();
    }
}
