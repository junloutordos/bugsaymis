<?php

namespace Tests\Feature\Approvals;

use App\Models\Role;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Services\ApprovalReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Once per Manila day, the first page render hands a pending approver the reminder summary. */
class ApprovalReminderPropTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pending(): void
    {
        VehicleRequest::factory()->create(['requestor_id' => User::factory()->create()->id, 'status' => 'Pending']);
    }

    private function visit(string $route = 'dashboard')
    {
        return $this->actingAs($this->admin)->get(route($route));
    }

    public function test_first_visit_gets_reminder_prop(): void
    {
        $this->pending();

        $this->visit()->assertInertia(fn (Assert $p) => $p
            ->where('approvalReminder.total', 1)
            ->where('approvalReminder.tabs.0.type', 'vehicle_requests'));
    }

    public function test_second_visit_same_day_is_null(): void
    {
        $this->pending();
        $this->visit();

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder', null));
    }

    public function test_zero_pending_is_null_and_does_not_consume_the_day(): void
    {
        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder', null));

        $this->pending();

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder.total', 1));
    }

    public function test_forget_today_re_arms_the_reminder(): void
    {
        $this->pending();
        $this->visit();

        app(ApprovalReminderService::class)->forgetToday($this->admin);

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder.total', 1));
    }

    public function test_inbox_route_neither_shows_nor_consumes(): void
    {
        $this->pending();

        $this->visit('approvals.inbox')->assertInertia(fn (Assert $p) => $p->where('approvalReminder', null));

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder.total', 1));
    }

    public function test_partial_reload_does_not_consume(): void
    {
        $this->pending();

        $this->actingAs($this->admin)->get(route('dashboard'), [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Data' => 'auth',
        ]);

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder.total', 1));
    }

    public function test_next_manila_day_reminds_again(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-24 09:00:00', 'Asia/Manila'));
        $this->pending();
        $this->visit();

        Carbon::setTestNow(Carbon::parse('2026-11-25 07:30:00', 'Asia/Manila'));

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder.total', 1));
    }

    public function test_a_failing_summary_never_breaks_the_page(): void
    {
        $this->app->bind(ApprovalReminderService::class, fn () => new class extends ApprovalReminderService {
            public function dueFor(User $user): ?array
            {
                throw new \RuntimeException('boom');
            }
        });

        $this->visit()->assertOk()->assertInertia(fn (Assert $p) => $p->where('approvalReminder', null));
    }
}
