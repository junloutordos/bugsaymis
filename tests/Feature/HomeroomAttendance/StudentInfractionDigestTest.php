<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\StudentInfractionNotice;
use App\Models\StudentCredential;
use App\Services\HomeroomAttendance\StudentInfractionDigestService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class StudentInfractionDigestTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Carbon::setTestNow('2026-08-12 16:30:00'); // Wednesday

        $this->sent = [];
        $this->mock(FcmService::class, function ($m) {
            $m->shouldReceive('send')->andReturnUsing(function ($token, $title, $body, $data = []) {
                $this->sent[] = compact('token', 'title', 'body', 'data');

                return true;
            });
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function studentWithToken(?string $token = 'tok-1'): \App\Models\Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        if ($token) {
            StudentCredential::create(['student_id' => $s->id, 'email' => "s{$s->id}@x.test", 'password' => 'secret123', 'status' => 'active', 'fcm_device_token' => $token]);
        }

        return $s;
    }

    public function test_evening_run_pushes_once_and_is_idempotent(): void
    {
        $s = $this->studentWithToken();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $this->makeHomeroomRecord($s, '2026-08-12', 'tardy');

        $r1 = app(StudentInfractionDigestService::class)->run(false);
        $r2 = app(StudentInfractionDigestService::class)->run(false);

        $this->assertSame(1, $r1['pushed']);
        $this->assertSame(0, $r2['pushed']);
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('2', $this->sent[0]['body']);
        $this->assertSame('admission_slip_needed', $this->sent[0]['data']['type']);
        $this->assertSame(2, StudentInfractionNotice::where('student_id', $s->id)->count());
    }

    public function test_new_item_after_first_run_triggers_another_push(): void
    {
        $s = $this->studentWithToken();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        app(StudentInfractionDigestService::class)->run(false);
        $this->makeHomeroomRecord($s, '2026-08-12', 'tardy');

        $r = app(StudentInfractionDigestService::class)->run(false);

        $this->assertSame(1, $r['pushed']);
        $this->assertCount(2, $this->sent);
    }

    public function test_morning_run_reminds_only_unrequested_recent_items(): void
    {
        $s = $this->studentWithToken();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $this->makeHomeroomRecord($s, '2026-07-01', 'absent'); // older than 14 days → ignored
        app(StudentInfractionDigestService::class)->run(false);
        $this->sent = [];

        $r = app(StudentInfractionDigestService::class)->run(true);

        $this->assertSame(1, $r['pushed']);
        $this->assertStringContainsString('1 attendance', $this->sent[0]['body']);
    }

    public function test_student_without_token_is_skipped_silently_and_not_marked_notified(): void
    {
        $s = $this->studentWithToken(null);
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');

        $r = app(StudentInfractionDigestService::class)->run(false);

        $this->assertSame(['students' => 1, 'pushed' => 0, 'no_token' => 1], $r);
        $this->assertSame(0, StudentInfractionNotice::count());
    }

    public function test_non_school_day_does_nothing(): void
    {
        $s = $this->studentWithToken();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        Carbon::setTestNow('2026-08-15 16:30:00'); // Saturday

        $r = app(StudentInfractionDigestService::class)->run(false);

        $this->assertSame(['students' => 0, 'pushed' => 0, 'no_token' => 0], $r);
        $this->assertSame([], $this->sent);
    }

    public function test_command_runs_and_reports(): void
    {
        $this->artisan('admission-slips:notify-students')->assertExitCode(0);
        $this->artisan('admission-slips:notify-students --morning')->assertExitCode(0);
    }
}
