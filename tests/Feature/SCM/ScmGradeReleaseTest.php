<?php

namespace Tests\Feature\SCM;

use App\Jobs\NotifyScmGradesReleasedJob;
use App\Mail\ScmGradesReleasedMail;
use App\Models\AuditLog;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\SCM\ScmPacket;
use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\User;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmReleasedGradesService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ScmGradeReleaseTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $alpha;

    private int $bravo;

    private ScmPacket $packet;

    private User $releaser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->alpha = $this->makeScmStudent('ALPHA', 'Al', 'M', ['student_email' => 'alpha@student.test']);
        $this->bravo = $this->makeScmStudent('BRAVO', 'Bo', 'F');
        $this->enrollScm($this->alpha);
        $this->enrollScm($this->bravo);
        $this->makeScmClassRecord('Math 1', [$this->alpha => 92, $this->bravo => 80]);

        $this->releaser = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.release']);
        $this->packet = $this->makeScmPacket();
    }

    /** Freeze a real snapshot through the service, then move the packet to locked. */
    private function lockPacket(?ScmPacket $packet = null): ScmPacket
    {
        $packet ??= $this->packet;
        $svc = app(ScmPacketService::class);
        $svc->submit($packet, $this->releaser->id);
        $svc->check($packet->fresh(), $this->releaser->id);

        return $svc->lock($packet->fresh(), $this->releaser->id);
    }

    private function gradesFor(int $studentId, ?int $syId = null): array
    {
        return app(ScmReleasedGradesService::class)->forStudent($studentId, $syId);
    }

    public function test_grades_are_hidden_until_the_packet_is_released(): void
    {
        $this->lockPacket();                                                              // locked, not released
        $r = $this->gradesFor($this->alpha);
        $this->assertSame([], $r['grades']);
        $this->assertSame([], $r['released_quarters']);

        $this->actingAs($this->releaser)->postJson(route('scm.packets.release', $this->packet))->assertOk();

        $r = $this->gradesFor($this->alpha);
        $this->assertSame([1], $r['released_quarters']);
        $this->assertSame('MATH 1', $r['grades'][0]['subject_name']);
        $this->assertNotNull($r['grades'][0]['q1']);
        $this->assertNull($r['grades'][0]['q2']);
        $this->assertNull($r['grades'][0]['final']);                                      // Q4 not released yet
    }

    public function test_snapshot_grades_are_truncated_not_rounded_and_never_cross_students(): void
    {
        $this->lockPacket();
        $snap = $this->packet->fresh()->snapshot;
        $this->assertArrayHasKey('id', $snap['documents']['grading_sheet']['males'][0]);  // new snapshots carry ids

        $snap['documents']['grading_sheet']['males'][0]['cells']['MATH 1']['grade'] = 1.789;
        $snap['documents']['grading_sheet']['females'][0]['cells']['MATH 1']['grade'] = 2.5;
        $this->packet->update(['snapshot' => $snap, 'released_at' => now(), 'released_by' => $this->releaser->id]);

        $this->assertSame(1.78, $this->gradesFor($this->alpha)['grades'][0]['q1']);
        $this->assertSame(2.5, $this->gradesFor($this->bravo)['grades'][0]['q1']);
    }

    public function test_snapshots_frozen_before_row_ids_still_match_through_the_roster(): void
    {
        $this->lockPacket();
        $snap = $this->packet->fresh()->snapshot;
        foreach (['males', 'females'] as $k) {
            foreach ($snap['documents']['grading_sheet'][$k] as $i => $row) {
                unset($snap['documents']['grading_sheet'][$k][$i]['id']);
            }
        }
        $this->packet->update(['snapshot' => $snap, 'released_at' => now()]);

        $this->assertSame('MATH 1', $this->gradesFor($this->alpha)['grades'][0]['subject_name']);
        $this->assertSame([], $this->gradesFor($this->makeScmStudent('OUTSIDER', 'Oz'))['grades']);
    }

    public function test_final_grade_appears_only_when_q4_is_released(): void
    {
        \App\Models\ClassRecord\SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 4, 'start_date' => '2027-01-05', 'end_date' => '2027-03-20']);
        $q4 = $this->makeScmPacket(4);
        $this->lockPacket($q4);
        $snap = $q4->fresh()->snapshot;
        $snap['documents']['grading_sheet']['males'][0]['cells']['MATH 1']['grade'] = 1.55;
        $q4->update(['snapshot' => $snap, 'released_at' => now()]);

        $g = $this->gradesFor($this->alpha)['grades'][0];
        $this->assertSame(1.55, $g['final']);
        $this->assertSame('Passed', $g['remarks']);
        $this->assertTrue($g['is_passed']);
    }

    public function test_release_requires_a_locked_packet_and_the_release_permission(): void
    {
        $this->actingAs($this->releaser)->postJson(route('scm.packets.release', $this->packet))->assertForbidden();   // still draft

        $this->lockPacket();
        $viewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);
        $this->actingAs($viewer)->postJson(route('scm.packets.release', $this->packet))->assertForbidden();

        Bus::fake();
        $this->actingAs($this->releaser)->postJson(route('scm.packets.release', $this->packet))->assertOk();
        Bus::assertDispatched(NotifyScmGradesReleasedJob::class, 1);
        $this->assertNotNull($this->packet->fresh()->released_at);
        $this->assertNotNull(AuditLog::where('action', 'scm.packet.release')->first());

        $this->actingAs($this->releaser)->postJson(route('scm.packets.release', $this->packet))->assertForbidden();    // already released
    }

    public function test_ssd_chief_designation_may_release_like_they_lock(): void
    {
        $chief = $this->grant(User::factory()->create(), ['scm.packet.view-all']);
        $this->assignDesignation($chief, 'SSD-Chief');
        $stranger = $this->grant(User::factory()->create(), ['scm.packet.view-all']);

        $this->assertTrue(app(ScmAccess::class)->canRelease($chief, $this->section->id, $this->sy->id));
        $this->assertFalse(app(ScmAccess::class)->canRelease($stranger, $this->section->id, $this->sy->id));
    }

    public function test_retract_and_unlock_hide_the_grades_again(): void
    {
        $this->lockPacket();
        $admin = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.release', 'scm.packet.unlock']);
        Bus::fake();
        $this->actingAs($admin)->postJson(route('scm.packets.release', $this->packet))->assertOk();

        $this->actingAs($admin)->postJson(route('scm.packets.retract', $this->packet), [])->assertStatus(422);        // reason required
        $this->actingAs($admin)->postJson(route('scm.packets.retract', $this->packet), ['reason' => 'Wrong grade'])->assertOk();
        $this->assertSame([], $this->gradesFor($this->alpha)['grades']);
        $this->assertSame('locked', $this->packet->fresh()->status);

        $this->actingAs($admin)->postJson(route('scm.packets.release', $this->packet))->assertOk();
        $this->actingAs($admin)->postJson(route('scm.packets.unlock', $this->packet), ['reason' => 'Reopen'])->assertOk();
        $fresh = $this->packet->fresh();
        $this->assertNull($fresh->released_at);
        $this->assertNull($fresh->release_notified_at);
        $this->assertSame([], $this->gradesFor($this->alpha)['grades']);
    }

    public function test_bulk_release_only_touches_locked_packets_the_user_may_release(): void
    {
        $other = $this->makeScmSection(7);
        $second = $this->makeScmPacket(1, $other);                                        // stays draft
        $this->lockPacket();
        Bus::fake();

        $this->actingAs($this->releaser)->post(route('scm.release-bulk'), ['school_year_id' => $this->sy->id, 'quarter' => 1]);

        $this->assertNotNull($this->packet->fresh()->released_at);
        $this->assertNull($second->fresh()->released_at);
        Bus::assertDispatched(NotifyScmGradesReleasedJob::class, 1);
    }

    public function test_notification_job_reaches_students_and_parents_exactly_once(): void
    {
        $this->lockPacket();
        $this->packet->update(['released_at' => now(), 'released_by' => $this->releaser->id]);
        $parent = ParentContact::create(['name' => 'Pat Parent', 'email' => 'pat@parent.test', 'status' => 'active', 'notify_email' => true]);
        DB::table('student_parent_contact')->insert(['parent_contact_id' => $parent->id, 'student_id' => $this->alpha, 'relationship' => 'mother']);

        Mail::fake();
        $this->app->instance(FcmService::class, new class extends FcmService {
            public function __construct() {}
            public function send(string $token, string $title, string $body, array $data = []): bool { return true; }
        });

        (new NotifyScmGradesReleasedJob($this->packet->id))->handle(app(FcmService::class));
        (new NotifyScmGradesReleasedJob($this->packet->id))->handle(app(FcmService::class));      // duplicate dispatch

        Mail::assertSent(ScmGradesReleasedMail::class, 2);                                // alpha (has an email) + the parent; bravo has none
        Mail::assertSent(ScmGradesReleasedMail::class, fn ($m) => $m->hasTo('alpha@student.test') && ! $m->forParent);
        Mail::assertSent(ScmGradesReleasedMail::class, fn ($m) => $m->hasTo('pat@parent.test') && $m->forParent);
        $this->assertNotNull($this->packet->fresh()->release_notified_at);
    }

    public function test_mobile_endpoints_return_only_released_quarters(): void
    {
        $this->lockPacket();
        $student = Student::find($this->alpha);
        Sanctum::actingAs($student, ['*']);

        $this->getJson('/api/mobile/student/grades')->assertOk()->assertJsonPath('grades', [])->assertJsonPath('released_quarters', []);

        $this->packet->update(['released_at' => now()]);
        $json = $this->getJson('/api/mobile/student/grades')->assertOk()->json();
        $this->assertSame([1], $json['released_quarters']);
        $this->assertSame('MATH 1', $json['grades'][0]['subject_name']);
        $this->assertSame($this->sy->id, $json['school_years'][0]['id']);
    }

    public function test_parent_sees_only_released_grades_of_a_linked_child(): void
    {
        $this->lockPacket();
        $this->packet->update(['released_at' => now()]);
        $parent = ParentContact::create(['name' => 'Pat', 'email' => 'p@x.test', 'status' => 'active']);
        DB::table('student_parent_contact')->insert(['parent_contact_id' => $parent->id, 'student_id' => $this->alpha, 'relationship' => 'father']);
        Sanctum::actingAs($parent, ['*']);

        $this->getJson("/api/mobile/students/{$this->alpha}/grades")->assertOk()->assertJsonPath('grades.0.subject_name', 'MATH 1');
        $this->getJson("/api/mobile/students/{$this->bravo}/grades")->assertForbidden();
    }

    public function test_past_years_without_scm_packets_fall_back_to_registrar_locked_grades_only(): void
    {
        $old = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-06-01', 'end_date' => '2026-03-31', 'is_current' => false, 'status' => 'archived']);
        $section = $this->makeScmSection(7, ['school_year_id' => $old->id]);
        DB::table('student_enrollments')->insert([
            'student_id' => $this->alpha, 'section_id' => $section->id, 'school_year_id' => $old->id,
            'status' => 'enrolled', 'grade_level' => 7, 'enrollment_date' => '2025-06-15', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([['Science', 1.5, true], ['Filipino', 1.75, false]] as [$name, $ge, $locked]) {
            DB::table('student_annual_grades')->insert([
                'student_id' => $this->alpha, 'school_year_id' => $old->id, 'class_record_id' => $this->makeScmClassRecord($name, [$this->alpha => 90])->id, 'subject_name' => $name, 'final_ge' => $ge,
                'remarks' => 'Passed', 'is_locked' => $locked, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $r = $this->gradesFor($this->alpha, $old->id);
        $this->assertSame('registrar', $r['source']);
        $this->assertSame(['Science'], array_column($r['grades'], 'subject_name'));
    }
}
