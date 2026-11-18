<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Jobs\SendTeacherEvaluationRelease;
use App\Jobs\SendUnitHeadEvaluationRelease;
use App\Mail\TeacherEvaluationReleasedMail;
use App\Mail\TeacherEvaluationUnitReleasedMail;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Delivery;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReleaseService;
use App\Services\TeacherEvaluation\ReportService;
use App\Models\User;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class UnitHeadReleaseTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private function unit(User $head, string $name): AcademicUnit
    {
        return AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'U'.uniqid(), 'name' => $name,
            'unit_type' => 'junior_high', 'head_user_id' => $head->id, 'is_active' => true,
        ]);
    }

    private function place(array $teachers, AcademicUnit $unit): void
    {
        DB::table('users')->whereIn('id', collect($teachers)->pluck('id')->all())->update(['academic_unit_id' => $unit->id]);
    }

    public function test_groups_teachers_by_their_unit_head(): void
    {
        $this->sy();
        $headA = $this->userWithRole('AUH', [], ['name' => 'Head A']);
        $headB = $this->userWithRole('AUH', [], ['name' => 'Head B']);
        $a1 = $this->teacher('Teacher A1');
        $a2 = $this->teacher('Teacher A2');
        $b1 = $this->teacher('Teacher B1');
        $this->place([$a1, $a2], $this->unit($headA, 'Unit A'));
        $this->place([$b1], $this->unit($headB, 'Unit B'));

        $map = app(UnitResolver::class)->headsFor([$a1->id, $a2->id, $b1->id]);

        $this->assertEqualsCanonicalizing([$a1->id, $a2->id], $map[$headA->id]);
        $this->assertSame([$b1->id], $map[$headB->id]);
        $this->assertCount(2, $map);
    }

    public function test_unassigned_teacher_maps_to_cid_chief(): void
    {
        $this->sy();
        $chief = $this->userWithRole('CID Chief', [], ['name' => 'Chief']);
        $loner = $this->teacher('Loner');

        $map = app(UnitResolver::class)->headsFor([$loner->id]);

        $this->assertSame([$loner->id], $map[$chief->id]);
    }

    public function test_inactive_head_falls_back_to_cid_chief(): void
    {
        $this->sy();
        $chief = $this->userWithRole('CID Chief', [], ['name' => 'Chief']);
        $gone = $this->userWithRole('AUH', [], ['name' => 'Gone', 'status' => 'inactive']);
        $t = $this->teacher('Teacher X');
        $this->place([$t], $this->unit($gone, 'Unit Gone'));

        $map = app(UnitResolver::class)->headsFor([$t->id]);

        $this->assertSame([$t->id], $map[$chief->id]);
        $this->assertArrayNotHasKey($gone->id, $map);
    }

    public function test_head_of_two_units_is_one_key(): void
    {
        $this->sy();
        $head = $this->userWithRole('AUH', [], ['name' => 'Double Head']);
        $t1 = $this->teacher('Teacher One');
        $t2 = $this->teacher('Teacher Two');
        $this->place([$t1], $this->unit($head, 'Unit One'));
        $this->place([$t2], $this->unit($head, 'Unit Two'));

        $map = app(UnitResolver::class)->headsFor([$t1->id, $t2->id]);

        $this->assertCount(1, $map);
        $this->assertEqualsCanonicalizing([$t1->id, $t2->id], $map[$head->id]);
    }

    /** Two units, two teachers each side; everything finalized but NOT released. */
    private function twoUnits(): array
    {
        [$t1, $s1] = $this->classFor('Teacher One', 'Subject One', 3);
        [$t2, $s2] = $this->classFor('Teacher Two', 'Subject Two', 3);
        [$t3, $s3] = $this->classFor('Teacher Three', 'Subject Three', 3);
        $period = $this->openedPeriod();
        foreach ([$s1, $s2, $s3] as $ids) {
            $this->respondAll($ids, 4);
        }
        $this->finalizePeriod($period);
        $headA = $this->userWithRole('AUH', [], ['name' => 'Head A']);
        $headB = $this->userWithRole('AUH', [], ['name' => 'Head B']);
        $this->place([$t1, $t2], $this->unit($headA, 'Unit A'));
        $this->place([$t3], $this->unit($headB, 'Unit B'));

        return [$period, [$t1, $t2, $t3], $headA, $headB];
    }

    private function releaseAll($period): void
    {
        Result::where('period_id', $period->id)->update(['released_at' => now(), 'release_version' => 1]);
    }

    public function test_release_queues_one_unit_head_job_per_head(): void
    {
        Bus::fake();
        [$period, , $headA, $headB] = $this->twoUnits();

        $this->releaseSigned($period, Result::pluck('id')->all());

        Bus::assertDispatchedTimes(SendUnitHeadEvaluationRelease::class, 2);
        Bus::assertDispatched(SendUnitHeadEvaluationRelease::class, fn ($j) => $j->headId === $headA->id);
        Bus::assertDispatched(SendUnitHeadEvaluationRelease::class, fn ($j) => $j->headId === $headB->id);
        Bus::assertDispatchedTimes(SendTeacherEvaluationRelease::class, 3);
    }

    public function test_unit_job_notifies_in_app_and_emails_with_a_pdf_scoped_to_the_unit(): void
    {
        Mail::fake();
        Storage::fake('s3');
        [$period, , $headA] = $this->twoUnits();
        $this->releaseAll($period);

        (new SendUnitHeadEvaluationRelease($period->id, $headA->id))->handle(app(ReportService::class));

        Storage::disk('s3')->assertExists("teacher-evaluations/{$period->id}/unit/{$headA->id}/unit-summary-v1.pdf");
        Mail::assertSent(TeacherEvaluationUnitReleasedMail::class, fn ($m) => $m->hasTo($headA->email)
            && $m->stats['teachers'] === 2 && $m->stats['results'] === 2 && $m->stats['unit_names'] === ['Unit A']);
        $this->assertSame(1, $headA->notifications()->count());
        $this->assertStringContainsString("/unit-evaluations/{$period->id}", $headA->notifications()->first()->data['url']);
    }

    public function test_unit_mail_attaches_a_pdf_and_marks_updates_in_the_subject(): void
    {
        [$period, , $headA] = $this->twoUnits();
        $stats = ['unit_names' => ['Unit A'], 'teachers' => 2, 'results' => 2, 'mean' => 4.0, 'below_threshold' => 0];

        $v1 = (new TeacherEvaluationUnitReleasedMail($period, $headA, '%PDF-fake', 1, $stats))->build();
        $v2 = (new TeacherEvaluationUnitReleasedMail($period, $headA, '%PDF-fake', 2, $stats))->build();

        $this->assertStringStartsWith('%PDF', $v1->rawAttachments[0]['data']);
        $this->assertStringNotContainsString('Updated', $v1->subject);
        $this->assertStringContainsString('Updated – version 2', $v2->subject);
    }

    public function test_unit_job_logs_a_sent_delivery(): void
    {
        Mail::fake();
        Storage::fake('s3');
        [$period, , $headA] = $this->twoUnits();
        $this->releaseAll($period);

        (new SendUnitHeadEvaluationRelease($period->id, $headA->id))->handle(app(ReportService::class));

        $row = Delivery::where('recipient_id', $headA->id)->firstOrFail();
        $this->assertSame('unit_head', $row->kind);
        $this->assertSame('sent', $row->email_status);
        $this->assertSame(1, $row->version);
    }

    public function test_an_email_failure_is_logged_as_failed_and_does_not_throw(): void
    {
        Storage::fake('s3');
        [$period, , $headA] = $this->twoUnits();
        $this->releaseAll($period);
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

        (new SendUnitHeadEvaluationRelease($period->id, $headA->id))->handle(app(ReportService::class));

        $this->assertSame(1, $headA->notifications()->count());
        $row = Delivery::where('recipient_id', $headA->id)->firstOrFail();
        $this->assertSame('failed', $row->email_status);
        $this->assertStringContainsString('smtp down', $row->error);
    }

    public function test_a_head_without_an_email_is_skipped_but_still_notified_in_app(): void
    {
        Mail::fake();
        Storage::fake('s3');
        [$period, , $headA] = $this->twoUnits();
        $this->releaseAll($period);
        DB::table('users')->where('id', $headA->id)->update(['email' => '']);

        (new SendUnitHeadEvaluationRelease($period->id, $headA->id))->handle(app(ReportService::class));

        Mail::assertNothingSent();
        $this->assertSame(1, $headA->notifications()->count());
        $this->assertSame('skipped', Delivery::where('recipient_id', $headA->id)->value('email_status'));
    }

    public function test_a_second_release_stores_a_new_version_and_logs_it_separately(): void
    {
        Mail::fake();
        Storage::fake('s3');
        [$period, , $headA] = $this->twoUnits();
        $this->releaseAll($period);
        $job = new SendUnitHeadEvaluationRelease($period->id, $headA->id);
        $job->handle(app(ReportService::class));
        Result::where('period_id', $period->id)->update(['release_version' => 2]);

        $job->handle(app(ReportService::class));

        Storage::disk('s3')->assertExists("teacher-evaluations/{$period->id}/unit/{$headA->id}/unit-summary-v2.pdf");
        $this->assertSame([1, 2], Delivery::where('recipient_id', $headA->id)->orderBy('version')->pluck('version')->all());
    }

    public function test_a_head_who_is_also_a_teacher_gets_both_messages(): void
    {
        Mail::fake();
        Storage::fake('s3');
        [$head, $hs] = $this->classFor('Head Teacher', 'Subject H', 3);
        [$other, $os] = $this->classFor('Other Teacher', 'Subject O', 3);
        $period = $this->openedPeriod();
        $this->respondAll($hs, 4);
        $this->respondAll($os, 4);
        $this->finalizePeriod($period);
        $this->place([$head, $other], $this->unit($head, 'Head Unit'));
        $this->releaseAll($period);

        (new SendTeacherEvaluationRelease($period->id, $head->id))->handle(app(ReportService::class));
        (new SendUnitHeadEvaluationRelease($period->id, $head->id))->handle(app(ReportService::class));

        Mail::assertSent(TeacherEvaluationReleasedMail::class, 1);
        Mail::assertSent(TeacherEvaluationUnitReleasedMail::class, fn ($m) => $m->stats['teachers'] === 2);
        $this->assertSame(2, $head->notifications()->count());
    }

    public function test_the_unit_job_never_asks_for_the_comments_annex(): void
    {
        Storage::fake('s3');
        Mail::fake();
        [$period, , $headA] = $this->twoUnits();
        $this->releaseAll($period);
        $reports = \Mockery::mock(ReportService::class, [
            app(\App\Services\TeacherEvaluation\ResultService::class), app(\App\Services\TeacherEvaluation\ModerationService::class),
            app(\App\Services\TeacherEvaluation\ScoringService::class), app(UnitResolver::class), app(\App\Services\TeacherEvaluation\MonitoringService::class),
        ])->makePartial();
        $reports->shouldReceive('consolidatedPdf')->once()->with(\Mockery::any(), null, true, false, \Mockery::type('array'))->andReturn('%PDF-x');

        (new SendUnitHeadEvaluationRelease($period->id, $headA->id))->handle($reports);

        $this->addToAssertionCount(1);
    }

    public function test_each_release_allocates_a_new_notice_version_and_a_queued_row(): void
    {
        Bus::fake();
        [$period, [$t1, $t2], $headA] = $this->twoUnits();
        $svc = app(ReleaseService::class);

        $this->releaseSigned($period, [Result::where('teacher_id', $t1->id)->value('id')]);
        $this->releaseSigned($period, [Result::where('teacher_id', $t2->id)->value('id')]);

        $rows = Delivery::where('recipient_id', $headA->id)->where('kind', 'unit_head')->orderBy('version')->get();
        $this->assertSame([1, 2], $rows->pluck('version')->all());
        $this->assertSame(['queued', 'queued'], $rows->pluck('email_status')->all());
        Bus::assertDispatched(SendUnitHeadEvaluationRelease::class, fn ($j) => $j->headId === $headA->id && $j->version === 2);
    }

    public function test_a_job_that_dies_marks_its_row_failed(): void
    {
        [$period, , $headA] = $this->twoUnits();
        app(\App\Services\TeacherEvaluation\DeliveryLog::class)->record($period->id, $headA->id, 'unit_head', 1, 'queued');

        (new SendUnitHeadEvaluationRelease($period->id, $headA->id, 1))->failed(new \RuntimeException('s3 down'));

        $row = Delivery::where('recipient_id', $headA->id)->firstOrFail();
        $this->assertSame('failed', $row->email_status);
        $this->assertStringContainsString('s3 down', $row->error);
    }

    public function test_a_retry_after_a_successful_send_does_nothing_twice(): void
    {
        Mail::fake();
        Storage::fake('s3');
        [$period, , $headA] = $this->twoUnits();
        $this->releaseAll($period);
        $job = new SendUnitHeadEvaluationRelease($period->id, $headA->id, 1);

        $job->handle(app(ReportService::class));
        $job->handle(app(ReportService::class));

        Mail::assertSent(TeacherEvaluationUnitReleasedMail::class, 1);
        $this->assertSame(1, $headA->notifications()->count());
    }

    public function test_the_cid_chief_fallback_notice_links_to_the_cid_results_not_the_empty_unit_page(): void
    {
        Mail::fake();
        Storage::fake('s3');
        $this->sy();
        $chief = $this->userWithRole('CID Chief', [], ['name' => 'Chief']);
        [$loner, $ids] = $this->classFor('Loner Teacher', 'Subject L', 3);
        $period = $this->openedPeriod();
        $this->respondAll($ids, 4);
        $this->finalizePeriod($period);
        $this->releaseAll($period);

        (new SendUnitHeadEvaluationRelease($period->id, $chief->id))->handle(app(ReportService::class));

        $this->assertStringContainsString("/cid/teacher-evaluations/{$period->id}", $chief->notifications()->first()->data['url']);
        Mail::assertSent(TeacherEvaluationUnitReleasedMail::class, fn ($m) => str_contains($m->build()->viewData['url'], '/cid/teacher-evaluations/'));
    }

    public function test_a_job_with_nothing_to_send_marks_its_row_skipped(): void
    {
        Mail::fake();
        [$period, , $headA] = $this->twoUnits(); // nothing released
        app(\App\Services\TeacherEvaluation\DeliveryLog::class)->record($period->id, $headA->id, 'unit_head', 1, 'queued');

        (new SendUnitHeadEvaluationRelease($period->id, $headA->id, 1))->handle(app(ReportService::class));

        $this->assertSame('skipped', Delivery::where('recipient_id', $headA->id)->value('email_status'));
        Mail::assertNothingSent();
    }

    public function test_unit_email_says_who_signed(): void
    {
        [$period, , $headA] = $this->twoUnits();
        $stats = ['unit_names' => ['Unit A'], 'teachers' => 2, 'results' => 2, 'mean' => 4.0, 'below_threshold' => 0,
            'signed_by' => 'Ana R. Cruz', 'signed_at' => 'Nov 18, 2026 · 9:00 AM'];

        $html = (new TeacherEvaluationUnitReleasedMail($period, $headA, '%PDF-x', 1, $stats))->render();

        $this->assertStringContainsString('Signed by', $html);
        $this->assertStringContainsString('Ana R. Cruz', $html);
    }

    public function test_unit_stats_carry_the_signer_of_the_release(): void
    {
        Bus::fake();
        [$period, [$t1], $headA] = $this->twoUnits();
        $this->releaseSigned($period, Result::pluck('id')->all());

        $stats = app(ReportService::class)->unitReleaseStats($period, [$t1->id]);

        $this->assertNotEmpty($stats['signed_by']);
        $this->assertNotEmpty($stats['signed_at']);
    }
}
