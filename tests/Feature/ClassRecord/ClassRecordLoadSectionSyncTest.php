<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Re-pointing a teaching load assignment to another section must carry the
 * teacher's class record with it — the wizard and AUH monitor match on
 * teacher + subject + section.
 */
class ClassRecordLoadSectionSyncTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private GradingOption $option;
    private User $teacher;
    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2026-01-15', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->teacher = User::factory()->create();
        $this->subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Biology 3 Level 2',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'science_core',
            'grade_level' => 11, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function makeSection(string $name): Section
    {
        return Section::create([
            'levelid' => 11, 'sectionname' => $name, 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    private function assign(Section $section, ?AcademicTerm $term = null): LoadAssignment
    {
        $term ??= $this->term;
        $load = FacultyLoad::firstOrCreate(
            ['user_id' => $this->teacher->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id],
            ['teaching_units' => 3, 'total_units' => 3, 'full_load_threshold' => 18, 'load_status' => 'underload'],
        );

        return LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $this->teacher->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id,
            'assignment_type' => 'teaching', 'subject_id' => $this->subject->id,
            'section_id' => $section->id, 'load_units' => 3,
        ]);
    }

    private function record(Section $section, string $status = 'draft'): ClassRecord
    {
        return ClassRecord::create([
            'subject_id' => $this->subject->id, 'section_id' => $section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $this->subject->name,
            'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
            'teacher_id' => $this->teacher->id, 'status' => $status,
        ]);
    }

    public function test_record_follows_load_assignment_to_new_section(): void
    {
        $mars = $this->makeSection('Mars');
        $bio = $this->makeSection('SCI-BIO3L2-G11-1');
        $la = $this->assign($mars);
        $record = $this->record($mars);

        $la->update(['section_id' => $bio->id]);

        $record->refresh();
        $this->assertSame($bio->id, $record->section_id);
        $this->assertSame('G-11 SCI-BIO3L2-G11-1', $record->year_level_section);
    }

    public function test_unrelated_load_update_leaves_record_alone(): void
    {
        $mars = $this->makeSection('Mars');
        $la = $this->assign($mars);
        $record = $this->record($mars);

        $la->update(['load_units' => 4]);

        $this->assertSame($mars->id, $record->fresh()->section_id);
    }

    public function test_archived_record_is_not_moved(): void
    {
        $mars = $this->makeSection('Mars');
        $bio = $this->makeSection('SCI-BIO3L2-G11-1');
        $la = $this->assign($mars);
        $archived = $this->record($mars, 'archived');

        $la->update(['section_id' => $bio->id]);

        $this->assertSame($mars->id, $archived->fresh()->section_id);
    }

    public function test_existing_record_at_target_section_blocks_the_move(): void
    {
        $mars = $this->makeSection('Mars');
        $bio = $this->makeSection('SCI-BIO3L2-G11-1');
        $la = $this->assign($mars);
        $old = $this->record($mars);
        $existing = $this->record($bio);

        $la->update(['section_id' => $bio->id]);

        $this->assertSame($mars->id, $old->fresh()->section_id);
        $this->assertSame($bio->id, $existing->fresh()->section_id);
    }

    public function test_record_stays_when_another_assignment_still_holds_old_section(): void
    {
        $mars = $this->makeSection('Mars');
        $bio = $this->makeSection('SCI-BIO3L2-G11-1');
        $la = $this->assign($mars);
        $secondTerm = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '2nd Semester', 'term_type' => '2nd_semester',
            'start_date' => '2026-01-16', 'end_date' => '2026-06-30', 'is_current' => false,
        ]);
        $this->assign($mars, $secondTerm);
        $record = $this->record($mars);

        $la->update(['section_id' => $bio->id]);

        $this->assertSame($mars->id, $record->fresh()->section_id);
    }
}
