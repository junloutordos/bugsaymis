<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\HomeroomAttendance\StudentInfractionNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdmissionSlipRequestSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_have_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('admission_slip_requests', [
            'student_id', 'section_id', 'school_year_id', 'items', 'reason', 'attachment_type',
            'supporting_document_path', 'status', 'reviewed_by', 'reviewed_at', 'decision_note', 'admission_slip_ids',
        ]));
        $this->assertTrue(Schema::hasColumns('student_infraction_notices', ['student_id', 'item_key', 'notified_at']));
    }

    public function test_request_casts_items_and_defaults_to_pending(): void
    {
        $req = AdmissionSlipRequest::create([
            'student_id' => 1, 'section_id' => 2, 'school_year_id' => 3,
            'items' => [['type' => 'homeroom', 'reference_id' => 9, 'date' => '2026-08-12', 'infraction_type' => 'absence']],
            'reason' => 'Fever',
        ])->fresh();

        $this->assertSame('pending', $req->status);
        $this->assertSame('absence', $req->items[0]['infraction_type']);
        $this->assertCount(1, AdmissionSlipRequest::pending()->get());
    }

    public function test_notice_is_unique_per_student_and_item(): void
    {
        StudentInfractionNotice::create(['student_id' => 1, 'item_key' => 'homeroom:5', 'notified_at' => now()]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        StudentInfractionNotice::create(['student_id' => 1, 'item_key' => 'homeroom:5', 'notified_at' => now()]);
    }
}
