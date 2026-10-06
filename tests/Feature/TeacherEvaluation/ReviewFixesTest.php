<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\TeacherEvaluation\ModerationService;
use App\Services\TeacherEvaluation\ReleaseService;
use App\Services\TeacherEvaluation\RemarksService;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

/** Whole-branch review fixes: what a teacher/AUH can see, and comment anonymity. */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $ganzon;
    private $abando;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [$this->abando, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5, [['Funny', 'More icebreakers'], ['Clear', null], ['Helpful', null], ['Kind', null], ['Fair', null]]);
        $this->respondAll($a, 3, [['Secret strength', 'Secret suggestion'], ['Another', null]]);
        $this->finalizePeriod($this->period);
    }

    private function resultOf(string $teacherName): Result
    {
        return Result::whereHas('teacher', fn ($q) => $q->where('name', $teacherName))->firstOrFail();
    }

    private function releaseAll(): void
    {
        Bus::fake();
        app(ReleaseService::class)->release($this->period, Result::pluck('id')->all(), $this->employee());
    }

    public function test_a_small_class_with_comments_is_releasable_without_remarks_and_never_drafts(): void
    {
        $abando = $this->resultOf('Darrell Abando');
        $this->assertFalse($abando->comments_visible_to_teacher);
        $this->assertFalse(app(ReleaseService::class)->needsRemarks($abando));

        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldNotReceive('make');
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        $this->assertSame('none', app(RemarksService::class)->draft($abando)->remarks_status);
    }

    public function test_approved_remarks_on_a_small_class_never_reach_the_teacher_or_auh(): void
    {
        $this->resultOf('Darrell Abando')->update(['remarks_positive' => 'Secret paraphrase', 'remarks_status' => 'approved']);
        $this->releaseAll();
        $svc = app(ReportService::class);

        $this->assertNull($svc->resultSheetData($this->resultOf('Darrell Abando'), true)['remarks']);
        $this->assertSame([], $svc->teacherSummaryData($this->period, $this->abando, true)['remarks']);
        $row = collect($svc->consolidatedData($this->period, null, true)['units'])->flatMap(fn ($u) => $u['rows'])->firstWhere('teacher', 'Darrell Abando');
        $this->assertNotNull($row);
        $this->assertNull($row['positive']);
    }

    public function test_comment_handles_are_opaque_and_unlinkable(): void
    {
        $svc = app(ModerationService::class);
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $c = $svc->comments($ganzon);

        foreach (['strengths', 'suggestions'] as $field) {
            foreach ($c[$field] as $row) {
                $this->assertSame(['handle', 'text', 'hidden'], array_keys($row));
                $this->assertFalse(is_numeric($row['handle']));
            }
        }
        $strength = collect($c['strengths'])->firstWhere('text', 'Funny')['handle'];
        $suggestion = collect($c['suggestions'])->firstWhere('text', 'More icebreakers')['handle'];
        $this->assertNotSame($strength, $suggestion); // same student, unrelated handles
        $this->assertSame($strength, collect($svc->comments($ganzon)['strengths'])->firstWhere('text', 'Funny')['handle']); // stable

        $svc->setHidden($ganzon, $strength, 'strengths', true, $this->employee());
        $this->assertTrue(collect($svc->comments($ganzon)['strengths'])->firstWhere('text', 'Funny')['hidden']);

        $this->expectException(ModelNotFoundException::class);
        $svc->setHidden($ganzon, 'bogus', 'strengths', true, $this->employee());
    }

    public function test_teachers_see_the_release_snapshot_not_later_edits(): void
    {
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $remarks = app(RemarksService::class);
        $remarks->save($ganzon, 'Remarks v1', null);
        $remarks->approve($ganzon->fresh());
        $this->releaseAll();
        $svc = app(ReportService::class);

        $before = $svc->resultSheetData($ganzon->fresh(), true);
        $this->assertContains('Funny', $before['comments']['strengths']);
        $this->assertSame('Remarks v1', $before['remarks']['positive']);

        // The CID keeps editing after release.
        $handle = collect(app(ModerationService::class)->comments($ganzon)['strengths'])->firstWhere('text', 'Funny')['handle'];
        app(ModerationService::class)->setHidden($ganzon, $handle, 'strengths', true, $this->employee());
        $remarks->save($ganzon->fresh(), 'Remarks v2', null);

        $after = $svc->resultSheetData($ganzon->fresh(), true);
        $this->assertContains('Funny', $after['comments']['strengths']);
        $this->assertSame('Remarks v1', $after['remarks']['positive']);
        $this->assertNotContains('Funny', $svc->resultSheetData($ganzon->fresh(), false)['comments']['strengths']); // CID's own view is live

        // A re-release publishes the edits.
        $remarks->approve($ganzon->fresh());
        app(ReleaseService::class)->release($this->period, [$ganzon->id], $this->employee());
        $again = $svc->resultSheetData($ganzon->fresh(), true);
        $this->assertNotContains('Funny', $again['comments']['strengths']);
        $this->assertSame('Remarks v2', $again['remarks']['positive']);
    }

    public function test_teacher_payload_carries_no_section_breakdown(): void
    {
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $svc = app(ReportService::class);

        $this->assertArrayNotHasKey('breakdown', $svc->resultSheetData($ganzon, true));
        $this->assertArrayHasKey('breakdown', $svc->resultSheetData($ganzon, false));
    }
}
