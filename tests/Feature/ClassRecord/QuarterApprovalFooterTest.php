<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordFooterBuilder;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalFooterTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;
    private User $teacher;
    private User $auh;
    private User $acidaa;
    private User $cid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
        $this->teacher = User::factory()->create(['name' => 'Tess Teacher']);
        $this->auh = $this->unitHeadFor($this->teacher);
        $this->acidaa = $this->makeAcidaa(User::factory()->create(['name' => 'Alma Acidaa']));
        $this->cid = $this->cidChief();
    }

    private function footer($record, int $q): array
    {
        $quarter = ClassRecordQuarter::firstOrCreate(['class_record_id' => $record->id, 'quarter' => $q], ['is_locked' => false]);

        return app(ClassRecordFooterBuilder::class)->build($record->fresh(), $quarter->fresh());
    }

    private function approve($a, ...$people): void
    {
        foreach ($people as $p) {
            $this->svc->approve($a->fresh(), $p, null);
        }
    }

    public function test_an_approved_quarter_prints_all_four_signatories_with_their_dates(): void
    {
        $record = $this->makeRecord($this->teacher);
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $this->approve($a, $this->auh, $this->acidaa, $this->cid);

        $f = $this->footer($record, 1);

        $this->assertCount(4, $f['signatories']);
        foreach ($f['signatories'] as $row) {
            $this->assertTrue($row['signed'], $row['key']);
            $this->assertFalse($row['pending'], $row['key']);
            $this->assertNotNull($row['signed_at']);
        }
        $this->assertTrue($f['has_signature']);
        $this->assertStringContainsStringIgnoringCase('ALMA', $f['signatories'][2]['name']);
        $this->assertNotSame('', $f['signatories'][3]['dates'][1]['value']);
        $this->assertStringContainsString('/verify/doc/class-record-quarter/'.$a->id, $f['verify_url']);
    }

    public function test_a_quarter_that_was_never_submitted_prints_the_unsigned_template_even_when_another_quarter_is_approved(): void
    {
        $record = $this->makeRecord($this->teacher);
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $this->approve($a, $this->auh, $this->acidaa, $this->cid);

        $f = $this->footer($record, 2);

        $this->assertFalse($f['has_signature']);
        foreach ($f['signatories'] as $row) {
            $this->assertFalse($row['signed'], $row['key']);
            $this->assertFalse($row['pending'], $row['key']);
        }
    }

    public function test_a_quarter_in_review_shows_the_signed_steps_and_marks_the_rest_pending(): void
    {
        $record = $this->makeRecord($this->teacher);
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $this->approve($a, $this->auh);

        $rows = collect($this->footer($record, 1)['signatories'])->keyBy('key');

        $this->assertTrue($rows['prepared']['signed']);
        $this->assertTrue($rows['auh']['signed']);
        $this->assertFalse($rows['acidaa']['signed']);
        $this->assertTrue($rows['acidaa']['pending']);
        $this->assertTrue($rows['cid']['pending']);
        $this->assertFalse($rows['prepared']['pending']);
    }

    public function test_a_returned_or_reopened_quarter_does_not_print_old_signatures(): void
    {
        $record = $this->makeRecord($this->teacher);
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $this->svc->returnToTeacher($a, $this->auh, 'Fix it');

        $this->assertFalse($this->footer($record, 1)['has_signature']);

        $b = $this->svc->submit($record->fresh(), 1, $this->teacher, null);
        $this->approve($b, $this->auh, $this->acidaa, $this->cid);
        $u = $this->svc->requestUnlock($record->fresh(), 1, $this->teacher, 'Correct a score', null);
        $this->approve($u, $this->auh, $this->acidaa, $this->cid);

        $this->assertFalse($this->footer($record, 1)['has_signature']);     // reopened: the old approval is stale
    }

    public function test_a_second_cycle_prints_only_that_cycles_signatures(): void
    {
        $record = $this->makeRecord($this->teacher);
        $first = $this->svc->submit($record, 1, $this->teacher, null);
        $this->approve($first, $this->auh, $this->acidaa, $this->cid);
        $u = $this->svc->requestUnlock($record->fresh(), 1, $this->teacher, 'Correct a score', null);
        $this->approve($u, $this->auh, $this->acidaa, $this->cid);
        $second = $this->svc->submit($record->fresh(), 1, $this->teacher, null);
        $this->approve($second, $this->auh);

        $rows = collect($this->footer($record, 1)['signatories'])->keyBy('key');

        $this->assertTrue($rows['prepared']['signed']);
        $this->assertTrue($rows['auh']['signed']);
        $this->assertFalse($rows['cid']['signed']);                 // cycle 1's CID signature must not leak in
        $this->assertStringContainsString('/class-record-quarter/'.$second->id, $this->footer($record, 1)['verify_url']);
    }

    public function test_a_backfilled_legacy_quarter_keeps_printing_from_the_record_level_signoff(): void
    {
        $record = $this->makeRecord($this->teacher, status: 'submitted');
        // the record-level flow as it existed before per-quarter approval
        $record->update(['submitted_at' => now()->subDay(), 'auh_checked_at' => now(), 'auh_checked_by_id' => $this->auh->id]);
        app(\App\Services\DigitalSignatureService::class)->sign($this->teacher, \App\Models\ClassRecord\ClassRecord::class, $record->id, 'Class Record', 'x', ['stage' => 'teacher_submission']);
        app(\App\Services\DigitalSignatureService::class)->sign($this->auh, \App\Models\ClassRecord\ClassRecord::class, $record->id, 'Class Record', 'x', ['stage' => 'auh_check']);
        $this->artisan('class-records:backfill-quarter-approvals')->assertExitCode(0);
        $this->assertTrue(Approval::where('class_record_id', $record->id)->value('legacy_record_signoff'));

        $rows = collect($this->footer($record, 1)['signatories'])->keyBy('key');

        $this->assertTrue($rows['prepared']['signed']);
        $this->assertTrue($rows['auh']['signed']);
    }

    public function test_the_public_verification_page_resolves_for_a_quarter_and_for_a_record(): void
    {
        $record = $this->makeRecord($this->teacher);
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $this->approve($a, $this->auh);

        $this->get(route('document.verify.doc', ['type' => 'class-record-quarter', 'id' => $a->id]))
            ->assertOk()->assertSee('Class Record Quarter');
        $this->get(route('document.verify.doc', ['type' => 'class-record', 'id' => $record->id]))->assertOk();
    }
}
