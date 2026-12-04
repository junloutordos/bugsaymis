<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\Office;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/** Sign-off rules carried over from the record-level flow, plus the retired endpoints' behaviour. */
class QuarterApprovalRulesTest extends TestCase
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

    public function test_a_teacher_on_the_record_can_never_approve_it_even_when_named_as_approver(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $a = $this->svc->submit($this->makeRecord($teacher), 1, $teacher, null);
        $this->svc->reassign($a, 'auh', $teacher, $this->adminUser());

        $this->assertNull($this->svc->actingStage($a->fresh(), $teacher));
        $this->expectException(HttpException::class);
        $this->svc->approve($a->fresh(), $teacher, null);
    }

    public function test_the_unit_head_of_any_co_teacher_covers_a_shared_record(): void
    {
        $primary = User::factory()->create();                // no office at all
        $co = User::factory()->create();
        $head = $this->unitHeadFor($co);
        $record = $this->makeRecord($primary);
        ClassRecordTeacher::create(['class_record_id' => $record->id, 'user_id' => $co->id, 'subject_id' => $record->subject_id]);

        $this->assertSame($head->id, $this->svc->resolveRoute($record->fresh())['auh_user_id']);
    }

    public function test_a_unit_head_teacher_without_an_acidaa_leaves_the_stage_to_administrators(): void
    {
        $teacher = User::factory()->create();
        $office = Office::create(['name' => 'U'.uniqid(), 'unit_head' => $teacher->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();
        $a = $this->svc->submit($this->makeRecord($teacher), 1, $teacher, null);

        $this->assertNull($a->auh_user_id);
        $this->assertTrue($this->svc->isStranded($a));
        $this->assertSame('auh', $this->svc->actingStage($a, $this->superAdmin()));
        $this->assertNull($this->svc->actingStage($a, $this->cidChief()));
    }

    public function test_an_acidaa_who_teaches_the_record_is_not_a_stage(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $this->makeAcidaa($teacher);
        $record = $this->makeRecord($teacher);

        $this->assertNull($this->svc->resolveRoute($record)['acidaa_user_id']);
    }

    public function test_a_cid_chief_who_did_the_auh_check_cannot_also_do_the_final_check(): void
    {
        $teacher = User::factory()->create();
        $head = User::factory()->create();
        $office = Office::create(['name' => 'U'.uniqid(), 'unit_head' => $head->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();
        $head->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'CID Chief'])->id);
        $a = $this->svc->submit($this->makeRecord($teacher), 1, $teacher, null);

        $this->svc->approve($a, $head->fresh(), null);          // does the AUH check

        $this->assertNull($this->svc->actingStage($a->fresh(), $head->fresh()));
    }

    // ── retired record-level endpoints ────────────────────────────────────────

    public function test_the_old_submit_endpoint_tells_the_client_to_refresh(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertStatus(410);
    }

    public function test_the_old_check_endpoints_act_on_the_single_open_approval(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $a = $this->svc->submit($record, 1, $teacher, null);

        $this->actingAs($cid)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();

        $this->assertSame(Approval::STATUS_APPROVED, $a->fresh()->status);
    }

    public function test_the_old_check_endpoints_refuse_when_more_than_one_quarter_is_open(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->svc->submit($record, 1, $teacher, null);
        $this->svc->submit($record->fresh(), 2, $teacher, null);

        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertStatus(410);
    }
}
