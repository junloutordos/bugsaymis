<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\Role;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Creating a class record makes you its teacher, with the section's student list. So it takes that subject
 * (and section) in your teaching load. Administrators may create for anyone.
 */
class ClassRecordCreateAccessTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private Subject $math;
    private Section $section;
    private Section $otherSection;
    private GradingOption $option;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $this->term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true]);
        $this->math = $this->subject('Mathematics 1', 'MATH1', 'lecture');
        $this->section = Section::create(['sectionname' => 'Ruby', 'levelid' => 7, 'school_year_id' => $this->sy->id, 'syid' => $this->sy->id]);
        $this->otherSection = Section::create(['sectionname' => 'Jade', 'levelid' => 7, 'school_year_id' => $this->sy->id, 'syid' => $this->sy->id]);
        $this->option = GradingOption::create(['name' => 'Standard', 'is_active' => true]);
    }

    private function subject(string $name, string $code, string $type): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => $code, 'name' => $name, 'credit_units' => 3, 'lecture_hours' => 3,
            'load_units' => 3, 'subject_type' => $type, 'grade_level' => 7, 'sessions_per_week' => 2, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function teacherOf(Subject $subject, ?Section $section): User
    {
        $user = User::factory()->create();
        $load = FacultyLoad::create(['user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id]);
        LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section?->id, 'load_units' => 3,
        ]);

        return $user;
    }

    private function payload(Subject $subject, ?Section $section, array $over = []): array
    {
        return $over + ['subject_id' => $subject->id, 'section_id' => $section?->id, 'grading_option_id' => $this->option->id];
    }

    private function create(User $as, array $payload)
    {
        return $this->actingAs($as)->postJson(route('class-records.store'), $payload);
    }

    public function test_a_teacher_creates_a_record_for_their_own_load(): void
    {
        $this->create($this->teacherOf($this->math, $this->section), $this->payload($this->math, $this->section))->assertCreated();
    }

    public function test_nobody_else_can_create_one_for_that_section(): void
    {
        $this->create(User::factory()->create(), $this->payload($this->math, $this->section))->assertForbidden();
        // Teaching the subject to another section is not enough.
        $this->create($this->teacherOf($this->math, $this->otherSection), $this->payload($this->math, $this->section))->assertForbidden();

        $this->assertSame(0, ClassRecord::count());
    }

    public function test_bulk_creation_skips_what_is_not_in_the_load(): void
    {
        $teacher = $this->teacherOf($this->math, $this->section);

        $response = $this->actingAs($teacher)->postJson(route('class-records.bulk-store'), [
            'grading_option_id' => $this->option->id,
            'items' => [
                ['subject_id' => $this->math->id, 'section_id' => $this->section->id],
                ['subject_id' => $this->math->id, 'section_id' => $this->otherSection->id],
            ],
        ]);

        $this->assertSame([$this->section->id], ClassRecord::pluck('section_id')->all());
        $this->assertCount(1, $response->json('skipped'));
    }

    public function test_an_elective_needs_the_subject_but_not_a_particular_section(): void
    {
        $elective = $this->subject('Robotics', 'ROBO', 'elective');

        $this->create($this->teacherOf($elective, null), $this->payload($elective, null))->assertCreated();
        $this->create(User::factory()->create(), $this->payload($elective, null))->assertForbidden();
    }

    public function test_an_administrator_can_create_for_a_teacher_without_the_load(): void
    {
        $admin = User::factory()->create();
        $role = Role::create(['name' => 'ClassRecordAdmin']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'class-records.admin'], ['module' => 'Class Records', 'description' => 'Admin']));
        $admin->roles()->attach($role);

        $this->create($admin, $this->payload($this->math, $this->section, ['teacher_id' => User::factory()->create()->id]))->assertCreated();
    }
}
