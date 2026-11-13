<?php

namespace Tests\Feature\HR;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\DtrSubmission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentTracking\ApprovalFlowService;
use App\Services\GoogleDriveService;
use App\Services\HR\DtrPrintedSubmissionService;
use App\Services\HR\DtrSubmissionMonitor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\DocumentTracking\BuildsApprovalChain;
use Tests\TestCase;

class DtrPrintedMonitorTest extends TestCase
{
    use BuildsApprovalChain;
    use RefreshDatabase;

    private User $hrUser;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->hrUser = $this->holder('HR');
        $p = Permission::firstOrCreate(['name' => 'hr.dtr.view'], ['module' => 'DTR', 'description' => 'v']);
        $role = Role::create(['name' => 'Viewer_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $this->hrUser->roles()->attach($role->id);
        $this->hrUser = $this->hrUser->fresh();

        $this->mock(GoogleDriveService::class, function ($m) {
            $m->shouldReceive('ensureDatedFolder')->andReturn('folder');
            $m->shouldReceive('uploadRaw')->andReturn(['file_id' => 'f', 'link' => 'l']);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pdf(): array
    {
        return ['name' => 'dtr.pdf', 'data_uri' => 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n% dtr")];
    }

    private function sub(User $u, array $over = []): DtrSubmission
    {
        return DtrSubmission::create($over + [
            'user_id' => $u->id, 'group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-15', 'status' => 'submitted',
        ]);
    }

    private function row(User $u): ?array
    {
        return app(DtrSubmissionMonitor::class)->rows($this->hrUser, null, Carbon::now())->firstWhere('user_id', $u->id);
    }

    private function teacher(): array
    {
        [$filer, $chief] = $this->filerWithChief();
        $head = $this->user();
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
        $unit = AcademicUnit::create(['school_year_id' => $sy->id, 'code' => 'SCI', 'name' => 'Science', 'unit_type' => 'sst', 'head_user_id' => $head->id, 'is_active' => true]);
        DB::table('users')->where('id', $filer->id)->update(['academic_unit_id' => $unit->id, 'emp_category' => 'COS Teaching']);

        return [$filer->fresh(), $head, $chief];
    }

    private function approveCurrent(Document $doc, User $by): void
    {
        $routing = DocumentRouting::where('document_id', $doc->id)->where('receiver_id', $by->id)->whereIn('status', ['Pending', 'Received'])->firstOrFail();
        app(ApprovalFlowService::class)->decide($routing, $by, 'approve', null, false);
    }

    public function test_stage_follows_the_teaching_chain_to_completion(): void
    {
        [$filer, $head, $chief] = $this->teacher();
        $s = $this->sub($filer);
        $this->assertSame('not_filed', $this->row($filer)['printed_stage']);

        $doc = app(DtrPrintedSubmissionService::class)->file($filer, $s, $this->pdf());
        $r = $this->row($filer);
        $this->assertSame('with_unit_head', $r['printed_stage']);
        $this->assertSame($head->name, $r['printed_holder']);
        $this->assertSame($doc->tracking_no, $r['printed_tracking_no']);
        $this->assertSame($s->id, $r['printed_submission_id']);

        $this->approveCurrent($doc, $head);
        $this->assertSame('with_division_chief', $this->row($filer)['printed_stage']);

        $this->approveCurrent($doc, $chief);
        $r = $this->row($filer);
        $this->assertSame('at_hr', $r['printed_stage']);

        $this->approveCurrent($doc, $this->hrUser);
        $this->assertSame('completed', $this->row($filer)['printed_stage']);
    }

    public function test_chief_filer_shows_with_ocd_and_returned_rejected_statuses(): void
    {
        [, $chief] = $this->filerWithChief();
        DB::table('users')->where('id', $chief->id)->update(['emp_category' => 'Plantilla Non-Teaching']);
        $ocd = $this->holder('OCD');
        $chief = $chief->fresh();
        $doc = app(DtrPrintedSubmissionService::class)->file($chief, $this->sub($chief, ['group' => 'plantilla']), $this->pdf());

        $this->assertSame('with_ocd', $this->row($chief)['printed_stage']);
        $this->assertSame($ocd->name, $this->row($chief)['printed_holder']);

        $doc->update(['overall_status' => 'Returned']);
        $this->assertSame('returned', $this->row($chief)['printed_stage']);
        $doc->update(['overall_status' => 'Rejected']);
        $this->assertSame('rejected', $this->row($chief)['printed_stage']);
    }

    public function test_stalled_days_and_receipt_fields_are_reported(): void
    {
        [$filer] = $this->teacher();
        $s = $this->sub($filer);
        $doc = app(DtrPrintedSubmissionService::class)->file($filer, $s, $this->pdf());
        DocumentRouting::where('document_id', $doc->id)->where('status', 'Pending')->update(['due_at' => Carbon::now()->subDays(3)]);
        $s->update(['printed_received_at' => '2026-12-01 09:30:00', 'printed_attachments_complete' => true]);

        $r = $this->row($filer);

        $this->assertSame(3, $r['printed_stalled_days']);
        $this->assertSame('2026-12-01 09:30:00', $r['printed_received_at']);
        $this->assertTrue($r['printed_attachments_complete']);
    }

    public function test_no_submission_means_no_printed_stage(): void
    {
        $e = $this->user(['emp_category' => 'COS Non Teaching']);

        $this->assertNull($this->row($e)['printed_stage']);
    }

    public function test_query_count_does_not_grow_with_the_number_of_employees(): void
    {
        $type = DocumentType::create(['name' => 'T', 'code' => 'TT', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']);
        $make = function (int $n) use ($type) {
            for ($i = 0; $i < $n; $i++) {
                $e = $this->user(['emp_category' => 'COS Non Teaching']);
                $doc = Document::create(['tracking_no' => 'DOC-' . uniqid(), 'document_type_id' => $type->id, 'subject' => 's', 'priority' => 'Normal',
                    'urgency' => 'Normal', 'origin_type' => 'internal', 'created_by' => $e->id, 'overall_status' => 'In-Transit']);
                DocumentRouting::create(['document_id' => $doc->id, 'sequence' => 1, 'sender_id' => $e->id, 'receiver_id' => $this->hrUser->id,
                    'status' => 'Pending', 'step_kind' => 'approval', 'step_label' => 'Approve', 'due_at' => now()->addDay()]);
                $this->sub($e, ['document_id' => $doc->id]);
            }
        };
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(DtrSubmissionMonitor::class)->rows($this->hrUser, null, Carbon::now());

            return count(DB::getQueryLog());
        };

        $make(3);
        $count(); // warm-up: permission lookups for the viewer are cached after the first call
        $small = $count();
        $make(9);
        $large = $count();

        $this->assertSame($small, $large, "queries grew from {$small} to {$large}");
    }
}
