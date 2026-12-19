<?php

namespace Tests\Feature\IHeat;

use App\Models\AuditLog;
use App\Models\Committee;
use App\Models\HR\HazardSetting;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\IHeat\Rubric;
use App\Models\IHeat\Signoff;
use App\Models\User;
use App\Services\IHeat\IHeatWorkflowService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IHeatWorkflowTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignerPin;

    private User $employee;
    private User $chair;
    private User $m1;
    private User $m2;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = $this->plantilla('Emp Loyee');
        $this->chair    = $this->plantilla('Chair Person');
        $this->m1       = $this->plantilla('Member One');
        $this->m2       = $this->plantilla('Member Two');

        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $this->chair->id]);
        $committee->members()->attach($this->m1->id, ['role' => 'member']);
        $committee->members()->attach($this->m2->id, ['role' => 'member']);
        HazardSetting::create(['committee_id' => $committee->id]);

        $this->cycle = $this->service()->openCycle($this->chair, '2026 Assessment', '2026-12-01', '2026-12-31');
    }

    private function plantilla(string $name): User
    {
        return User::factory()->create([
            'name' => $name, 'status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999),
        ]);
    }

    private function service(): IHeatWorkflowService
    {
        return app(IHeatWorkflowService::class);
    }

    /** Workbook sample: A=4, B max 5 (chemical), C=5, D=1, no E → 3.15 High Risk. */
    private function answers(array $override = []): array
    {
        return array_replace([
            'a' => 4,
            'b' => ['biological' => 2, 'chemical' => 5, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1],
            'c' => 5,
            'd' => 1,
            'e' => [],
        ], $override);
    }

    private function submitted(?User $employee = null, array $answers = []): Assessment
    {
        $employee ??= $this->employee;
        $a = $this->service()->startOrGet($employee, $this->cycle);
        $this->service()->saveDraft($a, $employee, $this->answers($answers), 'Chemistry Laboratory');

        return $this->service()->submit($a->fresh(), $employee, true, null);
    }

    private function underReview(?User $employee = null): Assessment
    {
        $a = $this->submitted($employee);

        return $this->service()->beginReview($a, $this->chair);
    }

    /** Decide as a reviewer who is looking at the current version of the assessment. */
    private function decide(Assessment $a, User $by, string $decision, ?string $remarks, array $comments = []): Assessment
    {
        return $this->service()->decide($a, $by, $a->fresh()->revision, $decision, $remarks, $comments);
    }

    private function adjust(Assessment $a, User $by, string $component, int|array $value, string $reason): Assessment
    {
        return $this->service()->adjust($a, $by, $a->fresh()->revision, $component, $value, $reason);
    }

    private function refused(callable $fn, string $contains): void
    {
        try {
            $fn();
            $this->fail('Expected a DomainException containing: '.$contains);
        } catch (DomainException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
        }
    }

    public function test_start_is_idempotent_one_draft_per_employee_per_cycle(): void
    {
        $first  = $this->service()->startOrGet($this->employee, $this->cycle);
        $second = $this->service()->startOrGet($this->employee, $this->cycle);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(Assessment::DRAFT, $first->status);
    }

    public function test_draft_keeps_partial_answers_and_only_the_owner_can_save(): void
    {
        $a = $this->service()->startOrGet($this->employee, $this->cycle);
        $this->service()->saveDraft($a, $this->employee, ['a' => 3], 'HR Office');

        $this->assertSame(3, $a->fresh()->answers['a']);
        $this->assertSame('HR Office', $a->fresh()->workstation);
        $this->refused(fn () => $this->service()->saveDraft($a, $this->m1, ['a' => 1], 'x'), 'your own');
    }

    public function test_submit_scores_freezes_rubric_and_notifies_committee(): void
    {
        $a = $this->submitted();

        $this->assertSame(Assessment::SUBMITTED, $a->status);
        $this->assertSame('3.15', $a->declared_index);
        $this->assertSame('3.15', $a->final_index);
        $this->assertSame('High Risk', $a->category);
        $this->assertSame(5, $a->declared_scores['b']);
        $this->assertNotNull($a->consent_at);
        $this->assertNotNull($a->submitted_at);
        $this->assertSame(25, $a->rubric_snapshot['weights']['a']);
        $this->assertSame(['started', 'submitted'], $a->events->pluck('type')->all());
        $this->assertSame(1, $this->chair->notifications()->count());
        $this->assertSame(1, $this->employee->notifications()->count()); // the receipt with their declared result
        $this->assertTrue(AuditLog::where('action', 'iheat_submitted')->exists());
    }

    public function test_submit_refusals(): void
    {
        $a = $this->service()->startOrGet($this->employee, $this->cycle);

        // Missing hazard type.
        $bad = $this->answers();
        unset($bad['b']['chemical']);
        $this->service()->saveDraft($a, $this->employee, $bad, 'Lab');
        $this->refused(fn () => $this->service()->submit($a->fresh(), $this->employee, true, null), 'Chemical');

        // Valid answers, but no consent / no workstation.
        $this->service()->saveDraft($a, $this->employee, $this->answers(), 'Lab');
        $this->refused(fn () => $this->service()->submit($a->fresh(), $this->employee, false, null), 'Data Privacy');
        $this->service()->saveDraft($a, $this->employee, $this->answers(), '  ');
        $this->refused(fn () => $this->service()->submit($a->fresh(), $this->employee, true, null), 'workstation');

        // Not the owner.
        $this->service()->saveDraft($a, $this->employee, $this->answers(), 'Lab');
        $this->refused(fn () => $this->service()->submit($a->fresh(), $this->m1, true, null), 'your own');

        // Closed cycle.
        $this->service()->closeCycle($this->cycle, $this->chair);
        $this->refused(fn () => $this->service()->submit($a->fresh(), $this->employee, true, null), 'closed');
        $this->assertSame(Assessment::DRAFT, $a->fresh()->status);
    }

    public function test_no_conditions_checked_scores_one(): void
    {
        $this->assertSame(1, $this->submitted()->declared_scores['e']);
    }

    public function test_begin_review_creates_signoffs_without_the_employee_who_is_also_a_member(): void
    {
        // The employee is a committee member too: they must never review themselves.
        Committee::first()->members()->attach($this->employee->id, ['role' => 'member']);

        $a = $this->underReview();

        $this->assertSame(Assessment::UNDER_REVIEW, $a->status);
        $this->assertEqualsCanonicalizing(
            [$this->chair->id, $this->m1->id, $this->m2->id],
            $a->signoffs()->pluck('user_id')->all()
        );
        $this->refused(fn () => $this->decide($a, $this->employee, 'approved', null), 'not a reviewer');
    }

    public function test_begin_review_needs_a_linked_committee_with_reviewers(): void
    {
        HazardSetting::query()->update(['committee_id' => null]);
        $a = $this->submitted();

        $this->refused(fn () => $this->service()->beginReview($a, $this->chair), 'committee');
    }

    public function test_approval_needs_every_signoff_then_freezes_signatories_and_notifies_employee(): void
    {
        $a = $this->underReview();

        $a = $this->decide($a, $this->chair, 'approved', null);
        $a = $this->decide($a, $this->m1, 'approved', null);
        $this->assertSame(Assessment::UNDER_REVIEW, $a->status);

        $a = $this->decide($a, $this->m2, 'approved', 'Looks right.');
        $this->assertSame(Assessment::APPROVED, $a->status);
        $this->assertNotNull($a->decided_at);
        $this->assertCount(3, $a->signatories);
        // submitted + review started + two partial approvals + the final approval
        $this->assertSame(5, $this->employee->notifications()->count());
        $this->assertTrue(AuditLog::where('action', 'iheat_approved')->exists());
    }

    public function test_any_return_short_circuits_needs_remarks_and_resubmit_clears_signoffs(): void
    {
        $a = $this->underReview();

        $this->refused(fn () => $this->decide($a, $this->m1, 'returned', 'no'), 'what needs');
        $a = $this->decide($a, $this->m1, 'returned', 'Please recheck the chemical rating.', ['b' => 'Chemicals are only used in the prep room.']);

        $this->assertSame(Assessment::RETURNED, $a->status);
        $this->assertSame(3, $this->employee->notifications()->count()); // submitted + review started + returned
        $this->assertSame('Chemicals are only used in the prep room.', $a->events->last()->meta['comments']['b']);

        // Employee edits and resubmits.
        $this->service()->saveDraft($a, $this->employee, $this->answers(['b' => ['biological' => 2, 'chemical' => 3, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1]]), 'Chemistry Laboratory');
        $a = $this->service()->submit($a->fresh(), $this->employee, true, 'Corrected.');

        $this->assertSame(Assessment::SUBMITTED, $a->status);
        $this->assertSame(0, $a->signoffs()->count());
        $this->assertSame(3, $a->declared_scores['b']);
        $this->assertSame('resubmitted', $a->events->last()->type);
    }

    public function test_decline_needs_a_reason_and_is_final_until_a_new_cycle(): void
    {
        $a = $this->underReview();

        $this->refused(fn () => $this->decide($a, $this->chair, 'declined', ''), 'what needs');
        $a = $this->decide($a, $this->chair, 'declined', 'Duties are not hazardous.');

        $this->assertSame(Assessment::DECLINED, $a->status);
        $this->assertNotNull($a->decided_at);
        $this->refused(fn () => $this->service()->saveDraft($a, $this->employee, $this->answers(), 'x'), 'cannot be edited');
    }

    public function test_adjust_keeps_declared_and_resets_signoffs(): void
    {
        $a = $this->underReview();
        $a = $this->decide($a, $this->chair, 'approved', null);

        $this->refused(fn () => $this->adjust($a, $this->m1, 'd', 4, 'no'), 'reason');
        $a = $this->adjust($a, $this->m1, 'd', 4, 'Controls are limited in the prep room.');

        $this->assertSame('3.15', $a->declared_index);
        // D 1 → 4 adds 3 × 15% = 0.45.
        $this->assertSame('3.60', $a->final_index);
        $this->assertSame(4, $a->final_scores['d']);
        $this->assertSame(1, $a->declared_scores['d']);
        $this->assertSame(0, $a->signoffs()->where('decision', '<>', Signoff::PENDING)->count());
        $this->assertSame('adjusted', $a->events->last()->type);
        $this->assertTrue(AuditLog::where('action', 'iheat_adjusted')->exists());
    }

    public function test_adjusting_down_can_change_the_category(): void
    {
        $a = $this->underReview();
        $a = $this->adjust($a, $this->chair, 'c', 1, 'Exposure here is only a minor irritation.');
        $a = $this->adjust($a, $this->chair, 'a', 1, 'Primarily administrative.');
        $a = $this->adjust($a, $this->chair, 'b', ['biological' => 1, 'chemical' => 1, 'physical' => 1, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1], 'No hazards on site.');

        $this->assertSame('Low Risk', $a->category);
        $this->assertSame('1.00', $a->final_index);
        $this->assertSame('3.15', $a->declared_index);
    }

    public function test_second_decision_by_the_same_member_and_late_decisions_are_refused(): void
    {
        $a = $this->underReview();
        $this->decide($a, $this->chair, 'approved', null);

        $this->refused(fn () => $this->decide($a->fresh(), $this->chair, 'approved', null), 'already decided');

        $outsider = $this->plantilla('Out Sider');
        $this->refused(fn () => $this->decide($a->fresh(), $outsider, 'approved', null), 'not a reviewer');

        $a = $this->decide($a->fresh(), $this->m1, 'declined', 'Not applicable.');
        $this->refused(fn () => $this->decide($a, $this->m2, 'approved', null), 'not open');
    }

    public function test_a_later_rubric_version_does_not_change_a_submitted_assessment(): void
    {
        $a = $this->underReview();

        $data = Rubric::latestVersion()->data;
        $data['weights'] = ['a' => 10, 'b' => 10, 'c' => 10, 'd' => 10, 'e' => 60];
        Rubric::create(['version' => 2, 'data' => $data]);

        $a = $this->adjust($a, $this->chair, 'd', 4, 'Controls are limited.');

        $this->assertSame('3.60', $a->final_index); // still scored on the frozen v1 weights
    }

    public function test_cycle_rules(): void
    {
        $this->refused(fn () => $this->service()->openCycle($this->chair, 'Another', '2027-01-01', '2027-01-31'), 'already open');

        $this->service()->closeCycle($this->cycle, $this->chair);
        $this->refused(fn () => $this->service()->openCycle($this->chair, 'Bad dates', '2027-02-10', '2027-02-01'), 'close on or after');

        $next = $this->service()->openCycle($this->chair, '2027 Assessment', '2027-01-01', '2027-01-31');
        $this->assertTrue($next->isOpen());
        $this->assertSame(Rubric::latestVersion()->id, $next->rubric_id);
    }

    public function test_signatories_are_the_approving_reviewers_and_never_the_employee(): void
    {
        Committee::first()->members()->attach($this->employee->id, ['role' => 'member']);
        $a = $this->underReview();
        foreach ([$this->chair, $this->m1, $this->m2] as $member) {
            $a = $this->decide($a, $member, 'approved', null);
        }

        $this->assertSame(Assessment::APPROVED, $a->status);
        $ids = collect($a->signatories)->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing([$this->chair->id, $this->m1->id, $this->m2->id], $ids);
        $this->assertNotContains($this->employee->id, $ids);
        $this->assertNotEmpty($a->signatories[0]['decided_at']);
    }

    public function test_a_decision_on_a_stale_revision_is_refused(): void
    {
        $a = $this->underReview();
        $seen = $a->revision;

        $this->adjust($a, $this->chair, 'd', 4, 'Controls are limited.');

        $this->refused(fn () => $this->service()->decide($a->fresh(), $this->m1, $seen, 'approved', null), 'changed');
        $this->refused(fn () => $this->service()->adjust($a->fresh(), $this->m1, $seen, 'c', 2, 'Minor exposure only.'), 'changed');
        $fresh = $a->fresh();
        $this->assertGreaterThan($seen, $fresh->revision);
        $this->service()->decide($fresh, $this->m1, $fresh->revision, 'approved', null);
        $this->addToAssertionCount(1);
    }

    public function test_the_revision_is_a_required_argument(): void
    {
        foreach (['decide', 'adjust'] as $method) {
            $param = collect((new \ReflectionMethod(IHeatWorkflowService::class, $method))->getParameters())->firstWhere('name', 'revision');
            $this->assertNotNull($param, $method);
            $this->assertFalse($param->isOptional(), $method.' must not allow skipping the revision check');
            $this->assertFalse($param->allowsNull(), $method);
        }
    }

    public function test_stale_models_cannot_write_over_a_newer_status(): void
    {
        $a = $this->service()->startOrGet($this->employee, $this->cycle);
        $this->service()->saveDraft($a, $this->employee, $this->answers(), 'Lab');
        $stale = $a->fresh();

        $this->service()->submit($a->fresh(), $this->employee, true, null);

        // The stale copy still says "draft", the database says "submitted".
        $this->refused(fn () => $this->service()->saveDraft($stale, $this->employee, ['a' => 1], 'Other'), 'cannot be edited');
        $this->refused(fn () => $this->service()->submit($stale, $this->employee, true, null), 'cannot be edited');
        $this->assertSame(4, $a->fresh()->answers['a']);

        // Two reviewers opening the same submitted assessment never double-create signoffs.
        $staleSubmitted = $a->fresh();
        $this->service()->beginReview($a->fresh(), $this->chair);
        $this->service()->beginReview($staleSubmitted, $this->m1);
        $this->assertSame(3, $a->signoffs()->count());
    }

    public function test_a_declined_employee_can_start_over_while_the_cycle_is_open(): void
    {
        $a = $this->underReview();
        $a = $this->decide($a, $this->chair, 'declined', 'Duties are not hazardous.');

        $a = $this->service()->restart($a, $this->employee);

        $this->assertSame(Assessment::DRAFT, $a->status);
        $this->assertSame(4, $a->answers['a']); // answers kept to edit
        $this->assertNull($a->decided_at);
        $this->assertSame(0, $a->signoffs()->count());
        $this->assertSame('restarted', $a->events->last()->type);
        $this->assertGreaterThan(1, $a->revision);

        $this->refused(fn () => $this->service()->restart($a, $this->employee), 'declined');          // only a declined one
        $this->refused(fn () => $this->service()->restart($this->decideAgain(), $this->m1), 'your own'); // only the owner
    }

    public function test_restart_is_refused_after_the_cycle_closes(): void
    {
        $a = $this->underReview();
        $a = $this->decide($a, $this->chair, 'declined', 'Duties are not hazardous.');
        $this->service()->closeCycle($this->cycle, $this->chair);

        $this->refused(fn () => $this->service()->restart($a, $this->employee), 'closed');
    }

    private function decideAgain(): Assessment
    {
        return Assessment::where('user_id', $this->employee->id)->firstOrFail();
    }
}
