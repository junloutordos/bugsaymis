<?php

namespace Tests\Feature\Registrar;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\Registrar\StudentEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentEnrollmentWithdrawnStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_enrollment_status_column_accepts_withdrawn_and_labels_it(): void
    {
        $schoolYear = SchoolYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'is_current' => true,
            'status' => 'active',
        ]);

        $enrollment = StudentEnrollment::create([
            'student_id' => 9001,
            'school_year_id' => $schoolYear->id,
            'section_id' => null,
            'grade_level' => 7,
            'enrollment_type' => 'new',
            'status' => 'withdrawn',
            'enrollment_date' => '2026-07-20',
        ]);

        $this->assertSame('withdrawn', $enrollment->fresh()->status);
        $this->assertSame('Withdrawn', $enrollment->statusLabel());
    }
}
