<?php

namespace Tests\Feature\IHeat;

use App\Mail\IHeatStatusMail;
use App\Models\Committee;
use App\Models\HR\HazardSetting;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\User;
use App\Services\IHeat\IHeatWorkflowService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** An employee can correct a submitted assessment until the committee starts reviewing it. */
class IHeatReviseTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignerPin;

    private User $employee;
    private User $other;
    private User $chair;
    private User $m1;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->employee = $this->plantilla('Emp Loyee');
        $this->other    = $this->plantilla('Oth Er');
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

    private function answers(int $d = 1): array
    {
        return ['a' => 4, 'b' => ['biological' => 2, 'chemical' => 5, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1], 'c' => 5, 'd' => $d, 'e' => []];
    }

    private function submitted(): Assessment
    {
        $a = $this->flow()->startOrGet($this->employee, $this->cycle);
        $this->flow()->saveDraft($a, $this->employee, $this->answers(), 'Chemistry Laboratory');

        return $this->flow()->submit($a->fresh(), $this->employee, true, null);
    }

    public function test_a_submitted_assessment_can_be_corrected_and_is_rescored(): void
    {
        $a = $this->submitted();
        $this->assertSame('3.15', $a->declared_index);
        $rev = $a->revision;

        $b = $this->flow()->revise($a->fresh(), $this->employee, $this->answers(4), 'Prep Room', 'Corrected residual risk.');

        $this->assertSame(Assessment::SUBMITTED, $b->status);
        $this->assertSame('3.60', $b->declared_index);
        $this->assertSame('3.60', $b->final_index);
        $this->assertSame(4, $b->declared_scores['d']);
        $this->assertSame('Prep Room', $b->workstation);
        $this->assertSame('Corrected residual risk.', $b->feedback);
        $this->assertSame($rev + 1, $b->revision);
        $this->assertContains('edited', $b->events->pluck('type')->all());
    }

    public function test_the_employee_and_the_reviewers_are_told_about_the_correction(): void
    {
        $a = $this->submitted();
        $this->flow()->revise($a->fresh(), $this->employee, $this->answers(4), 'Prep Room', null);

        $mine = $this->employee->notifications->pluck('data.status');
        $this->assertTrue($mine->contains(fn ($s) => str_contains($s, 'You updated') && str_contains($s, '3.60')));
        Mail::assertSent(IHeatStatusMail::class, fn (IHeatStatusMail $m) => $m->stage === 'edited' && $m->hasTo($this->employee->email) && str_contains($m->render(), '3.60'));

        $this->assertTrue($this->chair->notifications->pluck('data.status')->contains(fn ($s) => str_contains($s, 'Updated by the employee')));
        Mail::assertNotSent(IHeatStatusMail::class, fn ($m) => $m->hasTo($this->chair->email));
    }

    public function test_it_is_refused_once_the_committee_has_started_and_nothing_changes(): void
    {
        $a = $this->submitted();
        $this->flow()->beginReview($a->fresh(), $this->chair);

        try {
            $this->flow()->revise($a->fresh(), $this->employee, $this->answers(4), 'Prep Room', null);
            $this->fail('Expected the edit to be refused.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('already started reviewing', $e->getMessage());
        }
        $this->assertSame('3.15', $a->fresh()->declared_index);
    }

    public function test_only_the_owner_may_edit(): void
    {
        $a = $this->submitted();
        $this->expectException(DomainException::class);
        $this->flow()->revise($a->fresh(), $this->other, $this->answers(4), 'x', null);
    }

    public function test_a_closed_cycle_refuses_the_edit(): void
    {
        $a = $this->submitted();
        $this->flow()->closeCycle($this->cycle, $this->chair);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('closed');
        $this->flow()->revise($a->fresh(), $this->employee, $this->answers(4), 'x', null);
    }

    public function test_incomplete_answers_or_an_empty_workstation_are_refused(): void
    {
        $a = $this->submitted();
        $bad = $this->answers();
        unset($bad['a']);
        foreach ([[$bad, 'Lab'], [$this->answers(), '  ']] as [$answers, $ws]) {
            try {
                $this->flow()->revise($a->fresh(), $this->employee, $answers, $ws, null);
                $this->fail('Expected refusal.');
            } catch (DomainException) {
                $this->assertSame('3.15', $a->fresh()->declared_index);
            }
        }
    }

    public function test_the_endpoint_saves_for_the_owner_and_the_page_reports_it_revisable(): void
    {
        $a = $this->submitted();

        $this->actingAs($this->employee)->putJson('/iheat/revise', ['answers' => $this->answers(4), 'workstation' => 'Prep Room', 'feedback' => null])->assertOk();
        $this->assertSame('3.60', $a->fresh()->declared_index);

        $this->actingAs($this->employee)->get('/iheat')->assertInertia(fn ($p) => $p->where('assessment.revisable', true)->where('assessment.editable', false));

        $this->flow()->beginReview($a->fresh(), $this->chair);
        $this->actingAs($this->employee)->putJson('/iheat/revise', ['answers' => $this->answers(1), 'workstation' => 'Lab'])->assertStatus(422);
        $this->actingAs($this->employee)->get('/iheat')->assertInertia(fn ($p) => $p->where('assessment.revisable', false));
    }
}
