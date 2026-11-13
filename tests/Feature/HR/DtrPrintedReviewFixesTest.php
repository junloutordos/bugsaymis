<?php

namespace Tests\Feature\HR;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\DocumentTypeRoutingStep;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\DtrSubmission;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentTracking\ApprovalFlowService;
use App\Services\DocumentTracking\ApprovalRoutingService;
use App\Services\DocumentTracking\DocumentMailer;
use App\Services\GoogleDriveService;
use App\Services\HR\DtrDocumentTypes;
use App\Services\HR\DtrPrintedSubmissionService;
use App\Services\HR\DtrSubmissionMonitor;
use App\Services\HR\DtrSubmissionReminderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Feature\DocumentTracking\BuildsApprovalChain;
use Tests\TestCase;

/** Findings from the whole-branch review of the printed-DTR (Phase 2) work. */
class DtrPrintedReviewFixesTest extends TestCase
{
    use BuildsApprovalChain;
    use RefreshDatabase;

    private User $hr;
    private User $head;
    private User $chief;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Carbon::setTestNow('2026-12-02 07:00:00');
        $this->hr = $this->holder('HR');
        $this->mock(GoogleDriveService::class, function ($m) {
            $m->shouldReceive('ensureDatedFolder')->andReturn('folder');
            $m->shouldReceive('uploadRaw')->andReturn(['file_id' => 'f', 'link' => 'l']);
        });

