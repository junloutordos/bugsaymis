<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\SchoolCalendarEvent;
use App\Models\StudentCredential;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipRequestPerDateDecisionTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
        $this->pushes = [];
        $this->mock(FcmService::class, function ($m) {
            $m->shouldReceive('send')->andReturnUsing(function ($token, $title, $body, $data = []) {
                $this->pushes[] = compact('title', 'body', 'data');

                return true;
            });
        });
    }

    private function svc(): AdmissionSlipRequestService
    {
        return app(AdmissionSlipRequestService::class);
    }

    /** @return array{0:\App\Models\Student,1:array<string,\App\Models\HomeroomAttendance\AttendanceRecord>,2:\App\Models\HomeroomAttendance\AdmissionSlipRequest} */
    private function absentOn(array $dates): array
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        StudentCredential::create(['student_id' => $s->id, 'email' => "s{$s->id}@x.test", 'password' => 'secret123', 'status' => 'active', 'fcm_device_token' => 'tok']);
        $records = [];
        foreach ($dates as $d) {
            $records[$d] = $this->makeHomeroomRecord($s, $d, 'absent');
        }
        $req = $this->svc()->submit($s->id, array_map(fn ($r) => 'homeroom:'.$r->id, array_values($records)), 'Family matter', null, null);

        return [$s, $records, $req];
    }

    public function approveD(string $date, string $status = 'excused', ?string $reason = null): array
    {
        return ['key' => 'absence|'.$date, 'action' => 'approve', 'excused_status' => $status, 'unexcused_reason' => $reason];
    }

    public function rejectD(string $date, string $note = 'No proof'): array
    {
        return ['key' => 'absence|'.$date, 'action' => 'reject', 'note' => $note];
    }

    public function test_each_date_gets_its_own_determination(): void
    {
        [$s, $rec, $req] = $this->absentOn(['2026-08-11', '2026-08-12', '2026-08-18', '2026-08-19']);

        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused', decisions: [
            $this->approveD('2026-08-11', 'unexcused', 'late_filing'),
            $this->approveD('2026-08-12', 'unexcused', 'late_filing'),
            $this->approveD('2026-08-18'),
            $this->approveD('2026-08-19'),
        ]);

        $this->assertCount(4, $approved->admission_slip_ids);
        $this->assertSame('unexcused', $rec['2026-08-11']->fresh()->excused_status);
        $this->assertSame('unexcused', $rec['2026-08-12']->fresh()->excused_status);
        $this->assertSame('excused', $rec['2026-08-18']->fresh()->excused_status);
        $this->assertSame('excused', $rec['2026-08-19']->fresh()->excused_status);
        $slip = AdmissionSlip::where('infraction_date', '2026-08-11')->first();
        $this->assertSame('late_filing', $slip->unexcused_reason);
        $this->assertStringContainsString('2 Excused, 2 Unexcused', $this->pushes[0]['body']);
    }

    public function test_registrar_can_approve_some_dates_and_reject_others(): void
    {
        [$s, $rec, $req] = $this->absentOn(['2026-08-11', '2026-08-12']);

        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused', decisions: [
            $this->approveD('2026-08-11'),
            $this->rejectD('2026-08-12', 'No medical certificate'),
        ]);

        $this->assertSame('approved', $approved->status);
        $this->assertCount(1, $approved->admission_slip_ids);
        $items = collect($approved->items)->keyBy('date');
        $this->assertSame('approved', $items['2026-08-11']['outcome']);
        $this->assertSame('rejected', $items['2026-08-12']['outcome']);
        $this->assertSame('No medical certificate', $items['2026-08-12']['note']);
        $this->assertSame('n_a', $rec['2026-08-12']->fresh()->excused_status);
        // The declined date returns to the student's list, no longer tied to a pending request.
        $left = app(AdmissionSlipService::class)->pendingForStudent($s->id);
        $this->assertCount(1, $left);
        $this->assertSame('2026-08-12', $left[0]['date']);
        $this->assertNull($left[0]['request_status']);
        $this->assertStringContainsString('1 Excused, 1 not approved', $this->pushes[0]['body']);
    }

    #[DataProvider('invalidDecisions')]
    public function test_invalid_decisions_are_rejected_and_nothing_is_issued(callable $build): void
    {
        [$s, $rec, $req] = $this->absentOn(['2026-08-11', '2026-08-12']);

        try {
            $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused', decisions: $build($this));
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame(0, AdmissionSlip::count());
        $this->assertSame('pending', $req->fresh()->status);
    }

    public static function invalidDecisions(): array
    {
        return [
            'missing a date' => [fn ($t) => [$t->approveD('2026-08-11')]],
            'unknown date' => [fn ($t) => [$t->approveD('2026-08-11'), $t->approveD('2026-08-12'), $t->approveD('2026-08-13')]],
            'unexcused without reason' => [fn ($t) => [$t->approveD('2026-08-11', 'unexcused'), $t->approveD('2026-08-12')]],
            'others without text' => [fn ($t) => [$t->approveD('2026-08-11', 'unexcused', 'others'), $t->approveD('2026-08-12')]],
            'reject without note' => [fn ($t) => [$t->approveD('2026-08-11'), $t->rejectD('2026-08-12', ' ')]],
            'everything rejected' => [fn ($t) => [$t->rejectD('2026-08-11'), $t->rejectD('2026-08-12')]],
        ];
    }

    public function test_legacy_uniform_payload_still_works(): void
    {
        [$s, $rec, $req] = $this->absentOn(['2026-08-11', '2026-08-12']);

        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'unexcused', unexcusedReason: 'personal_reason');

        $this->assertCount(2, $approved->admission_slip_ids);
        $this->assertSame('unexcused', $rec['2026-08-12']->fresh()->excused_status);
        $this->assertArrayNotHasKey('outcome', $approved->items[0]);
    }

    public function test_runs_skip_weekends_holidays_and_suspensions(): void
    {
        // Fri 08-14 + Mon 08-17 (weekend between) are one run; Tue 08-18 is a school day so 08-19 starts a new run,
        // which reaches Fri 08-21 across a suspension on Thu 08-20; 08-26 is separated by school days.
        [$s, $rec, $req] = $this->absentOn(['2026-08-14', '2026-08-17', '2026-08-19', '2026-08-21', '2026-08-26']);
        $by = $this->makeRegistrar()->id;
        SchoolCalendarEvent::create(['date' => '2026-08-20', 'event_type' => 'suspension', 'grade_level' => null, 'title' => 'Typhoon', 'created_by' => $by]);

        $runs = $this->svc()->reviewRuns($req, AdmissionSlip::INFRACTION_TYPE_LABELS);

        $this->assertSame([2, 2, 1], array_column($runs, 'days'));
        $this->assertSame(['2026-08-14', '2026-08-17'], array_map(fn ($k) => substr($k, -10), $runs[0]['keys']));
        $this->assertSame(['2026-08-19', '2026-08-21'], array_map(fn ($k) => substr($k, -10), $runs[1]['keys']));
    }

    public function test_a_school_day_between_dates_splits_the_run(): void
    {
        [$s, $rec, $req] = $this->absentOn(['2026-08-11', '2026-08-13']);

        $runs = $this->svc()->reviewRuns($req, AdmissionSlip::INFRACTION_TYPE_LABELS);

        $this->assertCount(2, $runs);
    }
}
