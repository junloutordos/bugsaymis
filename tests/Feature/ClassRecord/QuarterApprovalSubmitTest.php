<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalSubmitTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pinUser(string $pin = '123456'): User
    {
        $u = User::factory()->create();
        $u->forceFill(['signature_pin' => $pin])->save();

        return $u->fresh();
    }

    public function test_route_has_auh_and_acidaa_when_both_exist(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $acidaa = $this->makeAcidaa();
        $record = $this->makeRecord($teacher);

        $route = $this->svc->resolveRoute($record);

        $this->assertSame($auh->id, $route['auh_user_id']);
        $this->assertSame($acidaa->id, $route['acidaa_user_id']);
    }

    public function test_acidaa_acts_as_auh_and_is_not_a_second_stage_when_teacher_is_unit_head(): void
    {
        $teacher = User::factory()->create();
        $office = \App\Models\Office::create(['name' => 'U'.uniqid(), 'unit_head' => $teacher->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();
        $acidaa = $this->makeAcidaa();
        $record = $this->makeRecord($teacher);

        $route = $this->svc->resolveRoute($record);

        $this->assertSame($acidaa->id, $route['auh_user_id']);
        $this->assertNull($route['acidaa_user_id']);
    }

    public function test_acidaa_stage_is_absent_when_nobody_holds_the_designation(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);

        $this->assertNull($this->svc->resolveRoute($record)['acidaa_user_id']);
    }

    public function test_submit_opens_on_quarter_end_date_and_null_calendar_is_not_gated(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $this->assertNull($this->svc->submitOpensOn($record, 1));

        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-10-31']);
        $this->assertSame('2025-10-31', $this->svc->submitOpensOn($record, 1)->toDateString());
    }

    public function test_submit_before_end_date_is_refused_and_after_is_allowed(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-10-31']);

        Carbon::setTestNow('2025-10-30 09:00:00');
        try {
            $this->svc->submit($record, 1, $teacher, null);
            $this->fail('expected refusal before the quarter ends');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString('October 31, 2025', $e->getMessage());
        }

        Carbon::setTestNow('2025-10-31 08:00:00');
        $row = $this->svc->submit($record, 1, $teacher, null);
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $row->status);
    }

    public function test_submit_locks_the_quarter_signs_and_snapshots_approvers(): void
    {
        $teacher = $this->pinUser();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);

        $row = $this->svc->submit($record, 1, $teacher, '123456');

        $this->assertSame(1, $row->cycle);
        $this->assertSame(Approval::TYPE_SUBMISSION, $row->type);
        $this->assertSame($auh->id, (int) $row->auh_user_id);
        $this->assertSame(64, strlen($row->content_hash));
        $q = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', 1)->first();
        $this->assertTrue((bool) $q->is_locked);
        $sig = DigitalSignature::where('signable_type', Approval::class)->where('signable_id', $row->id)->first();
        $this->assertSame('teacher_submission', $sig->metadata['stage']);
        $this->assertSame(1, $sig->metadata['quarter']);
        $this->assertSame('submitted', $record->fresh()->status);
    }

    public function test_wrong_pin_changes_nothing(): void
    {
        $teacher = $this->pinUser('123456');
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);

        try {
            $this->svc->submit($record, 1, $teacher, '000000');
            $this->fail('expected pin failure');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }

        $this->assertSame(0, Approval::count());
        $this->assertFalse((bool) ClassRecordQuarter::where('class_record_id', $record->id)->first()->is_locked);
    }

    public function test_only_a_teacher_on_the_record_can_submit_and_not_twice(): void
    {
        $teacher = User::factory()->create();
        $stranger = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);

        try {
            $this->svc->submit($record, 1, $stranger, null);
            $this->fail('stranger must be refused');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->svc->submit($record, 1, $teacher, null);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->svc->submit($record, 1, $teacher, null);
    }
}
