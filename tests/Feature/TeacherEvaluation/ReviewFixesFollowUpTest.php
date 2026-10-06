<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\Role;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\TeacherEvaluation\FollowUpService;
use App\Services\TeacherEvaluation\PlanService;
use App\Services\TeacherEvaluation\ReportService;
use Database\Seeders\TeacherEvaluationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

/** Whole-branch review fixes for the follow-up (Plan B). */
class ReviewFixesFollowUpTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private array $teachers;
    private $auh;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        [$this->period, $this->teachers, $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
    }

    public function test_the_seeded_cid_chief_can_author_a_plan_for_a_teacher_with_no_auh(): void
    {
        // Roles only — the permissions come from the real seeder, not from the test.
        foreach (['Administrator', 'AUH', 'CID Chief', 'HR'] as $name) {
            Role::firstOrCreate(['name' => $name]);
        }
        $this->seed(TeacherEvaluationPermissionSeeder::class);
        $chief = User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
        $chief->roles()->attach(Role::where('name', 'CID Chief')->first());
        ImprovementPlan::where('teacher_id', $this->teachers[0]->id)->update(['auh_id' => null]);

        $url = route('unit-evaluations.plan.actions.store', [$this->period, $this->teachers[0]]);

        $this->actingAs($chief)->postJson($url, ['focus' => 'Presentation', 'action' => 'Use icebreakers'])->assertOk();
        $this->actingAs($chief)->getJson(route('unit-evaluations.followup', [$this->period, $this->teachers[0]]))->assertOk();
    }

    public function test_the_presenter_exposes_the_plans_auh_so_the_cid_drawer_can_offer_the_acting_auh_editor(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        ImprovementPlan::where('teacher_id', $this->teachers[0]->id)->update(['auh_id' => null]);

        $this->actingAs($chief)->getJson(route('cid.teacher-evaluations.followup.detail', [$this->period, $this->teachers[0]]))
            ->assertOk()->assertJsonPath('plan.auh_id', null);
        $this->actingAs($chief)->getJson(route('cid.teacher-evaluations.followup.detail', [$this->period, $this->teachers[1]]))
            ->assertJsonPath('plan.auh_id', $this->auh->id);
    }

    public function test_the_hr_packet_holds_approved_plans_and_released_teachers_only(): void
    {
        $approved = ImprovementPlan::where('teacher_id', $this->teachers[0]->id)->first();
        $approved->update(['status' => 'approved']);
        $approved->actions()->create(['focus' => 'Mastery', 'action' => 'APPROVED-ACTION']);
        $draft = ImprovementPlan::where('teacher_id', $this->teachers[1]->id)->first();
        $draft->actions()->create(['focus' => 'Mastery', 'action' => 'DRAFT-ACTION']);
        $svc = app(ReportService::class);

        $data = $svc->followUpData($this->period);
        $this->assertStringContainsString('APPROVED-ACTION', json_encode($data));
        $this->assertStringNotContainsString('DRAFT-ACTION', json_encode($data));
        $row = collect($data['rows'])->firstWhere('teacher', 'Darrell Abando');
        $this->assertSame('draft', $row['plan']['status']);
        $this->assertFalse($row['plan']['approved']);
        $html = view('teacher-evaluation.pdf.filing_teacher', ['d' => $row])->render();
        $this->assertStringNotContainsString('DRAFT-ACTION', $html);
        $this->assertStringContainsString('Not yet approved', $html);

        // A teacher whose results were never released is not in the packet at all.
        Result::where('teacher_id', $this->teachers[1]->id)->update(['released_at' => null]);
        $this->assertNull(collect($svc->followUpData($this->period)['rows'])->firstWhere('teacher', 'Darrell Abando'));
        $packet = collect($svc->filingConsolidatedData($this->period)['units'])->flatMap(fn ($u) => $u['rows'])->pluck('teacher')->all();
        $this->assertContains('Mary Ann Ganzon', $packet);
        $this->assertNotContains('Darrell Abando', $packet);
    }

    public function test_packet_remarks_come_from_the_release_snapshot_not_later_edits(): void
    {
        $result = Result::where('teacher_id', $this->teachers[0]->id)->first();
        $result->update([
            'comments_visible_to_teacher' => true, 'remarks_positive' => 'Edited after release', 'remarks_status' => 'approved',
            'released_snapshot' => ['comments' => ['strengths' => [], 'suggestions' => []], 'remarks' => ['positive' => 'As released', 'suggestions' => null]],
        ]);

        $row = collect($this->consolidatedRows())->firstWhere('teacher', 'Mary Ann Ganzon');

        $this->assertSame('As released', $row['positive']);
    }

    private function consolidatedRows(): array
    {
        return collect(app(ReportService::class)->filingConsolidatedData($this->period)['units'])->flatMap(fn ($u) => $u['rows'])->all();
    }

    public function test_an_inactive_unit_head_is_never_stored_as_the_auh_and_the_chief_takes_over(): void
    {
        DB::table('users')->where('id', $this->auh->id)->update(['status' => 'inactive']);
        [$late] = $this->classFor('Late Teacher', 'Subject Z', 2);
        DB::table('users')->where('id', $late->id)->update(['academic_unit_id' => $this->auh->academic_unit_id ?? DB::table('users')->where('id', $this->teachers[0]->id)->value('academic_unit_id')]);
        $period = $this->period();
        $svc = app(FollowUpService::class);

        $svc->ensureRows($period, $late->id);

        $this->assertNull(Conference::where('teacher_id', $late->id)->first()->auh_id); // inactive head → the chief acts
    }

    public function test_when_the_stored_auh_later_becomes_inactive_the_chief_acts_and_is_notified(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $plan = ImprovementPlan::where('teacher_id', $this->teachers[0]->id)->first();
        $svc = app(FollowUpService::class);
        $this->assertFalse($svc->actsAsAuh($chief, $this->auh->id)); // active AUH: only they act

        DB::table('users')->where('id', $this->auh->id)->update(['status' => 'inactive']);

        $this->assertTrue($svc->actsAsAuh($chief, $this->auh->id));
        $this->assertSame([$chief->id], $svc->auhRecipients($this->auh->id)->pluck('id')->all());
        app(PlanService::class)->addAction($plan, $chief, ['focus' => 'Mastery', 'action' => 'Read two papers']);
        $this->assertSame(1, $plan->actions()->count());
    }
}
