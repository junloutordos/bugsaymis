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
        [$by, $pin] = $this->readyChief();

        $out = app(ReleaseService::class)->release($this->period, Result::pluck('id')->all(), $by, $pin);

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

        $out = $this->releaseSigned($this->period, [$ganzon->id]);
        $this->assertSame(0, $out['released']);
        $this->assertArrayHasKey($ganzon->id, $out['blocked']);
        $this->assertNull($ganzon->fresh()->released_at);

        $ganzon->update(['remarks_positive' => 'Clear.', 'remarks_status' => 'approved']);
        $this->assertSame(1, $this->releaseSigned($this->period, [$ganzon->id])['released']);
    }

    public function test_a_result_with_no_visible_comments_needs_no_remarks(): void
    {
        Bus::fake();

        $out = $this->releaseSigned($this->period, [$this->resultOf('Darrell Abando')->id]);

        $this->assertSame(1, $out['released']);
    }

    public function test_release_requires_a_finalized_period(): void
    {
        $this->period->update(['status' => 'closed']);

        $this->expectException(\DomainException::class);
        $this->releaseSigned($this->period, [$this->resultOf('Darrell Abando')->id]);
    }

    public function test_results_of_another_period_cannot_be_released_through_this_one(): void
    {
        Bus::fake();
        $other = Period::create([
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id,
            'name' => 'Other', 'status' => 'finalized',
        ]);

        $out = $this->releaseSigned($other, [$this->resultOf('Darrell Abando')->id]);

        $this->assertSame(0, $out['released']);
    }

    public function test_re_release_bumps_the_version_again(): void
    {
        Bus::fake();
        $abando = $this->resultOf('Darrell Abando');
        $svc = app(ReleaseService::class);

        $this->releaseSigned($this->period, [$abando->id]);
        $this->releaseSigned($this->period, [$abando->id]);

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
        $this->failMail();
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
        [$cid, $pin] = $this->readyChief();
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $url = route('cid.teacher-evaluations.release', $this->period);

        $this->actingAs($this->viewerWith([]))->postJson($url, ['all' => true])->assertForbidden();

        $this->actingAs($cid)->postJson($url, ['all' => true, 'pin' => $pin])
            ->assertOk()->assertJsonPath('released', 1)->assertJsonPath("blocked.{$ganzon->id}", fn ($v) => is_string($v));
        $this->assertTrue(AuditLog::where('action', 'teacher_eval.release')->exists());
        $this->assertTrue(AuditLog::where('action', 'teacher_eval.release.signed')->exists());
    }

    public function test_release_endpoint_validates_the_selection(): void
    {
        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->postJson(route('cid.teacher-evaluations.release', $this->period), [])
            ->assertStatus(422);
    }

    private function failMail(): void
    {
        Mail::extend('failing', fn () => new class extends \Symfony\Component\Mailer\Transport\AbstractTransport {
            protected function doSend(\Symfony\Component\Mailer\SentMessage $message): void
            {
                throw new \RuntimeException('smtp down');
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        });
        config(['mail.mailers.failing' => ['transport' => 'failing'], 'mail.default' => 'failing']);
    }

    private function runTeacherJob(string $name): void
    {
        $this->resultOf($name)->update(['released_at' => now(), 'release_version' => 1]);
        $teacher = $name === 'Darrell Abando' ? $this->abando : $this->ganzon;
        (new SendTeacherEvaluationRelease($this->period->id, $teacher->id))->handle(app(\App\Services\TeacherEvaluation\ReportService::class));
    }

    public function test_teacher_job_logs_a_sent_delivery(): void
    {
        Mail::fake();
        Storage::fake('s3');

        $this->runTeacherJob('Darrell Abando');

        $row = \App\Models\TeacherEvaluation\Delivery::where('recipient_id', $this->abando->id)->firstOrFail();
        $this->assertSame(['teacher', 'sent', 1], [$row->kind, $row->email_status, $row->version]);
    }

    public function test_teacher_email_failure_logs_failed(): void
    {
        Storage::fake('s3');
        $this->failMail();

        $this->runTeacherJob('Darrell Abando');

        $row = \App\Models\TeacherEvaluation\Delivery::where('recipient_id', $this->abando->id)->firstOrFail();
        $this->assertSame('failed', $row->email_status);
        $this->assertStringContainsString('smtp down', $row->error);
    }

    public function test_teacher_email_mentions_the_academic_unit_head(): void
    {
        $mail = new TeacherEvaluationReleasedMail($this->period, $this->abando, '%PDF-x', 1, ['overall' => 3.0, 'subjects' => ['Biology 1']]);

        $this->assertStringContainsString('Academic Unit Head also receives', $mail->render());
    }

    public function test_teacher_email_shows_overall_mean_and_subjects(): void
    {
        $mail = new TeacherEvaluationReleasedMail($this->period, $this->abando, '%PDF-x', 1, ['overall' => 4.256, 'subjects' => ['Biology 1', 'Chemistry 2']]);
        $html = $mail->render();

        $this->assertStringContainsString('4.26', $html);
        $this->assertStringContainsString('Biology 1', $html);
        $this->assertStringContainsString('Chemistry 2', $html);
    }

    public function test_teacher_email_without_an_address_is_skipped(): void
    {
        Mail::fake();
        Storage::fake('s3');
        \DB::table('users')->where('id', $this->abando->id)->update(['email' => '']);

        $this->runTeacherJob('Darrell Abando');

        Mail::assertNothingSent();
        $this->assertSame('skipped', \App\Models\TeacherEvaluation\Delivery::where('recipient_id', $this->abando->id)->value('email_status'));
    }

    public function test_teacher_email_says_who_signed(): void
    {
        $mail = new TeacherEvaluationReleasedMail($this->period, $this->abando, '%PDF-x', 1, [
            'overall' => 4.0, 'subjects' => ['Biology 1'], 'signed_by' => 'Ana R. Cruz', 'signed_at' => 'Nov 18, 2026 · 9:00 AM',
        ]);

        $html = $mail->render();

        $this->assertStringContainsString('Signed by', $html);
        $this->assertStringContainsString('Ana R. Cruz', $html);
    }

    public function test_teacher_job_passes_the_signer_to_the_email(): void
    {
        Mail::fake();
        Storage::fake('s3');
        $this->releaseSigned($this->period, [$this->resultOf('Darrell Abando')->id]);
        Storage::fake('s3');

        (new SendTeacherEvaluationRelease($this->period->id, $this->abando->id))->handle(app(\App\Services\TeacherEvaluation\ReportService::class));

        Mail::assertSent(TeacherEvaluationReleasedMail::class, fn ($m) => ! empty($m->summary['signed_by']) && ! empty($m->summary['signed_at']));
    }
}
