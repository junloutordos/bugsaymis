<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Mail\TeacherEvaluationFilingHrMail;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\Filing;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Services\TeacherEvaluation\FilingService;
use App\Services\TeacherEvaluation\IncompleteFilingException;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FilingTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private array $teachers;
    private $secretary;
    private $hr;
    private $hrInactive;
    private $notHr;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('s3');
        [$this->period, $this->teachers] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $this->secretary = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);
        $this->hr = $this->userWithRole('HR', ['cid.teacher-eval.view-filing']);
        $this->hrInactive = $this->userWithRole('HR', [], ['status' => 'inactive']);
        $this->notHr = $this->userWithRole('Faculty');
    }

    private function complete(int $teacherId): void
    {
        Conference::where('teacher_id', $teacherId)->update(['status' => 'held', 'held_at' => now()]);
        ImprovementPlan::where('teacher_id', $teacherId)->update(['status' => 'approved']);
    }

    public function test_checklist_lists_teachers_missing_a_conference_or_an_approved_plan(): void
    {
        $svc = app(FilingService::class);

        $check = $svc->checklist($this->period);
        $this->assertSame(2, $check['teachers']);
        $this->assertSame(2, $check['incomplete']);
        $this->assertCount(2, $check['conference_missing']);
        $this->assertCount(2, $check['plan_missing']);

        $this->complete($this->teachers[0]->id);
        Conference::where('teacher_id', $this->teachers[1]->id)->update(['status' => 'held']);

        $check = $svc->checklist($this->period);
        $this->assertSame(1, $check['incomplete']);
        $this->assertSame([], $check['conference_missing']);
        $this->assertSame(['Darrell Abando'], $check['plan_missing']);
    }

    public function test_filing_is_blocked_while_incomplete_unless_forced(): void
    {
        $svc = app(FilingService::class);

        try {
            $svc->file($this->period, $this->secretary);
            $this->fail('incomplete filing should be blocked');
        } catch (IncompleteFilingException $e) {
            $this->assertSame(2, $e->incomplete);
        }
        $this->assertSame(0, Filing::count());

        $filing = $svc->file($this->period, $this->secretary, force: true);

        $this->assertSame(2, $filing->incomplete_count);
        $this->assertSame('R-13-CID-206', $filing->file_code);
        $this->assertSame(1, $filing->version);
        Storage::disk('s3')->assertExists("teacher-evaluations/{$this->period->id}/filing/R-13-CID-206-v1.pdf");
        $this->assertStringStartsWith('%PDF', $svc->packetBytes($filing));
    }

    public function test_a_complete_period_files_without_force(): void
    {
        foreach ($this->teachers as $t) {
            $this->complete($t->id);
        }

        $filing = app(FilingService::class)->file($this->period, $this->secretary);

        $this->assertSame(0, $filing->incomplete_count);
    }

    public function test_only_active_hr_accounts_are_notified_in_app_and_by_email(): void
    {
        $filing = app(FilingService::class)->file($this->period, $this->secretary, force: true);

        $this->assertSame(1, $filing->hr_recipient_count);
        $this->assertNotNull($filing->hr_notified_at);
        $this->assertSame(1, $this->hr->notifications()->count());
        $this->assertSame(0, $this->hrInactive->notifications()->count());
        $this->assertSame(0, $this->notHr->notifications()->count());
        Mail::assertSent(TeacherEvaluationFilingHrMail::class, 1);
        Mail::assertSent(TeacherEvaluationFilingHrMail::class, fn ($m) => $m->hasTo($this->hr->email));
    }

    public function test_filing_still_succeeds_when_there_is_no_hr_account(): void
    {
        DB::table('users')->where('id', $this->hr->id)->update(['status' => 'inactive']);

        $filing = app(FilingService::class)->file($this->period, $this->secretary, force: true);

        $this->assertSame(0, $filing->hr_recipient_count);
        $this->assertNull($filing->hr_notified_at);
        Mail::assertNothingSent();
    }

    public function test_refiling_bumps_the_version_and_notifies_hr_again(): void
    {
        $svc = app(FilingService::class);
        $svc->file($this->period, $this->secretary, force: true);

        $second = $svc->file($this->period, $this->secretary, force: true);

        $this->assertSame(2, $second->version);
        $this->assertSame(1, Filing::count());
        Storage::disk('s3')->assertExists("teacher-evaluations/{$this->period->id}/filing/R-13-CID-206-v2.pdf");
        $this->assertSame(2, $this->hr->notifications()->count());
    }

    public function test_filing_needs_a_finalized_period_with_results(): void
    {
        $this->period->update(['status' => 'closed']);
        try {
            app(FilingService::class)->file($this->period, $this->secretary, force: true);
            $this->fail('a closed period cannot be filed');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Finalize', $e->getMessage());
        }

        $empty = $this->period();
        $empty->update(['status' => 'finalized']);
        $this->expectException(\DomainException::class);
        app(FilingService::class)->file($empty, $this->secretary, force: true);
    }

    public function test_the_packet_never_carries_conference_notes_or_the_teachers_comment(): void
    {
        Conference::where('teacher_id', $this->teachers[0]->id)->update([
            'status' => 'held', 'held_at' => now(), 'notes' => 'TOPSECRET-NOTES', 'teacher_comment' => 'PRIVATE-COMMENT', 'teacher_ack_at' => now(),
        ]);

        $data = app(ReportService::class)->followUpData($this->period);
        $json = json_encode($data);
        $this->assertStringNotContainsString('TOPSECRET-NOTES', $json);
        $this->assertStringNotContainsString('PRIVATE-COMMENT', $json);

        foreach ($data['rows'] as $row) {
            $html = view('teacher-evaluation.pdf.filing_teacher', ['d' => $row])->render();
            $this->assertStringNotContainsString('TOPSECRET-NOTES', $html);
            $this->assertStringNotContainsString('PRIVATE-COMMENT', $html);
        }
        $this->assertStringStartsWith('%PDF', app(ReportService::class)->filingPacketPdf($this->period));
    }

    public function test_a_valid_signed_scan_is_stored_and_replaced_cleanly(): void
    {
        $svc = app(FilingService::class);
        $filing = $svc->file($this->period, $this->secretary, force: true);
        $png = 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nfake");

        $filing = $svc->uploadScan($filing, $png, $this->secretary);
        $first = $filing->scan_s3_key;
        $this->assertStringEndsWith('.png', $first);
        Storage::disk('s3')->assertExists($first);
        $this->assertNotNull($svc->scanBytes($filing));

        $filing = $svc->uploadScan($filing, 'data:application/pdf;base64,'.base64_encode('%PDF-1.4 fake'), $this->secretary);
        $this->assertStringEndsWith('.pdf', $filing->scan_s3_key);
        Storage::disk('s3')->assertMissing($first);
    }

    public function test_a_bad_scan_is_rejected(): void
    {
        $svc = app(FilingService::class);
        $filing = $svc->file($this->period, $this->secretary, force: true);

        foreach ([
            'data:text/html;base64,'.base64_encode('<script>'),     // wrong mime
            'data:image/png;base64,@@@not-base64@@@',              // not base64
            'plain text',                                          // not a data URI
            'data:image/png;base64,'.base64_encode(str_repeat('a', 10 * 1024 * 1024 + 1)), // over 10 MB
        ] as $bad) {
            try {
                $svc->uploadScan($filing, $bad, $this->secretary);
                $this->fail('bad scan accepted');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($filing->fresh()->scan_s3_key);
    }
}
