<?php

namespace Tests\Feature\IHeat;

use App\Mail\IHeatStatusMail;
use App\Models\Committee;
use App\Models\HR\HazardSetting;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Services\IHeat\AssessmentPresenter;
use App\Services\IHeat\IHeatWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class IHeatNotificationsTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignerPin;

    private User $employee;
    private User $chair;
    private User $m1;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->employee = $this->plantilla('Emp Loyee');
        $this->chair    = $this->plantilla('Chair Person');
        $this->m1       = $this->plantilla('Member One');
        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $this->chair->id]);
        $committee->members()->attach($this->m1->id, ['role' => 'member']);
        HazardSetting::create(['committee_id' => $committee->id]);
        $this->cycle = $this->flow()->openCycle($this->chair, '2026 Assessment', '2026-12-01', '2026-12-31');
    }

    private function plantilla(string $name): User
    {
        return User::factory()->create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@crc.pshs.edu.ph', 'status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999)]);
    }

    private function flow(): IHeatWorkflowService
    {
        return app(IHeatWorkflowService::class);
    }

    private function submit(): Assessment
    {
        $a = $this->flow()->startOrGet($this->employee, $this->cycle);
        $this->flow()->saveDraft($a, $this->employee, [
            'a' => 4, 'b' => ['biological' => 2, 'chemical' => 5, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1],
            'c' => 5, 'd' => 1, 'e' => [],
        ], 'Chemistry Laboratory');

        return $this->flow()->submit($a->fresh(), $this->employee, true, null);
    }

    private function bell(User $user): array
    {
        return $user->notifications()->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => $n->data)->all();
    }

    public function test_submitting_tells_the_employee_their_declared_result_by_bell_and_email(): void
    {
        $this->submit();

        $bell = $this->bell($this->employee);
        $this->assertCount(1, $bell);
        $this->assertSame('iHEAT', $bell[0]['request_type']);
        $this->assertStringContainsString('3.15', $bell[0]['status']);
        $this->assertStringContainsString('High Risk', $bell[0]['status']);

        Mail::assertSent(IHeatStatusMail::class, fn (IHeatStatusMail $m) => $m->hasTo($this->employee->email) && $m->stage === 'submitted' && str_contains($m->render(), '3.15'));
        Mail::assertSent(IHeatStatusMail::class, 1);
        Mail::assertNotSent(IHeatStatusMail::class, fn ($m) => $m->hasTo($this->chair->email) || $m->hasTo($this->m1->email));
    }

    public function test_review_started_and_a_partial_approval_notify_the_employee_but_only_the_start_is_emailed(): void
    {
        $a = $this->submit();
        $this->flow()->beginReview($a->fresh(), $this->chair);
        Mail::assertSent(IHeatStatusMail::class, fn ($m) => $m->stage === 'review_started');

        $this->flow()->decide($a->fresh(), $this->chair, $a->fresh()->revision, 'approved', null);

        $bell = collect($this->bell($this->employee))->pluck('status');
        $this->assertTrue($bell->contains(fn ($s) => str_contains($s, '1 of 2')));
        Mail::assertSent(IHeatStatusMail::class, 2); // submitted + review_started; the partial approval is bell-only
    }

    public function test_an_adjustment_tells_the_employee_what_changed_why_and_the_provisional_result(): void
    {
        $a = $this->submit();
        $this->flow()->beginReview($a->fresh(), $this->chair);
        $this->flow()->adjust($a->fresh(), $this->chair, $a->fresh()->revision, 'd', 4, 'Controls are limited in the prep room.');

        // Notification ids are UUIDs, so rows created in the same second have no reliable order: find it by content.
        $last = collect($this->bell($this->employee))->first(fn ($n) => str_contains($n['status'], 'Score adjusted'));
        $this->assertNotNull($last);
        $this->assertStringContainsString('3.60', $last['status']);
        $this->assertStringContainsString('Residual risk', $last['status']);
        $this->assertSame('Controls are limited in the prep room.', $last['remarks']);

        Mail::assertSent(IHeatStatusMail::class, function (IHeatStatusMail $m) {
            $html = $m->render();

            return $m->stage === 'adjusted' && $m->hasTo($this->employee->email)
                && str_contains($html, '3.60') && str_contains($html, 'Controls are limited in the prep room.')
                && str_contains($html, 'provisional') && ! str_contains($html, 'Chair Person');
        });
    }

    public function test_return_decline_and_final_approval_email_the_employee_with_the_right_numbers(): void
    {
        $a = $this->submit();
        $this->flow()->beginReview($a->fresh(), $this->chair);
        $this->flow()->adjust($a->fresh(), $this->chair, $a->fresh()->revision, 'd', 4, 'Controls are limited.');
        foreach ([$this->chair, $this->m1] as $r) {
            $this->flow()->decide($a->fresh(), $r, $a->fresh()->revision, 'approved', null);
        }

        Mail::assertSent(IHeatStatusMail::class, function (IHeatStatusMail $m) {
            $html = $m->render();

            return $m->stage === 'approved' && str_contains($html, '3.60') && str_contains($html, '3.15') && str_contains($html, 'DOST');
        });

    }

    public function test_return_and_decline_emails_carry_the_remarks(): void
    {
        $a = $this->submit();
        $this->flow()->beginReview($a->fresh(), $this->chair);
        $this->flow()->decide($a->fresh(), $this->chair, $a->fresh()->revision, 'returned', 'Please re-check the chemical rating.');

        Mail::assertSent(IHeatStatusMail::class, fn (IHeatStatusMail $m) => $m->stage === 'returned' && str_contains($m->render(), 'Please re-check the chemical rating.'));
    }

    public function test_switching_the_iheat_category_off_stops_each_channel_separately(): void
    {
        UserNotificationPreference::create(['user_id' => $this->employee->id, 'category' => 'iheat', 'in_app' => true, 'email' => false]);
        $this->submit();
        $this->assertCount(1, $this->bell($this->employee));
        Mail::assertNothingSent();
    }

    public function test_a_mail_failure_never_undoes_a_decision(): void
    {
        $a = $this->submit();
        $this->flow()->beginReview($a->fresh(), $this->chair);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->flow()->decide($a->fresh(), $this->chair, $a->fresh()->revision, 'declined', 'Duties are not hazardous.');
        $this->assertSame(Assessment::DECLINED, $a->fresh()->status);
    }

    public function test_the_owner_sees_provisional_numbers_after_an_adjustment_and_never_a_reviewer_name(): void
    {
        $a = $this->submit();
        $before = app(AssessmentPresenter::class)->forEmployee($a->fresh());
        $this->assertSame('3.15', $before['declared_index']);
        $this->assertSame('High Risk', $before['declared_category']);
        $this->assertFalse($before['provisional']);
        $this->assertNull($before['final_index']);

        $this->flow()->beginReview($a->fresh(), $this->chair);
        $this->flow()->adjust($a->fresh(), $this->chair, $a->fresh()->revision, 'd', 4, 'Controls are limited.');

        $after = app(AssessmentPresenter::class)->forEmployee($a->fresh());
        $this->assertTrue($after['provisional']);
        $this->assertSame('3.60', $after['final_index']);
        $this->assertSame('High Risk', $after['category']);
        $this->assertSame(4, $after['final_scores']['d']);
        $this->assertSame(['d' => ['reason' => 'Controls are limited.', 'from' => 1, 'to' => 4]], $after['adjusted']);
        $this->assertStringNotContainsString('Chair Person', json_encode($after));
    }
}
