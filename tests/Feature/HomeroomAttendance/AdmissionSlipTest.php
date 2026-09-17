<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdmissionSlipTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_form_fields_exist_on_class_admission_slips(): void
    {
        $this->assertTrue(Schema::hasColumns('class_admission_slips', [
            'offense_count',
            'inclusive_start_date',
            'inclusive_end_date',
            'attachment_type',
            'subjects_snapshot',
            'adviser_id',
            'notified_user_ids',
        ]));
    }

    public function test_admission_slip_exposes_offense_unit_and_attachment_type_labels(): void
    {
        $slip = AdmissionSlip::create([
            'student_id' => 1,
            'section_id' => 1,
            'infraction_date' => '2026-08-06',
            'infraction_type' => 'tardy',
            'excused_status' => 'excused',
            'attachment_type' => 'medical_certificate',
            'issued_by' => User::factory()->create()->id,
            'issued_at' => now(),
        ]);

        $this->assertSame('min/s', $slip->offense_unit_label);
        $this->assertSame('Medical Certificate', $slip->attachment_type_label);
    }

    public function test_admission_slip_notified_user_ids_cast_to_array(): void
    {
        $slip = AdmissionSlip::create([
            'student_id' => 1,
            'section_id' => 1,
            'infraction_date' => '2026-08-06',
            'infraction_type' => 'absence',
            'excused_status' => 'unexcused',
            'notified_user_ids' => [5, 9],
            'issued_by' => User::factory()->create()->id,
            'issued_at' => now(),
        ]);

        $slip->refresh();

        $this->assertSame([5, 9], $slip->notified_user_ids);
    }
}
