<?php

namespace Tests\Feature\HR;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\DtrSubmission;
use App\Models\User;
use App\Services\GoogleDriveService;
use App\Services\HR\DtrPrintedSubmissionService;
use App\Services\HR\DtrSubmissionReminderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\DocumentTracking\BuildsApprovalChain;
use Tests\TestCase;

class DtrPrintedStallTest extends TestCase
{
    use BuildsApprovalChain;
    use RefreshDatabase;

    private User $hr;
    private User $head;
    private User $employee;
    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake(); // notifications are queued, so the queue itself must run for them to be stored
        Carbon::setTestNow('2026-12-02 07:00:00');
        $this->hr = $this->holder('HR');
        $this->mock(GoogleDriveService::class, function ($m) {
            $m->shouldReceive('ensureDatedFolder')->andReturn('folder');
            $m->shouldReceive('uploadRaw')->andReturn(['file_id' => 'f', 'link' => 'l']);
        });

        [$filer] = $this->filerWithChief();
        $this->head = $this->user();
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
        $unit = AcademicUnit::create(['school_year_id' => $sy->id, 'code' => 'SCI', 'name' => 'Science', 'unit_type' => 'sst', 'head_user_id' => $this->head->id, 'is_active' => true]);
        DB::table('users')->where('id', $filer->id)->update(['academic_unit_id' => $unit->id, 'emp_category' => 'COS Teaching']);
        $this->employee = $filer->fresh();

        $sub = DtrSubmission::create(['user_id' => $this->employee->id, 'group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-12-01', 'status' => 'submitted']);
        $this->doc = app(DtrPrintedSubmissionService::class)->file($this->employee, $sub, [
            'name' => 'dtr.pdf', 'data_uri' => 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n% dtr"),
        ]);
        DB::table('notifications')->delete(); // drop the "for approval" notice sent at filing; the tests count nudges only
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function stallBy(int $days): void
    {
        DocumentRouting::where('document_id', $this->doc->id)->where('status', 'Pending')->update(['due_at' => Carbon::now()->subDays($days)]);
    }

    private function remind(bool $dry = false): array
    {
        return app(DtrSubmissionReminderService::class)->run(Carbon::now(), $dry);
    }

    public function test_one_day_stalled_nudges_the_holder_once_per_day(): void
    {
        $this->stallBy(1);

        $this->remind();
        $this->assertSame(1, $this->head->notifications()->count());
        $this->assertSame(0, $this->hr->notifications()->count());

        $this->remind();
        $this->assertSame(1, $this->head->notifications()->count(), 'same day: nothing more');

        Carbon::setTestNow('2026-12-03 07:00:00');
        $this->stallBy(2);
        $this->remind();
        $this->assertSame(2, $this->head->notifications()->count(), 'next day: nudged again');
    }

    public function test_three_days_stalled_tells_hr_once(): void
    {
        $this->stallBy(3);

        $this->remind();
        $this->assertSame(1, $this->hr->notifications()->count());

        Carbon::setTestNow('2026-12-03 07:00:00');
        $this->stallBy(4);
        $this->remind();
        $this->assertSame(1, $this->hr->notifications()->count(), 'HR is told once per document');
    }

    public function test_not_stalled_completed_or_returned_documents_never_nudge(): void
    {
        $this->remind(); // due_at is in the future
        $this->assertSame(0, $this->head->notifications()->count());

        $this->stallBy(5);
        $this->doc->update(['overall_status' => 'Returned']);
        $this->remind();
        $this->doc->update(['overall_status' => 'Completed']);
        $this->remind();

        $this->assertSame(0, $this->head->notifications()->count());
        $this->assertSame(0, $this->hr->notifications()->count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->stallBy(4);

        $r = $this->remind(true);

        $this->assertNotEmpty($r['lines']);
        $this->assertSame(0, $this->head->notifications()->count());
        $this->assertSame(0, \App\Models\HR\DtrSubmissionReminder::count());
    }
}
