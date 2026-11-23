<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmPdfService;
use App\Services\SCM\ScmSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Report on Low Grade names its subject teacher(s) and prints their signature once they have signed the packet. */
class ScmLowGradeTeacherTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private User $teacher;

    private ClassRecord $math;

    private int $studentId;

    private ScmPacket $packet;

    private array $pin = ['pin' => '123456'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->studentId = $this->makeScmStudent('BETA', 'Bo', 'M');
        $this->enrollScm($this->studentId);
        $good = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($good);
        $this->math = $this->makeScmClassRecord('Math 1', [$this->studentId => 45, $good => 95]);   // Bo has a low grade
        $this->teacher = $this->math->teacher;

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->readyToSign($this->adviser);
        $this->readyToSign($this->teacher);
        $this->packet = $this->makeScmPacket();
    }

    private function entry(array $vm): array
    {
        return $vm['documents']['low_grade_report']['entries'][0];
    }

    private function html(ScmPacket $packet): string
    {
        $svc = app(ScmSigningService::class);
        $pdf = app(ScmPdfService::class);
        $vm = app(ScmPacketService::class)->viewModel($packet);
        $view = view('scm.docs.low_grade_report', [
            'doc' => $vm['documents']['low_grade_report'], 'signed' => $svc->printData($packet), 'adviserName' => (string) ($vm['meta']['adviser'] ?? ''),
        ]);

        return $view->render();
    }

    public function test_the_entry_carries_the_teacher_of_the_class_record(): void
    {
        $vm = app(ScmPacketService::class)->buildLive($this->packet);

        $teachers = $this->entry($vm)['teachers'];
        $this->assertCount(1, $teachers);
        $this->assertSame($this->teacher->id, $teachers[0]['id']);
        $this->assertNotSame('', $teachers[0]['name']);
    }

    public function test_co_teachers_are_all_listed(): void
    {
        $co = User::factory()->create();
        ClassRecordTeacher::create(['class_record_id' => $this->math->id, 'user_id' => $co->id, 'subject_id' => $this->math->subject_id]);

        $ids = array_column($this->entry(app(ScmPacketService::class)->buildLive($this->packet))['teachers'], 'id');

        $this->assertEqualsCanonicalizing([$this->teacher->id, $co->id], $ids);
    }

    public function test_an_unsigned_teacher_prints_the_name_over_a_blank_line_and_a_signed_one_prints_the_signature(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true] + $this->pin)->assertOk();
        $name = $this->entry(app(ScmPacketService::class)->viewModel($this->packet->fresh()))['teachers'][0]['name'];

        $before = $this->html($this->packet->fresh());
        $this->assertStringContainsString($name, $before);
        $this->assertSame(1, substr_count($before, 'Digitally signed'));                    // only the adviser's, signed at Submit

        $this->actingAs($this->teacher)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertOk();
        $after = $this->html($this->packet->fresh());

        $this->assertSame(2, substr_count($after, 'Digitally signed'));                      // plus the teacher's
        $this->assertStringContainsString($name, $after);
    }

    public function test_a_frozen_packet_without_teacher_fields_still_prints(): void
    {
        $vm = app(ScmPacketService::class)->buildLive($this->packet);
        unset($vm['documents']['low_grade_report']['entries'][0]['teachers']);

        $bytes = app(ScmPdfService::class)->render($vm, 'low_grade_report');

        $this->assertStringStartsWith('%PDF', $bytes);
    }

    public function test_the_backfill_patches_missing_teachers_into_frozen_snapshots_and_nothing_else(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true] + $this->pin)->assertOk();
        $snapshot = $this->packet->fresh()->snapshot;
        unset($snapshot['documents']['low_grade_report']['entries'][0]['teachers']);
        ScmPacket::whereKey($this->packet->id)->update(['snapshot' => json_encode($snapshot)]);

        $this->artisan('scm:backfill-teacher-rosters')->assertSuccessful();                     // dry run
        $this->assertArrayNotHasKey('teachers', $this->entry(ScmPacket::find($this->packet->id)->snapshot));

        $this->artisan('scm:backfill-teacher-rosters', ['--apply' => true])->assertSuccessful();
        $patched = ScmPacket::find($this->packet->id)->snapshot;
        $this->assertSame($this->teacher->id, $this->entry($patched)['teachers'][0]['id']);
        $this->assertCount(1, \Illuminate\Support\Facades\Storage::disk('s3')->allFiles('backups'));           // snapshots backed up first

        $before = $patched;
        $this->artisan('scm:backfill-teacher-rosters', ['--apply' => true])->assertSuccessful();   // idempotent
        $this->assertSame($before, ScmPacket::find($this->packet->id)->snapshot);
    }
}
