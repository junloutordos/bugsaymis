<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalBackfillTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_backfill_maps_each_legacy_stage_and_is_idempotent(): void
    {
        $t1 = User::factory()->create();
        $this->unitHeadFor($t1);
        $r1 = $this->makeRecord($t1, status: 'submitted');           // waiting for the AUH
        $r1->update(['submitted_at' => now()->subDay()]);

        $t2 = User::factory()->create();
        $auh2 = $this->unitHeadFor($t2);
        $this->makeAcidaa();
        $r2 = $this->makeRecord($t2, status: 'submitted');          // AUH done, ACIDAA stage next
        $r2->update(['submitted_at' => now()->subDay(), 'auh_checked_at' => now(), 'auh_checked_by_id' => $auh2->id]);

        $t3 = User::factory()->create();
        $auh3 = $this->unitHeadFor($t3);
        $r3 = $this->makeRecord($t3, status: 'submitted');          // AUH done and ACIDAA already done -> CID next
        $r3->update(['submitted_at' => now()->subDay(), 'auh_checked_at' => now(), 'auh_checked_by_id' => $auh3->id,
            'acidaa_checked_at' => now(), 'acidaa_checked_by_id' => User::factory()->create()->id]);

        $draft = $this->makeRecord(User::factory()->create());
        $checked = $this->makeRecord(User::factory()->create(), status: 'checked');

        $this->artisan('class-records:backfill-quarter-approvals')->assertExitCode(0);
        $this->artisan('class-records:backfill-quarter-approvals')->assertExitCode(0);   // idempotent

        $this->assertSame(3, Approval::count());
        $this->assertSame('awaiting_auh', Approval::where('class_record_id', $r1->id)->value('status'));
        $this->assertSame('awaiting_acidaa', Approval::where('class_record_id', $r2->id)->value('status'));
        $this->assertSame('awaiting_cid', Approval::where('class_record_id', $r3->id)->value('status'));
        $this->assertSame(0, Approval::where('class_record_id', $draft->id)->count());
        $this->assertSame(0, Approval::where('class_record_id', $checked->id)->count());

        $a2 = Approval::where('class_record_id', $r2->id)->first();
        $this->assertSame(1, $a2->quarter);
        $this->assertSame(1, $a2->cycle);
        $this->assertSame('submission', $a2->type);
        $this->assertTrue($a2->legacy_record_signoff);
        $this->assertSame($auh2->id, (int) $a2->auh_by_id);
        $this->assertNotNull($a2->auh_at);
        $this->assertSame(64, strlen($a2->content_hash));

        $this->assertTrue((bool) ClassRecordQuarter::where('class_record_id', $r1->id)->where('quarter', 1)->value('is_locked'));
        $this->assertSame(0, ClassRecordQuarter::where('class_record_id', $r1->id)->whereIn('quarter', [2, 3, 4])->where('is_locked', true)->count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $t = User::factory()->create();
        $this->unitHeadFor($t);
        $r = $this->makeRecord($t, status: 'submitted');
        $r->update(['submitted_at' => now()]);

        $this->artisan('class-records:backfill-quarter-approvals', ['--dry-run' => true])
            ->expectsOutputToContain('awaiting_auh')
            ->assertExitCode(0);

        $this->assertSame(0, Approval::count());
        $this->assertSame(0, ClassRecordQuarter::where('class_record_id', $r->id)->count());
    }

    public function test_only_current_school_year_submitted_records_are_backfilled(): void
    {
        $t = User::factory()->create();
        $old = \App\Models\FacultyLoading\SchoolYear::create([
            'name' => '2024-2025', 'start_date' => '2024-08-01', 'end_date' => '2025-06-30', 'is_current' => false, 'status' => 'inactive',
        ]);
        $r = $this->makeRecord($t, status: 'submitted');
        $r->update(['school_year_id' => $old->id, 'submitted_at' => now()]);

        $this->artisan('class-records:backfill-quarter-approvals')->assertExitCode(0);

        $this->assertSame(0, Approval::count());
    }
}
