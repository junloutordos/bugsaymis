<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Jobs\SendTeacherEvaluationRelease;
use App\Mail\TeacherEvaluationReleasedMail;
use App\Models\AuditLog;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReleaseTest extends TestCase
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
        $this->respondAll($g, 5, [['Funny', null], ['Clear', null]]);
        $this->respondAll($a, 3); // no comments at all
        $this->finalizePeriod($this->period);
    }

    private function resultOf(string $teacherName): Result
    {
        return Result::whereHas('teacher', fn ($q) => $q->where('name', $teacherName))->firstOrFail();
    }

    private function by()
    {
        return $this->employee();
    }

    public function test_release_marks_results_bumps_the_version_and_queues_one_job_per_teacher(): void
    {
        Bus::fake();
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $ganzon->update(['remarks_positive' => 'Clear.', 'remarks_status' => 'approved']);
        $by = $this->by();

        $out = app(ReleaseService::class)->release($this->period, Result::pluck('id')->all(), $by);

        $this->assertSame(2, $out['released']);
        $this->assertSame([], $out['blocked']);
        $this->assertSame(1, $ganzon->fresh()->release_version);
        $this->assertSame($by->id, (int) $ganzon->fresh()->released_by);
        Bus::assertDispatchedTimes(SendTeacherEvaluationRelease::class, 2);
    }

    public function test_results_with_visible_comments_need_approved_remarks(): void
    {
        Bus::fake();
        $svc = app(ReleaseService::class);
        $ganzon = $this->resultOf('Mary Ann Ganzon');

        $out = $svc->release($this->period, [$ganzon->id], $this->by());
        $this->assertSame(0, $out['released']);
        $this->assertArrayHasKey($ganzon->id, $out['blocked']);
        $this->assertNull($ganzon->fresh()->released_at);

        $ganzon->update(['remarks_positive' => 'Clear.', 'remarks_status' => 'approved']);
        $this->assertSame(1, $svc->release($this->period, [$ganzon->id], $this->by())['released']);
    }

    public function test_a_result_with_no_visible_comments_needs_no_remarks(): void
    {
        Bus::fake();

        $out = app(ReleaseService::class)->release($this->period, [$this->resultOf('Darrell Abando')->id], $this->by());

        $this->assertSame(1, $out['released']);
    }

    public function test_release_requires_a_finalized_period(): void
    {
        $this->period->update(['status' => 'closed']);

        $this->expectException(\DomainException::class);
        app(ReleaseService::class)->release($this->period, [$this->resultOf('Darrell Abando')->id], $this->by());
    }

    public function test_results_of_another_period_cannot_be_released_through_this_one(): void
    {
        Bus::fake();
        $other = Period::create([
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id,
            'name' => 'Other', 'status' => 'finalized',
        ]);

        $out = app(ReleaseService::class)->release($other, [$this->resultOf('Darrell Abando')->id], $this->by());

        $this->assertSame(0, $out['released']);
    }

    public function test_re_release_bumps_the_version_again(): void
    {
        Bus::fake();
        $abando = $this->resultOf('Darrell Abando');
        $svc = app(ReleaseService::class);

        $svc->release($this->period, [$abando->id], $this->by());
        $svc->release($this->period, [$abando->id], $this->by());

        $this->assertSame(2, $abando->fresh()->release_version);
        Bus::assertDispatchedTimes(SendTeacherEvaluationRelease::class, 2);
    }

    public function test_the_job_stores_the_pdf_notifies_in_app_and_emails_the_teacher(): void
    {
        Mail::fake();
        Storage::fake('s3');
        $abando = $this->resultOf('Darrell Abando');
        $abando->update(['released_at' => now(), 'release_version' => 1]);

        (new SendTeacherEvaluationRelease($this->period->id, $this->abando->id))->handle(app(\App\Services\TeacherEvaluation\ReportService::class));

        Storage::disk('s3')->assertExists("teacher-evaluations/{$this->period->id}/{$this->abando->id}/results-v1.pdf");
        Mail::assertSent(TeacherEvaluationReleasedMail::class, fn ($m) => $m->hasTo($this->abando->email));
        $this->assertSame(1, $this->abando->notifications()->count());
        $this->assertStringContainsString("/my-evaluations/{$this->period->id}", $this->abando->notifications()->first()->data['url']);
    }

    public function test_a_mail_failure_does_not_stop_the_in_app_notification(): void
    {
        Storage::fake('s3');
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $this->resultOf('Darrell Abando')->update(['released_at' => now(), 'release_version' => 1]);

        (new SendTeacherEvaluationRelease($this->period->id, $this->abando->id))->handle(app(\App\Services\TeacherEvaluation\ReportService::class));

        $this->assertSame(1, $this->abando->notifications()->count());
    }

    public function test_the_job_does_nothing_for_a_teacher_with_nothing_released(): void
    {
        Mail::fake();
        Storage::fake('s3');

        (new SendTeacherEvaluationRelease($this->period->id, $this->ganzon->id))->handle(app(\App\Services\TeacherEvaluation\ReportService::class));

        Mail::assertNothingSent();
        $this->assertSame(0, $this->ganzon->notifications()->count());
    }

    public function test_release_endpoint_requires_permission_audits_and_reports_blocked_results(): void
    {
        Bus::fake();
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $url = route('cid.teacher-evaluations.release', $this->period);

        $this->actingAs($this->viewerWith([]))->postJson($url, ['all' => true])->assertForbidden();

        $this->actingAs($cid)->postJson($url, ['all' => true])
            ->assertOk()->assertJsonPath('released', 1)->assertJsonPath("blocked.{$ganzon->id}", fn ($v) => is_string($v));
        $this->assertTrue(AuditLog::where('action', 'teacher_eval.release')->exists());
    }

    public function test_release_endpoint_validates_the_selection(): void
    {
        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->postJson(route('cid.teacher-evaluations.release', $this->period), [])
            ->assertStatus(422);
    }
}
