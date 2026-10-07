<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\DigitalSignature;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class ClassRecordSignoffTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_auh_check_columns_exist_and_default_to_null(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('class_records', ['auh_checked_at', 'auh_checked_by_id']));
        $record = $this->makeRecord(User::factory()->create());

        $this->assertNull($record->fresh()->auh_checked_at);
        $this->assertNull($record->fresh()->auh_checked_by_id);
    }

    private function pinUser(string $pin = '123456'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['signature_pin' => $pin])->save();   // 'hashed' cast

        return $user->fresh();
    }

    private function stages(ClassRecord $record): array
    {
        return DigitalSignature::where('signable_type', ClassRecord::class)
            ->where('signable_id', $record->id)->orderBy('id')->get()->pluck('metadata.stage')->all();
    }

    public function test_teacher_submit_signs_and_moves_to_submitted(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();

        $record->refresh();
        $this->assertSame('submitted', $record->status);
        $this->assertNotNull($record->submitted_at);
        $this->assertSame(['teacher_submission'], $this->stages($record));
    }

    public function test_wrong_or_missing_pin_returns_422_and_changes_nothing(): void
    {
        $teacher = $this->pinUser('123456');
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertStatus(422);
        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id), ['pin' => '000000'])->assertStatus(422);

        $this->assertSame('draft', $record->fresh()->status);
        $this->assertSame([], $this->stages($record));

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id), ['pin' => '123456'])->assertOk();
        $this->assertSame('submitted', $record->fresh()->status);
    }

    public function test_unit_head_checks_then_cid_chief_finalizes(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher, status: 'submitted');
        $record->update(['submitted_at' => now()]);

        // CID Chief cannot finalize before the AUH has checked.
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertForbidden();

        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $record->refresh();
        $this->assertNotNull($record->auh_checked_at);
        $this->assertSame($auh->id, (int) $record->auh_checked_by_id);
        $this->assertSame('submitted', $record->status);

        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();
        $record->refresh();
        $this->assertSame('checked', $record->status);
        $this->assertSame($cid->id, (int) $record->checked_by_id);
        $this->assertSame(['auh_check', 'cid_chief_check'], $this->stages($record));
    }

    public function test_auh_outside_the_unit_and_a_second_auh_check_are_rejected(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $otherTeacher = User::factory()->create();
        $strangerAuh = $this->unitHeadFor($otherTeacher);   // heads a different unit
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($strangerAuh)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();

        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
    }

    public function test_a_teacher_cannot_check_their_own_record_as_auh_or_cid_chief(): void
    {
        $auhTeacher = User::factory()->create();
        $office = Office::create(['name' => 'Unit '.uniqid(), 'unit_head' => $auhTeacher->id]);
        $auhTeacher->forceFill(['office_id' => $office->id])->save();
        $record = $this->makeRecord($auhTeacher, status: 'submitted');

        $this->actingAs($auhTeacher)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();

        $cidTeacher = $this->cidChief();
        $own = $this->makeRecord($cidTeacher, status: 'submitted');
        $own->update(['auh_checked_at' => now()]);
        $this->actingAs($cidTeacher)->postJson(route('class-records.check', $own->id))->assertForbidden();
    }

    public function test_auh_on_a_shared_record_is_checked_against_every_co_teacher(): void
    {
        $primary = User::factory()->create();
        $coTeacher = User::factory()->create();
        $auh = $this->unitHeadFor($coTeacher);              // only the co-teacher is in this unit
        $record = $this->makeRecord($primary, status: 'submitted');
        ClassRecordTeacher::create([
            'class_record_id' => $record->id, 'user_id' => $coTeacher->id, 'subject_id' => $record->subject_id,
        ]);

        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
    }

    /** A teacher who is the head of the unit they sit in. */
    private function unitHeadTeacher(): User
    {
        $teacher = User::factory()->create();
        $office = Office::create(['name' => 'Unit '.uniqid(), 'unit_head' => $teacher->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();

        return $teacher;
    }

    public function test_unit_head_teachers_record_is_checked_by_the_acidaa(): void
    {
        $teacher = $this->unitHeadTeacher();
        $acidaa = $this->makeAcidaa();
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();
        $signoff = app(\App\Services\ClassRecord\ClassRecordSignoffService::class);
        $this->assertSame($acidaa->id, $signoff->auhApprover($record->fresh())->id);
        $this->assertSame('Assistant CID Chief for Academic Affairs', $signoff->auhPosition($record->fresh()));

        // The teacher cannot check their own record; the ACIDAA can open it read-only and check it.
        $this->actingAs($teacher)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
        $this->actingAs($acidaa)->get(route('class-records.page.show', $record->id))->assertOk();
        $this->actingAs($acidaa)->postJson(route('class-records.check-auh', $record->id))->assertOk();

        $record->refresh();
        $this->assertSame($acidaa->id, (int) $record->auh_checked_by_id);
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();
        $this->assertSame(['teacher_submission', 'auh_check', 'cid_chief_check'], $this->stages($record));
    }

    public function test_acidaa_cannot_check_a_record_that_has_a_regular_unit_head(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $acidaa = $this->makeAcidaa();
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($acidaa)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
        $this->actingAs($acidaa)->get(route('class-records.page.show', $record->id))->assertForbidden();
        $this->assertSame($auh->id, app(\App\Services\ClassRecord\ClassRecordSignoffService::class)->auhApprover($record)->id);
    }

    public function test_unit_head_teacher_without_an_acidaa_leaves_the_record_to_admins(): void
    {
        $teacher = $this->unitHeadTeacher();
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->assertNull(app(\App\Services\ClassRecord\ClassRecordSignoffService::class)->auhApprover($record));
        $this->actingAs($teacher)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
    }

    public function test_acidaa_who_teaches_the_record_cannot_check_it(): void
    {
        $teacher = $this->unitHeadTeacher();
        $this->makeAcidaa($teacher);
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->assertNull(app(\App\Services\ClassRecord\ClassRecordSignoffService::class)->auhApprover($record));
        $this->actingAs($teacher)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
    }

    public function test_acidaa_is_not_granted_a_shared_record_that_another_unit_head_covers(): void
    {
        $headTeacher = $this->unitHeadTeacher();
        $coTeacher = User::factory()->create();
        $auh = $this->unitHeadFor($coTeacher);
        $acidaa = $this->makeAcidaa();
        $record = $this->makeRecord($headTeacher, status: 'submitted');
        ClassRecordTeacher::create(['class_record_id' => $record->id, 'user_id' => $coTeacher->id, 'subject_id' => $record->subject_id]);

        $this->actingAs($acidaa)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
    }

    public function test_four_stage_chain_runs_in_order_and_signs_each_stage_once(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $acidaa = $this->makeAcidaa();
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $signoff = app(\App\Services\ClassRecord\ClassRecordSignoffService::class);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();
        $this->actingAs($acidaa)->postJson(route('class-records.check-acidaa', $record->id))->assertForbidden(); // AUH first
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();

        $this->assertSame('awaiting_acidaa', $signoff->stage($record->fresh()));
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertForbidden(); // not before the ACIDAA
        $this->actingAs($auh)->postJson(route('class-records.check-acidaa', $record->id))->assertForbidden();
        $this->actingAs($acidaa)->get(route('class-records.page.show', $record->id))->assertOk();

        $this->actingAs($acidaa)->postJson(route('class-records.check-acidaa', $record->id))->assertOk();
        $this->actingAs($acidaa)->postJson(route('class-records.check-acidaa', $record->id))->assertForbidden();
        $this->assertSame('awaiting_cid', $signoff->stage($record->fresh()));

        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();
        $record->refresh();
        $this->assertSame($acidaa->id, (int) $record->acidaa_checked_by_id);
        $this->assertSame(['teacher_submission', 'auh_check', 'acidaa_check', 'cid_chief_check'], $this->stages($record));

        $footer = app(\App\Services\ClassRecord\ClassRecordFooterBuilder::class)->build($record, $this->makeQuarter($record));
        $this->assertSame(['prepared', 'auh', 'acidaa', 'cid'], array_column($footer['signatories'], 'key'));
    }

    public function test_a_record_already_awaiting_the_cid_chief_goes_through_the_acidaa(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $acidaa = $this->makeAcidaa();
        $cid = $this->cidChief();
        $admin = $this->adminUser();
        $record = $this->makeRecord($teacher, status: 'submitted');
        $record->forceFill(['auh_checked_at' => now(), 'auh_checked_by_id' => User::factory()->create()->id])->save();

        $this->assertSame('awaiting_acidaa', app(\App\Services\ClassRecord\ClassRecordSignoffService::class)->stage($record->fresh()));
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertForbidden();
        $this->actingAs($acidaa)->postJson(route('class-records.check-acidaa', $record->id))->assertOk();
        $this->actingAs($admin)->postJson(route('class-records.check', $record->id))->assertOk(); // admins keep their bypass
    }

    public function test_records_checked_before_the_stage_existed_keep_three_signatories(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $this->makeAcidaa();
        $record = $this->makeRecord($teacher, status: 'checked');
        $record->forceFill(['submitted_at' => now(), 'auh_checked_at' => now(), 'checked_at' => now()])->save();

        $footer = app(\App\Services\ClassRecord\ClassRecordFooterBuilder::class)->build($record->fresh(), $this->makeQuarter($record));

        $this->assertSame(['prepared', 'auh', 'cid'], array_column($footer['signatories'], 'key'));
    }

    public function test_the_stage_is_skipped_without_a_usable_acidaa(): void
    {
        $signoff = app(\App\Services\ClassRecord\ClassRecordSignoffService::class);
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher, status: 'submitted');

        // Nobody holds the designation.
        $this->assertFalse($signoff->needsAcidaaStage($record));
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();

        // The ACIDAA teaches the record.
        $acidaaTeacher = $this->makeAcidaa();
        $own = $this->makeRecord($acidaaTeacher, status: 'submitted');
        $this->assertFalse($signoff->needsAcidaaStage($own));

        // The ACIDAA already checked as the unit's AUH.
        $headTeacher = User::factory()->create();
        $office = Office::create(['name' => 'Unit '.uniqid(), 'unit_head' => $acidaaTeacher->id]);
        $headTeacher->forceFill(['office_id' => $office->id])->save();
        $theirs = $this->makeRecord($headTeacher, status: 'submitted');
        $this->actingAs($acidaaTeacher)->postJson(route('class-records.check-auh', $theirs->id))->assertOk();
        $this->assertFalse($signoff->needsAcidaaStage($theirs->fresh()));
    }

    public function test_unit_head_teachers_record_keeps_three_signatories(): void
    {
        $teacher = $this->unitHeadTeacher();
        $this->makeAcidaa();
        $record = $this->makeRecord($teacher);

        $footer = app(\App\Services\ClassRecord\ClassRecordFooterBuilder::class)->build($record, $this->makeQuarter($record));

        $this->assertSame(['prepared', 'auh', 'cid'], array_column($footer['signatories'], 'key'));
        $this->assertSame('Assistant CID Chief for Academic Affairs', $footer['signatories'][1]['position']);
    }

    public function test_acidaa_cannot_open_a_record_that_has_not_reached_their_stage(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $acidaa = $this->makeAcidaa();
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($acidaa)->get(route('class-records.page.show', $record->id))->assertForbidden();
    }

    public function test_admin_can_finalize_without_the_auh_stage(): void
    {
        $teacher = User::factory()->create();
        $admin = $this->adminUser();
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($admin)->postJson(route('class-records.check', $record->id))->assertOk();

        $record->refresh();
        $this->assertSame('checked', $record->status);
        $this->assertNull($record->auh_checked_at);
        $sig = DigitalSignature::where('signable_type', ClassRecord::class)->where('signable_id', $record->id)->first();
        $this->assertSame('admin', $sig->metadata['acting_as'] ?? null);
    }

    public function test_admin_check_on_a_draft_record_is_422(): void
    {
        $record = $this->makeRecord(User::factory()->create());

        $this->actingAs($this->adminUser())->postJson(route('class-records.check', $record->id))->assertStatus(422);
    }

    public function test_page_exposes_signoff_state_for_the_viewer(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($auh)->get(route('class-records.page.show', $record->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('signoff.stage', 'awaiting_auh')
                ->where('signoff.canAuhCheck', true)
                ->where('signoff.canFinalCheck', false)
                ->where('hasPin', false));
    }

    public function test_an_admin_or_cid_chief_heading_an_unrelated_office_cannot_auh_check_outside_their_unit(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher, status: 'submitted');

        $admin = $this->adminUser();
        Office::create(['name' => 'Admin Unit '.uniqid(), 'unit_head' => $admin->id]);
        $this->actingAs($admin)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();

        $cid = $this->cidChief();
        Office::create(['name' => 'CID Unit '.uniqid(), 'unit_head' => $cid->id]);
        $this->actingAs($cid)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
    }

    public function test_a_cid_chief_who_did_the_auh_check_cannot_also_do_the_final_check(): void
    {
        $teacher = User::factory()->create();
        $cid = $this->cidChief();
        $office = Office::create(['name' => 'Unit '.uniqid(), 'unit_head' => $cid->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($cid)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertForbidden();
        $this->assertSame('submitted', $record->fresh()->status);
    }

    public function test_a_stale_second_check_is_rejected_and_signs_only_once(): void
    {
        $teacher = User::factory()->create();
        $admin = $this->adminUser();
        $record = $this->makeRecord($teacher, status: 'submitted');
        $service = app(\App\Services\ClassRecord\ClassRecordSignoffService::class);

        $first = ClassRecord::find($record->id);
        $second = ClassRecord::find($record->id);   // both loaded while still 'submitted' — a double-click / retry

        $service->finalCheck($first, $admin, null);
        try {
            $service->finalCheck($second, $admin, null);
            $this->fail('The second check should have been rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertSame(['cid_chief_check'], $this->stages($record));
    }
}