        [$filer, $this->chief] = $this->filerWithChief();
        $this->head = $this->user();
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
        $unit = AcademicUnit::create(['school_year_id' => $sy->id, 'code' => 'SCI', 'name' => 'Science', 'unit_type' => 'sst', 'head_user_id' => $this->head->id, 'is_active' => true]);
        DB::table('users')->where('id', $filer->id)->update(['academic_unit_id' => $unit->id, 'emp_category' => 'COS Teaching']);
        $this->employee = $filer->fresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pdf(int $extraBytes = 0): array
    {
        return ['name' => 'dtr.pdf', 'data_uri' => 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n" . str_repeat('x', $extraBytes))];
    }

    private function sub(string $from = '2026-11-01', string $to = '2026-11-15', string $status = 'submitted'): DtrSubmission
    {
        return DtrSubmission::create(['user_id' => $this->employee->id, 'group' => 'non_plantilla', 'date_from' => $from, 'date_to' => $to, 'status' => $status]);
    }

    private function file(DtrSubmission $s, array $scan = null, array $extras = []): Document
    {
        return app(DtrPrintedSubmissionService::class)->file($this->employee, $s, $scan ?? $this->pdf(), $extras);
    }

    private function row(): array
    {
        return app(DtrSubmissionMonitor::class)->rowsFor(collect([$this->employee]), null, Carbon::now())->first();
    }

    private function approve(Document $doc, User $by): void
    {
        $r = DocumentRouting::where('document_id', $doc->id)->where('receiver_id', $by->id)->whereIn('status', ['Pending', 'Received'])->firstOrFail();
        app(ApprovalFlowService::class)->decide($r, $by, 'approve', null, false);
    }

    // C1. A holder who clicked "Receive" still holds the DTR.
    public function test_a_received_but_undecided_routing_still_counts_as_held_and_stalls(): void
    {
        $doc = $this->file($this->sub());
        DocumentRouting::where('document_id', $doc->id)->where('status', 'Pending')->update(['status' => 'Received', 'due_at' => Carbon::now()->subDays(3)]);
        DB::table('notifications')->delete();

        $row = $this->row();
        $this->assertSame('with_unit_head', $row['printed_stage']);
        $this->assertSame($this->head->name, $row['printed_holder']);
        $this->assertSame(3, $row['printed_stalled_days']);

        app(DtrSubmissionReminderService::class)->run(Carbon::now());
        $this->assertSame(1, $this->head->notifications()->count());
        $this->assertSame(1, $this->hr->notifications()->count());
    }

    // I1. An older printed DTR is not hidden by a later period's submission.
    public function test_older_open_printed_dtr_stays_visible_until_it_is_completed(): void
    {
        $first = $this->sub('2026-11-01', '2026-11-15');
        $doc = $this->file($first);
        $second = $this->sub('2026-11-16', '2026-11-30');

        $row = $this->row();
        $this->assertSame($first->id, $row['printed_submission_id']);
        $this->assertSame('with_unit_head', $row['printed_stage']);

        $doc->update(['overall_status' => 'Completed']);
        $row = $this->row();
        $this->assertSame($second->id, $row['printed_submission_id']);
        $this->assertSame('not_filed', $row['printed_stage']);
    }

    // I2. A stale copy of the submission cannot file a second document.
    public function test_filing_twice_from_a_stale_copy_is_refused(): void
    {
        $s = $this->sub();
        $stale = DtrSubmission::find($s->id);
        $this->file($s);

        try {
            $this->file($stale);
            $this->fail('Expected the second filing to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('submission', $e->errors());
        }
        $this->assertSame(1, Document::count());
    }

    // I3. Combined upload size stays under what nginx will accept.
    public function test_combined_upload_over_the_limit_is_refused_even_when_each_file_is_allowed(): void
    {
        $big = $this->pdf(7 * 1024 * 1024);

        try {
            $this->file($this->sub(), $big, [$big, $big]);
            $this->fail('Expected the combined size to be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('14 MB', collect($e->errors())->flatten()->implode(' '));
        }
        $this->assertSame(0, Document::count());
    }

    // I4. The Campus Director, who may be a division chief and the only OCD holder, can still file.
    public function test_chief_who_is_the_only_ocd_holder_skips_the_ocd_step(): void
    {
        $this->chief->roles()->attach(Role::firstOrCreate(['name' => 'OCD'])->id);
        $step = new DocumentTypeRoutingStep(['receiver_mode' => 'filer_division_chief_or_ocd', 'step_kind' => 'approval']);

        $r = app(ApprovalRoutingService::class)->resolveStep($step, $this->chief->fresh());

        $this->assertTrue($r['skipped']);
        $this->assertNull($r['problem']);
    }

    // I6. Renaming a step label in the DTS admin must not change the stage.
    public function test_stage_survives_renamed_step_labels(): void
    {
        $doc = $this->file($this->sub());
        DocumentTypeRoutingStep::whereHas('documentType', fn ($q) => $q->whereIn('code', ['DTR-T', 'DTR-NT']))->update(['decision_label' => 'Something else']);
        DocumentRouting::where('document_id', $doc->id)->update(['step_label' => 'Something else']);

        $this->assertSame('with_unit_head', $this->row()['printed_stage']);
        $this->approve($doc, $this->head);
        $this->assertSame('with_division_chief', $this->row()['printed_stage']);
        $this->approve($doc, $this->chief);
        $this->assertSame('at_hr', $this->row()['printed_stage']);
    }

    // M1. The two DTR types are not offered in the general "new document" list.
    public function test_dtr_types_are_not_offered_in_the_general_filing_list(): void
    {
        app(DtrDocumentTypes::class)->ensure();
        \App\Models\DocumentType::create(['name' => 'Memo', 'code' => 'MEMO', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']);

        $this->actingAs($this->holder('Administrator'))->get(route('document-tracking.index'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('documentTypes', fn ($types) => collect($types)->pluck('code')->all() === ['MEMO']));
    }

    // M3. A failure queuing the email after filing must not turn a filed DTR into an error.
    public function test_mail_dispatch_failure_does_not_fail_the_filing(): void
    {
        $this->mock(DocumentMailer::class, fn ($m) => $m->shouldReceive('toRouting')->andThrow(new \RuntimeException('queue down')));

        $doc = $this->file($this->sub());

        $this->assertNotNull($doc->id);
        $this->assertSame(1, Document::count());
    }
}
