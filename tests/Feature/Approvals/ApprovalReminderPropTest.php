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

    private function seen()
    {
        return $this->actingAs($this->admin)->postJson(route('approvals.reminder.seen'));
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

    public function test_rendering_alone_never_consumes_the_day(): void
    {
        $this->pending();

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder.total', 1));
        // a page that never shows the modal (MFA trust, error or print page) must leave the reminder for the next one
        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder.total', 1));
    }

    public function test_seen_marks_the_day_and_the_next_visit_is_null(): void
    {
        $this->pending();
        $this->visit();

        $this->seen()->assertNoContent();

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder', null));
    }

    public function test_seen_requires_a_signed_in_user(): void
    {
        $this->postJson(route('approvals.reminder.seen'))->assertUnauthorized();
    }

    public function test_an_impersonated_session_never_gets_the_targets_reminder(): void
    {
        $this->pending();
        $shared = function (bool $impersonating) {
            $request = \Illuminate\Http\Request::create(route('dashboard'), 'GET');
            $request->setUserResolver(fn () => $this->admin);
            $session = app('session.store');
            $impersonating && $session->put(\App\Services\Impersonation\ImpersonationService::KEY_IMPERSONATOR, User::factory()->create()->id);
            $request->setLaravelSession($session);

            return value(app(\App\Http\Middleware\HandleInertiaRequests::class)->share($request)['approvalReminder']);
        };

        $this->assertSame(1, $shared(false)['total'], 'control: a normal session gets the summary');
        $this->assertNull($shared(true), 'a "View as" session must not show, or spend, the target user\'s reminder');
    }

    public function test_zero_pending_is_null_and_does_not_consume_the_day(): void
    {
        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder', null));

        $this->pending();
        $this->travel(2)->minutes(); // the "nothing pending" summary is cached for a minute

        $this->visit()->assertInertia(fn (Assert $p) => $p->where('approvalReminder.total', 1));
    }

    public function test_forget_today_re_arms_the_reminder(): void
    {
        $this->pending();
        $this->visit();
        $this->seen();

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
        $this->seen();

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

    public function test_a_user_with_nothing_pending_does_not_rebuild_the_summary_every_page(): void
    {
        $service = app(ApprovalReminderService::class);
        \Illuminate\Support\Facades\DB::enableQueryLog();

        $this->assertNull($service->dueFor($this->admin));
        $first = count(\Illuminate\Support\Facades\DB::getQueryLog());
        $this->assertNull($service->dueFor($this->admin));

        $this->assertGreaterThan(0, $first);
        $this->assertSame($first, count(\Illuminate\Support\Facades\DB::getQueryLog()), 'second call within the minute is served from cache');
    }
}
