<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpActivityLog;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\ALP\AlpNoticeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AlpNoticeServiceTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        Storage::fake('s3');
    }

    private function service(): AlpNoticeService
    {
        return app(AlpNoticeService::class);
    }

    private function cycle(array $attrs = [], ?User $coordinator = null): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Club '.uniqid(), 'status' => 'active']);

        return AlpProgramCycle::create(array_merge([
            'alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => 'accredited',
            'coordinator_id' => $coordinator?->id,
        ], $attrs));
    }

    private function withPermission(string $permission): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'Role '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $permission], ['module' => 'ALP', 'description' => $permission])->id);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function data(array $overrides = []): array
    {
        return array_merge([
            'school_year_id' => $this->sy->id, 'category' => 'class_suspension', 'title' => 'Suspension of classes', 'body' => '<p>No classes on Nov 12.</p>',
            'memo_no' => 'OCD-2026-112', 'issued_by' => 'Campus Director', 'date_issued' => '2026-11-10',
            'effective_from' => '2026-11-12', 'effective_to' => '2026-11-12', 'audience' => 'selected',
        ], $overrides);
    }

    private function member(AlpProgramCycle $cycle, string $status = 'active'): Student
    {
        $studentId = (int) DB::table('students')->insertGetId(['lastname' => 'Cruz', 'firstname' => 'Ana '.uniqid()]);
        AlpMembership::create(['alp_program_cycle_id' => $cycle->id, 'school_year_id' => $this->sy->id, 'student_id' => $studentId, 'status' => $status, 'joined_at' => '2026-07-20']);

        return Student::find($studentId);
    }

    public function test_a_cycle_coordinator_posts_to_their_own_club(): void
    {
        $coordinator = User::factory()->create();
        $cycle = $this->cycle([], $coordinator);

        $notice = $this->service()->create($coordinator, $this->data(), [$cycle->id]);

        $this->assertSame('published', $notice->status);
        $this->assertNotNull($notice->published_at);
        $this->assertSame([$cycle->id], $notice->cycles()->pluck('alp_program_cycles.id')->all());
        $this->assertSame(1, AlpActivityLog::where('alp_program_cycle_id', $cycle->id)->where('action', 'notice_published')->count());
    }

    public function test_a_coordinator_cannot_post_to_another_clubs_cycle(): void
    {
        $coordinator = User::factory()->create();
        $mine = $this->cycle([], $coordinator);
        $other = $this->cycle();

        $this->expectException(HttpException::class);
        $this->service()->create($coordinator, $this->data(), [$mine->id, $other->id]);
    }

    public function test_all_clubs_needs_alp_coordinate_or_manage_and_skips_closed_and_other_years(): void
    {
        $open1 = $this->cycle();
        $open2 = $this->cycle(['status' => 'draft']);
        $closed = $this->cycle(['status' => 'closed']);
        $otherYear = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-07-01', 'end_date' => '2026-06-30', 'is_current' => false, 'status' => 'archived']);
        $old = $this->cycle(['school_year_id' => $otherYear->id]);

        $plainCoordinator = User::factory()->create();
        try {
            $this->service()->create($plainCoordinator, $this->data(['audience' => 'all']), []);
            $this->fail('A plain coordinator must not post to all clubs.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $notice = $this->service()->create($this->withPermission('alp.coordinate'), $this->data(['audience' => 'all']), []);

        $ids = $notice->cycles()->pluck('alp_program_cycles.id')->sort()->values()->all();
        $this->assertSame(collect([$open1->id, $open2->id])->sort()->values()->all(), $ids);
        $this->assertNotContains($closed->id, $ids);
        $this->assertNotContains($old->id, $ids);
    }

    public function test_the_body_is_sanitised(): void
    {
        $coordinator = User::factory()->create();
        $cycle = $this->cycle([], $coordinator);

        $notice = $this->service()->create($coordinator, $this->data(['body' => '<p>Hello</p><script>alert(1)</script><img src=x onerror=alert(1)>']), [$cycle->id]);

        $this->assertStringNotContainsString('script', $notice->body);
        $this->assertStringNotContainsString('onerror', $notice->body);
        $this->assertStringContainsString('Hello', $notice->body);
    }

    public function test_attachments_are_stored_privately_with_name_type_and_size(): void
    {
        $coordinator = User::factory()->create();
        $cycle = $this->cycle([], $coordinator);
        $pdf = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $notice = $this->service()->create($coordinator, $this->data(), [$cycle->id], [['name' => 'Memo 112.pdf', 'data' => $pdf]]);

        $file = $notice->files()->first();
        $this->assertSame('Memo 112.pdf', $file->original_name);
        $this->assertSame('application/pdf', $file->mime);
        $this->assertGreaterThan(10, $file->size);
        $this->assertStringStartsWith('s3.', $file->file_id);
    }

    public function test_a_disallowed_attachment_is_rejected_and_nothing_is_published(): void
    {
        $coordinator = User::factory()->create();
        $cycle = $this->cycle([], $coordinator);

        try {
            $this->service()->create($coordinator, $this->data(), [$cycle->id], [['name' => 'x.exe', 'data' => 'data:application/x-msdownload;base64,'.base64_encode('MZ')]]);
            $this->fail('A non PDF/JPG/PNG file must be refused.');
        } catch (ValidationException) {
        }

        $this->assertSame(0, AlpNotice::count());
    }

    public function test_archiving_keeps_the_notice_and_its_files_and_is_logged(): void
    {
        $coordinator = User::factory()->create();
        $cycle = $this->cycle([], $coordinator);
        $notice = $this->service()->create($coordinator, $this->data(), [$cycle->id]);

        $this->service()->archive($notice, $coordinator, 'Superseded by memo 113');

        $notice->refresh();
        $this->assertSame('archived', $notice->status);
        $this->assertSame('Superseded by memo 113', $notice->archive_reason);
        $this->assertSame($coordinator->id, (int) $notice->archived_by);
        $this->assertSame(1, AlpActivityLog::where('action', 'notice_archived')->count());
        $this->assertTrue(method_exists($notice, 'delete'), 'model delete exists but the service offers no destroy');
        $this->assertFalse(method_exists($this->service(), 'delete'));
    }

    public function test_a_notice_cannot_be_archived_twice(): void
    {
        $coordinator = User::factory()->create();
        $cycle = $this->cycle([], $coordinator);
        $notice = $this->service()->create($coordinator, $this->data(), [$cycle->id]);
        $this->service()->archive($notice, $coordinator, 'Done');

        $this->expectException(HttpException::class);
        $this->service()->archive($notice->refresh(), $coordinator, 'Again');
    }

    public function test_students_see_published_notices_of_their_clubs_only(): void
    {
        $coordinator = User::factory()->create();
        $mine = $this->cycle([], $coordinator);
        $other = $this->cycle();
        $member = $this->member($mine);
        $outsider = $this->member($other);
        $left = $this->member($mine, 'inactive');

        $notice = $this->service()->create($coordinator, $this->data(), [$mine->id]);

        $this->assertSame([$notice->id], $this->service()->forStudent($member)->pluck('id')->all());
        $this->assertCount(0, $this->service()->forStudent($outsider));
        $this->assertCount(0, $this->service()->forStudent($left));
    }

    public function test_archived_notices_are_hidden_from_students(): void
    {
        $coordinator = User::factory()->create();
        $cycle = $this->cycle([], $coordinator);
        $member = $this->member($cycle);
        $notice = $this->service()->create($coordinator, $this->data(), [$cycle->id]);
        $this->service()->archive($notice, $coordinator, 'Wrong club');

        $this->assertCount(0, $this->service()->forStudent($member));
    }
}
