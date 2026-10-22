<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ERR-2026-0168: a shared PEHM record is stored under its creator's teacher_id,
 * so the AUH monitor showed every co-teacher's row as "Not Created".
 */
class ClassRecordMonitorSharedPehmTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private GradingOption $option;
    private Section $section;
    private User $head;
    private Office $office;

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
        $this->section = Section::create([
            'levelid' => 7, 'sectionname' => 'Sec-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
        $this->head = User::factory()->create();
        $this->office = Office::create(['name' => 'PEHM-VE '.uniqid(), 'unit_head' => $this->head->id]);
    }

    private function teacher(bool $inUnit = true): User
    {
        return User::factory()->create(['office_id' => $inUnit ? $this->office->id : null]);
    }

    private function subject(string $name): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'S-'.uniqid(), 'name' => $name,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 7, 'subject_group' => 'PEHM', 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function assign(User $teacher, Subject $subject): void
    {
        $load = FacultyLoad::create([
            'user_id' => $teacher->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'teaching_units' => 3, 'total_units' => 3, 'full_load_threshold' => 18, 'load_status' => 'underload',
        ]);
        LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $teacher->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $this->section->id, 'load_units' => 3,
        ]);
    }

    /** A shared "PEHM 1" record created by $creator, co-taught by every [teacher => subject] pair. */
    private function sharedRecord(User $creator, Subject $creatorSubject, array $coTeachers): ClassRecord
    {
        $record = ClassRecord::create([
            'subject_id' => $creatorSubject->id, 'section_id' => $this->section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => 'PEHM 1',
            'year_level_section' => "G-7 {$this->section->sectionname}",
            'teacher_id' => $creator->id, 'status' => 'draft',
        ]);
        foreach ($coTeachers as [$user, $subject]) {
            ClassRecordTeacher::create([
                'class_record_id' => $record->id, 'subject_id' => $subject->id,
                'user_id' => $user->id, 'is_primary' => $user->id === $creator->id,
            ]);
        }

        return $record;
    }

    private function rows(User $viewer)
    {
        $props = $this->actingAs($viewer)->get(route('class-records.monitor.index'))
            ->assertOk()->viewData('page')['props'];

        return collect($props['rows']);
    }

    public function test_every_co_teacher_row_links_to_the_shared_record(): void
    {
        [$pe, $health, $music] = [$this->subject('PE 1'), $this->subject('Health 1'), $this->subject('Music 1')];
        [$peT, $healthT, $musicT] = [$this->teacher(), $this->teacher(), $this->teacher()];
        foreach ([[$peT, $pe], [$healthT, $health], [$musicT, $music]] as [$t, $s]) {
            $this->assign($t, $s);
        }
        $record = $this->sharedRecord($peT, $pe, [[$peT, $pe], [$healthT, $health], [$musicT, $music]]);

        $rows = $this->rows($this->head);

        $this->assertCount(3, $rows);
        $this->assertSame([$record->id], $rows->pluck('class_record_id')->unique()->values()->all());
        $this->assertSame(['draft'], $rows->pluck('status')->unique()->values()->all());
    }

    public function test_unit_head_sees_a_shared_record_created_outside_the_unit(): void
    {
        [$pe, $health] = [$this->subject('PE 1'), $this->subject('Health 1')];
        $outsider = $this->teacher(inUnit: false);
        $healthT = $this->teacher();
        $this->assign($healthT, $health);
        $record = $this->sharedRecord($outsider, $pe, [[$outsider, $pe], [$healthT, $health]]);

        $rows = $this->rows($this->head);

        $this->assertCount(1, $rows);
        $this->assertSame($record->id, $rows->first()['class_record_id']);
        $this->assertSame('draft', $rows->first()['status']);
    }

    public function test_single_teacher_records_and_missing_records_are_unchanged(): void
    {
        $math = $this->subject('Math 7');
        $mathT = $this->teacher();
        $this->assign($mathT, $math);

        $this->assertSame('not_created', $this->rows($this->head)->first()['status']);

        $record = ClassRecord::create([
            'subject_id' => $math->id, 'section_id' => $this->section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => 'Math 7',
            'year_level_section' => 'G-7 X', 'teacher_id' => $mathT->id, 'status' => 'draft',
        ]);

        $row = $this->rows($this->head)->first();
        $this->assertSame($record->id, $row['class_record_id']);
        $this->assertSame('draft', $row['status']);
    }
}
