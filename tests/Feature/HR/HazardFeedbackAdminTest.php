<?php

namespace Tests\Feature\HR;

use App\Jobs\HR\SendHazardStatementEmail;
use App\Models\AuditLog;
use App\Models\HR\DtrRecord;
use App\Models\HR\HazardEmployeeStatement;
use App\Models\HR\HazardPeriodReview;
use App\Models\HR\HazardStatementMessage;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\HazardStatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** HR side of the Hazard Pay employee review: publish, feedback board, resolve, republish, close. */
class HazardFeedbackAdminTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-07-01';
    private const TO   = '2026-07-31';

    private function manager(): User
    {
        $u    = User::factory()->create(['status' => 'active']);
        $role = Role::create(['name' => 'R_'.uniqid()]);
        foreach (['hazard.view', 'hazard.manage'] as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id);
        }
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function employee(): User
    {
        $u = User::factory()->create(['status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999)]);
        DtrRecord::create([
            'user_id' => $u->id, 'work_date' => '2026-07-01', 'attendance_status' => 'present', 'day_type' => 'regular',
            'time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8,
        ]);

        return $u;
    }

    private function payload(): array
    {
        return ['period_from' => self::FROM, 'period_to' => self::TO];
    }

    private function query(): array
    {
        return ['date_from' => self::FROM, 'date_to' => self::TO];
    }

    /** @return array{0: User, 1: User, 2: User, 3: HazardPeriodReview} */
    private function published(): array
    {
        $hr = $this->manager();
        $a  = $this->employee();
        $b  = $this->employee();
        $review = app(HazardStatementService::class)->publish($hr, self::FROM, self::TO);

        return [$hr, $a, $b, $review];
    }

    public function test_publish_requires_manage_and_audits(): void
    {
        $this->employee();
        $viewer = User::factory()->create(['status' => 'active']);
        $role = Role::create(['name' => 'RV']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hazard.view'], ['module' => 'HR', 'description' => 'x'])->id);
        $viewer->roles()->attach($role->id);

        $this->actingAs($viewer->fresh())->post(route('hazard.statements.publish'), $this->payload())->assertForbidden();
        $this->actingAs($this->employee())->post(route('hazard.statements.publish'), $this->payload())->assertForbidden();

        $this->actingAs($this->manager())->post(route('hazard.statements.publish'), $this->payload())->assertRedirect();

        $this->assertSame(HazardPeriodReview::EMPLOYEE_REVIEW, HazardPeriodReview::first()->status);
        $this->assertTrue(AuditLog::where('action', 'hazard_statements_published')->exists());
    }

    public function test_feedback_board_lists_counts_and_filters_by_status(): void
    {
        [$hr, $a, , $review] = $this->published();
        $sa = $review->statements()->where('user_id', $a->id)->first();
        app(HazardStatementService::class)->raiseConcern($sa, $a, 'I was in campus all day on this date.', ['2026-07-01']);

        $this->actingAs($hr)->get(route('hazard.feedback', $this->query()))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Hazard/Feedback')
                ->where('summary.total', 2)->where('summary.concern', 1)->where('summary.sent', 1)
                ->has('statements', 2));

        $this->actingAs($hr)->get(route('hazard.feedback', $this->query() + ['status' => 'concern']))
            ->assertInertia(fn ($p) => $p->has('statements', 1)->where('statements.0.user_id', $a->id));
    }

    public function test_selected_statement_returns_its_thread(): void
    {
        [$hr, $a, , $review] = $this->published();
        $sa = $review->statements()->where('user_id', $a->id)->first();
        app(HazardStatementService::class)->raiseConcern($sa, $a, 'I was in campus all day on this date.', ['2026-07-01']);

        $this->actingAs($hr)->get(route('hazard.feedback', $this->query() + ['statement' => $sa->id]))
            ->assertInertia(fn ($p) => $p->where('selected.id', $sa->id)->has('selected.messages', 1));
    }

    public function test_decide_and_republish_flow_updates_employee_statement(): void
    {
        [$hr, $a, , $review] = $this->published();
        $sa = $review->statements()->where('user_id', $a->id)->first();
        app(HazardStatementService::class)->raiseConcern($sa, $a, 'I was in campus all day on this date.', ['2026-07-01']);

        $this->actingAs($hr)->post(route('hazard.statements.decide', $sa), ['decision' => 'accepted', 'body' => 'Verified, thank you.'])->assertRedirect();
        $this->assertSame(HazardEmployeeStatement::RESOLVED, $sa->fresh()->status);

        $this->actingAs($hr)->post(route('hazard.statements.republish', $review), ['user_ids' => [$a->id]])->assertRedirect();
        $this->assertSame(2, $sa->fresh()->revision);
        $this->assertSame(HazardEmployeeStatement::SENT, $sa->fresh()->status);
    }

    public function test_close_extend_and_remind_routes_work(): void
    {
        [$hr, , , $review] = $this->published();

        $this->actingAs($hr)->post(route('hazard.statements.remind', $review))->assertRedirect();
        $this->actingAs($hr)->post(route('hazard.statements.extend', $review), ['deadline' => now()->addDays(7)->toDateString()])->assertRedirect();
        $this->actingAs($hr)->post(route('hazard.statements.close', $review))->assertRedirect();

        $this->assertNotNull($review->fresh()->employee_review_closed_at);
        $this->assertSame(2, HazardEmployeeStatement::where('status', 'no_response')->count());
    }

    public function test_close_with_open_concern_needs_force_and_returns_an_error_message(): void
    {
        [$hr, $a, , $review] = $this->published();
        app(HazardStatementService::class)->raiseConcern($review->statements()->where('user_id', $a->id)->first(), $a, 'I was in campus all day on this date.', ['2026-07-01']);

        $this->actingAs($hr)->post(route('hazard.statements.close', $review))->assertSessionHasErrors('_error');
        $this->assertNull($review->fresh()->employee_review_closed_at);

        $this->actingAs($hr)->post(route('hazard.statements.close', $review), ['force' => true])->assertSessionHas('success');
        $this->assertNotNull($review->fresh()->employee_review_closed_at);
    }

    public function test_resend_email_dispatches_forced_job(): void
    {
        Queue::fake([SendHazardStatementEmail::class]);
        [$hr, $a, , $review] = $this->published();
        $sa = $review->statements()->where('user_id', $a->id)->first();

        $this->actingAs($hr)->post(route('hazard.statements.resend', $sa))->assertRedirect();

        Queue::assertPushed(SendHazardStatementEmail::class, fn ($j) => $j->statementId === $sa->id && $j->force === true);
    }

    public function test_hr_reply_is_threaded(): void
    {
        [$hr, , , $review] = $this->published();
        $sa = $review->statements()->first();

        $this->actingAs($hr)->post(route('hazard.statements.reply', $sa), ['body' => 'We are checking the logbook.'])->assertRedirect();

        $this->assertSame(1, $sa->messages()->where('kind', HazardStatementMessage::REPLY)->count());
    }

    public function test_non_hr_employee_cannot_reach_feedback_routes(): void
    {
        [, $a, , $review] = $this->published();
        $sa = $review->statements()->where('user_id', $a->id)->first();

        $this->actingAs($a)->get(route('hazard.feedback', $this->query()))->assertForbidden();
        $this->actingAs($a)->post(route('hazard.statements.decide', $sa), ['decision' => 'accepted', 'body' => 'self approve'])->assertForbidden();
        $this->actingAs($a)->post(route('hazard.statements.close', $review))->assertForbidden();
    }

    public function test_review_page_carries_feedback_summary_and_window_state(): void
    {
        [$hr, $a, , $review] = $this->published();
        app(HazardStatementService::class)->confirm($review->statements()->where('user_id', $a->id)->first(), $a);

        $this->actingAs($hr)->get(route('hazard.review', $this->query()))
            ->assertInertia(fn ($p) => $p->component('Hazard/Review')
                ->where('review.status', 'employee_review')->where('review.window_open', true)
                ->where('review.feedback.total', 2)->where('review.feedback.confirmed', 1));
    }
}
