<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpProgramCycle;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\ALP\AlpNoticeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

/** "My ALP" in the Student Portal: members read the notices addressed to their club, and nobody else does. */
class StudentAlpNoticesTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
    }

    private function as(Student $student)
    {
        return $this->withSession(['student_pisaysystemID' => $student->pisaysystemID]);
    }

    private function student(): Student
    {
        return $this->makeSigStudent(['student_email' => 'm'.uniqid().'@crc.pshs.edu.ph']);
    }

    private function postNotice(AlpProgramCycle $cycle, array $overrides = [], array $files = []): AlpNotice
    {
        $coordinator = User::factory()->create();
        $role = Role::create(['name' => 'Coord '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage'])->id);
        $coordinator->roles()->attach($role->id);

        return app(AlpNoticeService::class)->create($coordinator, array_merge([
            'school_year_id' => $cycle->school_year_id, 'category' => 'class_suspension', 'title' => 'Suspension of classes', 'body' => '<p>No classes.</p>',
            'memo_no' => 'OCD-2026-112', 'date_issued' => '2026-11-10', 'effective_from' => '2026-11-12', 'audience' => 'selected',
        ], $overrides), [$cycle->id], $files);
    }

    private function pdf(): array
    {
        return [['name' => 'Memo.pdf', 'data' => 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF")]];
    }

    public function test_a_member_sees_their_clubs_published_notices_as_unread(): void
    {
        $student = $this->student();
        $cycle = $this->alpCycle('Robotics Club');
        $this->alpMember($cycle, $student);
        $other = $this->alpCycle('Chess Club');

        $mine = $this->postNotice($cycle);
        $this->postNotice($other, ['title' => 'Chess only']);
        $archived = $this->postNotice($cycle, ['title' => 'Old']);
        $archived->update(['status' => 'archived']);

        $props = $this->as($student)->get(route('student-portal.alp'))->assertOk()->viewData('page')['props'];

        $this->assertSame([$mine->id], array_column($props['notices'], 'id'));
        $this->assertTrue($props['notices'][0]['unread']);
        $this->assertSame(1, $props['unreadNotices']);
    }

    public function test_a_student_outside_any_club_sees_no_notices(): void
    {
        $student = $this->student();
        $this->postNotice($this->alpCycle('Robotics Club'));

        $props = $this->as($student)->get(route('student-portal.alp'))->assertOk()->viewData('page')['props'];

        $this->assertSame([], $props['notices']);
    }

    public function test_opening_the_memo_serves_the_file_and_marks_the_notice_read(): void
    {
        $student = $this->student();
        $cycle = $this->alpCycle();
        $this->alpMember($cycle, $student);
        $notice = $this->postNotice($cycle, [], $this->pdf());
        $file = $notice->files()->first();

        $this->as($student)->get(route('student-portal.alp.notices.file', [$notice, $file]))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertDatabaseHas('alp_notice_reads', ['alp_notice_id' => $notice->id, 'student_id' => $student->id]);
        $props = $this->as($student)->get(route('student-portal.alp'))->viewData('page')['props'];
        $this->assertFalse($props['notices'][0]['unread']);
        $this->assertSame(0, $props['unreadNotices']);
    }

    public function test_a_non_member_cannot_open_the_memo(): void
    {
        $member = $this->student();
        $outsider = $this->makeSigStudent(['student_email' => 'x'.uniqid().'@crc.pshs.edu.ph']);
        $cycle = $this->alpCycle();
        $this->alpMember($cycle, $member);
        $notice = $this->postNotice($cycle, [], $this->pdf());

        $this->as($outsider)->get(route('student-portal.alp.notices.file', [$notice, $notice->files()->first()]))->assertNotFound();
    }

    public function test_a_member_who_left_the_club_loses_access(): void
    {
        $student = $this->student();
        $cycle = $this->alpCycle();
        $membership = $this->alpMember($cycle, $student);
        $notice = $this->postNotice($cycle, [], $this->pdf());
        $membership->update(['status' => 'withdrawn']);

        $this->as($student)->get(route('student-portal.alp.notices.file', [$notice, $notice->files()->first()]))->assertNotFound();
    }

    public function test_an_archived_notices_memo_is_no_longer_served(): void
    {
        $student = $this->student();
        $cycle = $this->alpCycle();
        $this->alpMember($cycle, $student);
        $notice = $this->postNotice($cycle, [], $this->pdf());
        $notice->update(['status' => 'archived']);

        $this->as($student)->get(route('student-portal.alp.notices.file', [$notice, $notice->files()->first()]))->assertNotFound();
    }

    public function test_marking_read_is_per_student_and_all_read_clears_every_dot(): void
    {
        $a = $this->student();
        $b = $this->makeSigStudent(['student_email' => 'b'.uniqid().'@crc.pshs.edu.ph']);
        $cycle = $this->alpCycle();
        $this->alpMember($cycle, $a);
        $this->alpMember($cycle, $b);
        $one = $this->postNotice($cycle);
        $two = $this->postNotice($cycle, ['title' => 'Second notice']);

        $this->as($a)->postJson(route('student-portal.alp.notices.read', $one))->assertOk();
        $this->assertSame(1, $this->as($a)->get(route('student-portal.alp'))->viewData('page')['props']['unreadNotices']);
        $this->assertSame(2, $this->as($b)->get(route('student-portal.alp'))->viewData('page')['props']['unreadNotices']);

        $this->as($a)->postJson(route('student-portal.alp.notices.read-all'))->assertOk();
        $this->assertSame(0, $this->as($a)->get(route('student-portal.alp'))->viewData('page')['props']['unreadNotices']);
        $this->assertSame(2, DB::table('alp_notice_reads')->where('student_id', $a->id)->count());
    }

    public function test_marking_someone_elses_notice_read_is_refused(): void
    {
        $student = $this->student();
        $this->alpMember($this->alpCycle(), $student);
        $foreign = $this->postNotice($this->alpCycle('Chess Club'));

        $this->as($student)->postJson(route('student-portal.alp.notices.read', $foreign))->assertNotFound();
    }
}
