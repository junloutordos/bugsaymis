<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalSchemaTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_table_has_the_spec_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('class_record_quarter_approvals', [
            'class_record_id', 'class_record_quarter_id', 'quarter', 'type', 'cycle', 'status',
            'requested_by_id', 'requested_at', 'reason', 'auh_user_id', 'acidaa_user_id',
            'auh_by_id', 'auh_at', 'acidaa_by_id', 'acidaa_at', 'cid_by_id', 'cid_at',
            'cascade_quarters', 'content_hash', 'acting_as', 'last_reminded_at', 'reminder_count',
            'legacy_record_signoff',
        ]));
    }

    public function test_model_open_scope_and_relations(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record, 1);

        $row = ClassRecordQuarterApproval::create([
            'class_record_id' => $record->id, 'class_record_quarter_id' => $quarter->id, 'quarter' => 1,
            'type' => ClassRecordQuarterApproval::TYPE_SUBMISSION, 'cycle' => 1,
            'status' => ClassRecordQuarterApproval::STATUS_AWAITING_AUH,
            'requested_by_id' => $teacher->id, 'requested_at' => now(),
        ]);

        $this->assertTrue($row->isOpen());
        $this->assertSame(1, ClassRecordQuarterApproval::open()->count());
        $this->assertSame($teacher->id, $row->requestedBy->id);
        $this->assertSame(1, $record->quarterApprovals()->count());

        $row->update(['status' => ClassRecordQuarterApproval::STATUS_APPROVED]);
        $this->assertFalse($row->fresh()->isOpen());
    }

    public function test_cycle_is_unique_per_record_quarter_and_type(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record, 1);
        $attrs = [
            'class_record_id' => $record->id, 'class_record_quarter_id' => $quarter->id, 'quarter' => 1,
            'type' => 'submission', 'cycle' => 1, 'status' => 'awaiting_auh',
            'requested_by_id' => $teacher->id, 'requested_at' => now(),
        ];
        ClassRecordQuarterApproval::create($attrs);

        $this->expectException(\Illuminate\Database\QueryException::class);
        ClassRecordQuarterApproval::create($attrs);
    }
}
