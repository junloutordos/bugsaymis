<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpAttendance;
use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpSession;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpNoticeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The attendance grid shows which dates a posted suspension/schedule-change memo covers; recorded statuses are untouched. */
class AlpAttendanceSuspensionFlagTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $this->coordinator = User::factory()->create();
        $role = Role::create(['name' => 'Coord '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage'])->id);
        $this->coordinator->roles()->attach($role->id);
    }

    private function cycle(): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Club '.uniqid(), 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => 'accredited']);
    }

    private function notice(AlpProgramCycle $cycle, array $overrides = []): AlpNotice
    {
        return app(AlpNoticeService::class)->create($this->coordinator, array_merge([
            'school_year_id' => $this->sy->id, 'category' => 'class_suspension', 'title' => 'Suspension of classes', 'body' => '',
            'memo_no' => 'OCD-2026-112', 'date_issued' => '2026-11-10', 'effective_from' => '2026-11-12', 'effective_to' => '2026-11-13', 'audience' => 'selected',
        ], $overrides), [$cycle->id]);
    }

    private function suspensions(AlpProgramCycle $cycle): array
    {
        return $this->actingAs($this->coordinator)->getJson(route('alp.attendance.index', $cycle))->assertOk()->json('suspensions');
    }

    public function test_a_published_suspension_notice_is_returned_with_its_dates_and_memo(): void
    {
        $cycle = $this->cycle();
        $notice = $this->notice($cycle);

        $s = $this->suspensions($cycle);

        $this->assertCount(1, $s);
        $this->assertSame($notice->id, $s[0]['id']);
        $this->assertSame('OCD-2026-112', $s[0]['memo_no']);
        $this->assertSame('2026-11-12', $s[0]['from']);
        $this->assertSame('2026-11-13', $s[0]['to']);
        $this->assertSame('class_suspension', $s[0]['category']);
    }

    public function test_schedule_changes_count_but_plain_memos_archived_and_other_clubs_do_not(): void
    {
        $cycle = $this->cycle();
        $other = $this->cycle();
        $change = $this->notice($cycle, ['category' => 'schedule_change', 'title' => 'Moved to Friday']);
        $this->notice($cycle, ['category' => 'memo', 'title' => 'A memo', 'effective_from' => null, 'effective_to' => null]);
        $archived = $this->notice($cycle, ['title' => 'Old suspension']);
        $archived->update(['status' => 'archived']);
        $this->notice($other, ['title' => 'Other club']);

        $this->assertSame([$change->id], array_column($this->suspensions($cycle), 'id'));
    }

    public function test_flagging_never_changes_recorded_attendance(): void
    {
        $cycle = $this->cycle();
        $session = AlpSession::create(['alp_program_cycle_id' => $cycle->id, 'session_date' => '2026-11-12', 'status' => 'open']);
        $studentId = (int) \DB::table('students')->insertGetId(['lastname' => 'Cruz', 'firstname' => 'Ana']);
        $membership = \App\Models\ALP\AlpMembership::create(['alp_program_cycle_id' => $cycle->id, 'school_year_id' => $this->sy->id, 'student_id' => $studentId, 'status' => 'active', 'joined_at' => '2026-07-20']);
        AlpAttendance::create(['alp_session_id' => $session->id, 'alp_membership_id' => $membership->id, 'status' => 'absent', 'recorded_by' => $this->coordinator->id]);

        $this->notice($cycle);
        $this->suspensions($cycle);

        $this->assertSame('absent', AlpAttendance::first()->status);
    }
}
