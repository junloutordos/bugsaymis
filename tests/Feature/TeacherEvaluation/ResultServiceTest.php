<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\MonitoringService;
use App\Services\TeacherEvaluation\PeriodService;
use App\Services\TeacherEvaluation\ResultService;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ResultServiceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private function openPeriod(): Period
    {
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $this->employee());

        return $period;
    }

    private function answer(int $studentId, int $score, ?string $strengths = null): void
    {
        $task = Task::where('student_id', $studentId)->firstOrFail();
        $answers = Item::pluck('id')->mapWithKeys(fn ($id) => [$id => $score])->all();
        app(StudentEvaluationService::class)->submit($task, $answers, $strengths, null);
    }

    public function test_compute_builds_one_result_with_item_section_and_gwa_means(): void
    {
        $section = $this->section();
        [$a, $b, $absent] = $this->enroll($section, 3);
        $teacher = $this->teacher();
        $this->teach($teacher, $this->subject(), $section);
        $period = $this->openPeriod();
        $this->answer($a, 5);
        $this->answer($b, 4);
        app(MonitoringService::class)->excuse(Task::where('student_id', $absent)->first(), 'Absent');
        $svc = app(PeriodService::class);
        $svc->close($period, $this->employee());

        $svc->finalize($period, $this->employee());

        $result = Result::firstOrFail();
        $this->assertSame($teacher->id, (int) $result->teacher_id);
        $this->assertSame(2, $result->respondent_count);
        $this->assertSame(2, $result->enrolled_count); // excused student is not counted as enrolled
        $this->assertEqualsWithDelta(4.5, $result->gwa, 1e-6);
        $this->assertCount(21, $result->item_scores);
        $this->assertCount(6, array_filter($result->section_scores, fn ($m) => abs($m - 4.5) < 1e-6));
        $this->assertSame('finalized', $period->fresh()->status);
    }

    public function test_sections_are_pooled_into_one_result_with_a_breakdown(): void
    {
        $teacher = $this->teacher();
        $subject = $this->subject();
        $s1 = $this->section('Emerald');
        $s2 = $this->section('Ruby');
        [$a] = $this->enroll($s1, 1);
        [$b] = $this->enroll($s2, 1);
        $this->teach($teacher, $subject, $s1);
        $this->teach($teacher, $subject, $s2);
        $period = $this->openPeriod();
        $this->answer($a, 5);
        $this->answer($b, 3);

        app(ResultService::class)->compute($period);

        $this->assertSame(1, Result::count());
        $result = Result::first();
        $this->assertSame(2, $result->respondent_count);
        $this->assertEqualsWithDelta(4.0, $result->gwa, 1e-6);
        $this->assertEqualsCanonicalizing(['Emerald', 'Ruby'], array_column($result->section_breakdown, 'section'));
    }

    public function test_comments_are_only_visible_to_teachers_at_or_above_the_minimum_respondents(): void
    {
        $section = $this->section();
        $students = $this->enroll($section, 5);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->openPeriod();
        foreach (array_slice($students, 0, 4) as $id) {
            $this->answer($id, 5, 'Great');
        }

        app(ResultService::class)->compute($period);
        $this->assertFalse(Result::first()->comments_visible_to_teacher);

        $this->answer($students[4], 5, 'Great');
        app(ResultService::class)->compute($period);
        $this->assertTrue(Result::first()->comments_visible_to_teacher);
    }

    public function test_a_teacher_with_no_responses_gets_no_result_row(): void
    {
        $section = $this->section();
        $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->openPeriod();

        $this->assertSame(0, app(ResultService::class)->compute($period));
        $this->assertSame(0, Result::count());
    }

    public function test_released_results_are_frozen_against_recompute(): void
    {
        $section = $this->section();
        [$a, $b] = $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->openPeriod();
        $this->answer($a, 5);
        app(ResultService::class)->compute($period);
        Result::first()->update(['released_at' => now(), 'release_version' => 1]);

        $this->answer($b, 1);
        app(ResultService::class)->compute($period);

        $this->assertSame(1, Result::first()->respondent_count);
        $this->assertEqualsWithDelta(5.0, Result::first()->gwa, 1e-6);
    }

    public function test_rollup_is_respondent_weighted(): void
    {
        $results = [
            new Result(['gwa' => 4.77, 'respondent_count' => 70, 'section_scores' => [1 => 4.70]]),
            new Result(['gwa' => 4.87, 'respondent_count' => 30, 'section_scores' => [1 => 4.90]]),
        ];

        $rollup = app(ResultService::class)->rollup($results);

        $this->assertEqualsWithDelta(4.80, $rollup['overall'], 0.005);
        $this->assertEqualsWithDelta(4.76, $rollup['sections'][1], 0.005);
    }

    public function test_finalize_requires_a_closed_period(): void
    {
        $period = $this->openPeriod();

        $this->expectException(\DomainException::class);
        app(PeriodService::class)->finalize($period, $this->employee());
    }

    public function test_unit_resolver_finds_the_unit_and_scopes_the_auh(): void
    {
        $auh = $this->employee(['name' => 'Unit Head']);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'BIOCHEM', 'name' => 'Biology and Chemistry Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $auh->id, 'is_active' => true,
        ]);
        $inUnit = $this->employee(['academic_unit_id' => $unit->id]);
        $outside = $this->employee();
        $resolver = app(UnitResolver::class);

        $this->assertSame('Biology and Chemistry Unit', $resolver->unitFor($inUnit)?->name);
        $this->assertSame('BIOCHEM', $resolver->unitFor($auh)?->code);
        $this->assertTrue($resolver->isInUnitOf($auh, $inUnit));
        $this->assertFalse($resolver->isInUnitOf($auh, $outside));
        $this->assertNull($resolver->unitFor($outside));
    }

    public function test_results_endpoint_lists_flags_and_requires_permission(): void
    {
        $section = $this->section();
        [$a] = $this->enroll($section, 1);
        $this->teach($this->teacher('Mary Ann Ganzon'), $this->subject('STEM Research 1'), $section);
        $period = $this->openPeriod();
        $this->answer($a, 3, 'ok');
        $svc = app(PeriodService::class);
        $svc->close($period, $this->employee());
        $svc->finalize($period, $this->employee());

        $this->actingAs($this->viewerWith([]))->getJson(route('cid.teacher-evaluations.results', $period))->assertForbidden();

        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->getJson(route('cid.teacher-evaluations.results', $period))
            ->assertOk()
            ->assertJsonPath('results.0.teacher', 'Mary Ann Ganzon')
            ->assertJsonPath('results.0.gwa', 3)
            ->assertJsonPath('results.0.low', true)
            ->assertJsonPath('results.0.small', true)
            ->assertJsonPath('results.0.released', false);
    }
}
