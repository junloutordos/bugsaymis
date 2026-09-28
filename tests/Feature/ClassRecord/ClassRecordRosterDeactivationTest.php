<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordRosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassRecordRosterDeactivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_deactivates_only_the_students_active_rows_in_the_given_school_year(): void
    {
        $currentSY = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $pastSY = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-07-01', 'end_date' => '2026-06-30',
            'is_current' => false, 'status' => 'active',
        ]);

        $section = Section::create([
            'levelid' => 7, 'sectionname' => 'Lithium', 'syid' => 2026,
            'school_year_id' => $currentSY->id, 'capacity' => 30, 'is_active' => true,
        ]);
        $subject = Subject::create([
            'school_year_id' => $currentSY->id,
            'code' => 'MATH7', 'name' => 'Math 7', 'credit_units' => 3, 'lecture_hours' => 3,
            'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 7,
            'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $teacher = User::factory()->create();
        $option = GradingOption::create(['name' => 'Standard', 'is_active' => true]);

        $currentRecord = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id,
            'grading_option_id' => $option->id, 'school_year_id' => $currentSY->id,
            'school_year' => $currentSY->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);
        $pastRecord = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id,
            'grading_option_id' => $option->id, 'school_year_id' => $pastSY->id,
            'school_year' => $pastSY->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'checked',
        ]);

        $currentQuarter = ClassRecordQuarter::create(['class_record_id' => $currentRecord->id, 'quarter' => 1, 'is_locked' => false]);
        $pastQuarter = ClassRecordQuarter::create(['class_record_id' => $pastRecord->id, 'quarter' => 4, 'is_locked' => true]);

        $studentId = 9001;

        $currentRow = ClassRecordStudent::create([
            'class_record_quarter_id' => $currentQuarter->id, 'student_id' => $studentId,
            'family_name' => 'Reyes', 'given_name' => 'Ana', 'sequence_number' => 1, 'is_active' => true,
        ]);
        $pastRow = ClassRecordStudent::create([
            'class_record_quarter_id' => $pastQuarter->id, 'student_id' => $studentId,
            'family_name' => 'Reyes', 'given_name' => 'Ana', 'sequence_number' => 1, 'is_active' => true,
        ]);
        $otherStudentRow = ClassRecordStudent::create([
            'class_record_quarter_id' => $currentQuarter->id, 'student_id' => 9002,
            'family_name' => 'Cruz', 'given_name' => 'Ben', 'sequence_number' => 2, 'is_active' => true,
        ]);

        $count = (new ClassRecordRosterService())->deactivateForStudent($studentId, $currentSY->id);

        $this->assertSame(1, $count);
        $this->assertFalse($currentRow->fresh()->is_active);
        $this->assertTrue($pastRow->fresh()->is_active, 'A past school year row must not be touched.');
        $this->assertTrue($otherStudentRow->fresh()->is_active, 'A different student\'s row must not be touched.');
    }
}
