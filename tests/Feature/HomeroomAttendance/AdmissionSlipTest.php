<?php

namespace Tests\Feature\HomeroomAttendance;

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
}
