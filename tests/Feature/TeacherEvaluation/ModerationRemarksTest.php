<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Task;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\TeacherEvaluation\ModerationService;
use App\Services\TeacherEvaluation\PeriodService;
use App\Services\TeacherEvaluation\RemarksService;
use App\Services\TeacherEvaluation\ResultService;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ModerationRemarksTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private Result $result;

    /** 5 respondents so the teacher-visibility minimum is met. */
    protected function setUp(): void
    {
        parent::setUp();
        $section = $this->section();
        $students = $this->enroll($section, 5);
        $this->teach($this->teacher('Mary Ann Ganzon'), $this->subject('STEM Research 1'), $section);
        $svc = app(PeriodService::class);
        $this->period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($this->period, $this->employee());

        $comments = [
            ['Very funny and clear', 'More icebreakers'],
            ['Explains well', null],
            ['Rude comment about her looks', null],
            [null, 'Slow down a bit'],
            ['Helpful', null],
        ];
        foreach ($students as $i => $sid) {
            $answers = Item::pluck('id')->mapWithKeys(fn ($id) => [$id => 4])->all();
            app(StudentEvaluationService::class)->submit(Task::where('student_id', $sid)->first(), $answers, $comments[$i][0], $comments[$i][1]);
        }
        $svc->close($this->period, $this->employee());
        $svc->finalize($this->period, $this->employee());
        $this->result = Result::firstOrFail();
    }

    private function fakeBedrock(array $input, ?array &$captured = null): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converse')->once()->with(Mockery::on(function ($args) use (&$captured) {
            $captured = $args;

            return true;
        }))->andReturn(['output' => ['message' => ['content' => [['toolUse' => ['input' => $input]]]]]]);
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaBedrockClientFactory::class, $factory);
    }

    public function test_comments_list_flags_hidden_and_carries_no_student_or_section_info(): void
    {
        $svc = app(ModerationService::class);
        $rude = Response::where('strengths', 'Rude comment about her looks')->first();
        $svc->setHidden($this->result, $rude->id, 'strengths', true, $this->employee());

        $c = $svc->comments($this->result);

        $this->assertCount(4, $c['strengths']);
        $this->assertCount(2, $c['suggestions']);
        $this->assertSame(['response_id', 'text', 'hidden'], array_keys($c['strengths'][0]));
        $this->assertSame(1, collect($c['strengths'])->where('hidden', true)->count());
    }

    public function test_hidden_comments_are_excluded_from_visible_and_teacher_views(): void
    {
        $svc = app(ModerationService::class);
        $rude = Response::where('strengths', 'Rude comment about her looks')->first();
        $svc->setHidden($this->result, $rude->id, 'strengths', true, $this->employee());

        $this->assertNotContains('Rude comment about her looks', $svc->visibleComments($this->result)['strengths']);
        $this->assertContains('Helpful', $svc->teacherComments($this->result)['strengths']);

        $this->result->update(['comments_visible_to_teacher' => false]);
        $this->assertSame(['strengths' => [], 'suggestions' => []], $svc->teacherComments($this->result->fresh()));
    }

    public function test_a_response_outside_the_result_group_cannot_be_moderated(): void
    {
        $other = Response::create([
            'period_id' => $this->period->id, 'teacher_id' => 999999, 'subject_id' => 1, 'grade_level' => 10,
            'strengths' => 'Elsewhere',
        ]);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(ModerationService::class)->setHidden($this->result, $other->id, 'strengths', true, $this->employee());
    }

    public function test_draft_sends_only_visible_comments_and_stores_a_draft(): void
    {
        $rude = Response::where('strengths', 'Rude comment about her looks')->first();
        app(ModerationService::class)->setHidden($this->result, $rude->id, 'strengths', true, $this->employee());
        $this->fakeBedrock(['positive_remarks' => 'Students find lessons clear and engaging.', 'suggestions' => 'Consider more icebreakers.'], $captured);

        $result = app(RemarksService::class)->draft($this->result);

        $prompt = json_encode($captured['messages']);
        $this->assertStringContainsString('Explains well', $prompt);
        $this->assertStringNotContainsString('Rude comment', $prompt);
        $this->assertSame('draft', $result->remarks_status);
        $this->assertSame('Students find lessons clear and engaging.', $result->remarks_positive);
        $this->assertSame('Consider more icebreakers.', $result->remarks_suggestions);
    }

    public function test_draft_with_no_visible_comments_skips_the_model(): void
    {
        Response::query()->update(['strengths_hidden' => true, 'suggestions_hidden' => true]);
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldNotReceive('make');
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        $result = app(RemarksService::class)->draft($this->result);

        $this->assertSame('none', $result->remarks_status);
        $this->assertNull($result->remarks_positive);
    }

    public function test_bedrock_failure_raises_and_leaves_the_result_untouched(): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converse')->andThrow(new \RuntimeException('throttled'));
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        try {
            app(RemarksService::class)->draft($this->result);
            $this->fail('expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
        $this->assertSame('none', $this->result->fresh()->remarks_status);
    }

    public function test_save_then_approve_flow(): void
    {
        $svc = app(RemarksService::class);

        $svc->save($this->result, 'Clear and engaging.', 'Add icebreakers.');
        $this->assertSame('draft', $this->result->fresh()->remarks_status);

        $svc->approve($this->result->fresh());
        $this->assertSame('approved', $this->result->fresh()->remarks_status);

        $svc->save($this->result->fresh(), 'Edited after approval.', null);
        $this->assertSame('draft', $this->result->fresh()->remarks_status);
    }

    public function test_approve_requires_some_remarks_text(): void
    {
        $this->expectException(\DomainException::class);
        app(RemarksService::class)->approve($this->result);
    }

    public function test_sheet_returns_rounded_item_and_section_means(): void
    {
        $sheet = app(ResultService::class)->sheet($this->result);

        $this->assertSame('Mary Ann Ganzon', $sheet['teacher']);
        $this->assertSame(4.0, $sheet['gwa']);
        $this->assertCount(6, $sheet['sections']);
        $this->assertCount(3, $sheet['sections'][0]['items']);
        $this->assertSame(4.0, $sheet['sections'][2]['items'][4]['mean']);
        $this->assertSame(5, $sheet['breakdown'][0]['respondents']);
    }

    public function test_review_endpoints_require_the_manage_permission_and_the_right_period(): void
    {
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);

        $this->actingAs($this->viewerWith([]))->getJson(route('cid.teacher-evaluations.results.show', [$this->period, $this->result]))->assertForbidden();
        $this->actingAs($cid)->getJson(route('cid.teacher-evaluations.results.show', [$this->period, $this->result]))
            ->assertOk()->assertJsonStructure(['sheet', 'comments' => ['strengths', 'suggestions'], 'remarks' => ['positive', 'suggestions', 'status'], 'small', 'released']);

        $other = $this->period();
        $this->actingAs($cid)->getJson(route('cid.teacher-evaluations.results.show', [$other, $this->result]))->assertNotFound();
    }

    public function test_moderate_endpoint_hides_a_comment(): void
    {
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $response = Response::where('strengths', 'Helpful')->first();

        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.results.comments', [$this->period, $this->result, $response]), [
            'field' => 'strengths', 'hidden' => true,
        ])->assertOk();

        $this->assertTrue((bool) $response->fresh()->strengths_hidden);
    }

    public function test_draft_endpoint_returns_502_when_the_model_is_unavailable(): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converse')->andThrow(new \RuntimeException('boom'));
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->postJson(route('cid.teacher-evaluations.results.remarks.draft', [$this->period, $this->result]))
            ->assertStatus(502);
    }
}
