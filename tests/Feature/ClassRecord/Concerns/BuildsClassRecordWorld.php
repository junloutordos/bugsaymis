<?php

namespace Tests\Feature\ClassRecord\Concerns;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

trait BuildsClassRecordWorld
{
    private SchoolYear $sy;
    private GradingOption $option;
    private GradingCategory $category;

    protected function setUpWorld(): void
    {
        // ClassRecordCheckedMail renders emails.document_status, which now requires a Document Tracking
        // $document (pre-existing bug) — fake mail so sign-off tests exercise only the sign-off flow.
        \Illuminate\Support\Facades\Mail::fake();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2026-01-15', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->category = GradingCategory::create([
            'grading_option_id' => $this->option->id, 'name' => 'Formative', 'code' => 'FA',
            'weight' => 1.0, 'max_assessments' => 10, 'sort_order' => 1,
        ]);
    }

    protected function makeSection(): Section
    {
        return Section::create([
            'levelid' => 8, 'sectionname' => 'Section-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    protected function makeSubject(): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Subject 1',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    protected function makeRecord(User $teacher, ?Section $section = null, ?Subject $subject = null, string $status = 'draft'): ClassRecord
    {
        $section ??= $this->makeSection();
        $subject ??= $this->makeSubject();

        return ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => $status,
        ]);
    }

    protected function makeQuarter(ClassRecord $record, int $q = 1): ClassRecordQuarter
    {
        return ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id,
            'quarter' => $q, 'is_locked' => false,
        ]);
    }

    protected function cidChief(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'CID Chief'])->id);
        $this->seatCidChiefDesignation($user);

        return $user->fresh();
    }

    /** An Academic Unit Head — an Office whose unit_head is this user — with $teacher placed in that office. */
    protected function unitHeadFor(User $teacher): User
    {
        $head = User::factory()->create();
        $office = Office::create(['name' => 'Unit '.uniqid(), 'unit_head' => $head->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();

        return $head;
    }

    /** Seats $user (or a new user) as the current school year's ACIDAA. */
    protected function makeAcidaa(?User $user = null): User
    {
        return $this->seatDesignation('ACIDAA', 'Assistant CID Chief for Academic Affairs', $user);
    }

    /** Seats $user as the current school year's holder of the CID-Chief designation (Supervisory). */
    protected function seatCidChiefDesignation(?User $user = null): User
    {
        return $this->seatDesignation('CID-Chief', 'Curriculum and Instruction Division Chief', $user);
    }

    private function seatDesignation(string $code, string $name, ?User $user): User
    {
        $user ??= User::factory()->create();
        $category = \App\Models\FacultyLoading\DesignationCategory::firstOrCreate(
            ['code' => 'SUPV'],
            ['name' => 'Supervisory', 'description' => 'Supervisory roles', 'sort_order' => 11, 'is_active' => true],
        );
        $designation = \App\Models\FacultyLoading\Designation::firstOrCreate(
            ['code' => $code],
            ['designation_category_id' => $category->id, 'name' => $name,
                'load_units' => 9, 'assignment_type' => 'admin', 'is_active' => true],
        );
        $term = \App\Models\FacultyLoading\AcademicTerm::where('school_year_id', $this->sy->id)->first();
        $load = \App\Models\FacultyLoading\FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id,
        ]);
        \App\Models\FacultyLoading\LoadAssignment::create([
            'faculty_load_id' => $load->id, 'academic_term_id' => $term->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'designation_id' => $designation->id,
            'assignment_type' => 'admin', 'load_units' => 9,
        ]);

        return $user;
    }

    /**
     * Seats $user (or a new user) as the Homeroom Coordinator of $section for the current term —
     * an HR_ADV designation tied to the section, exactly what AdvisoryScheduleScopeService resolves.
     */
    protected function makeCoordinator(Section $section, ?User $user = null): User
    {
        $user ??= User::factory()->create();
        $category = \App\Models\FacultyLoading\DesignationCategory::firstOrCreate(
            ['code' => 'HR_ADV'],
            ['name' => 'HR_ADV', 'is_active' => true],
        );
        $designation = \App\Models\FacultyLoading\Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section->id,
            'code' => 'HRA-'.uniqid(), 'name' => 'Homeroom Adviser '.$section->sectionname, 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $term = \App\Models\FacultyLoading\AcademicTerm::where('school_year_id', $this->sy->id)->first();
        $load = \App\Models\FacultyLoading\FacultyLoad::firstOrCreate([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id,
        ]);
        \App\Models\FacultyLoading\LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id,
            'academic_term_id' => $term->id, 'assignment_type' => 'admin', 'section_id' => $section->id,
            'load_units' => 3, 'description' => 'Homeroom', 'designation_id' => $designation->id,
        ]);

        return $user->fresh();
    }

    /**
     * Seats $user (or a new user) as the grade-wide Homeroom Coordinator (COORD-HRG7&8) for the current term —
     * a section-less designation covering every Grade 7 and 8 section, which is what may WRITE the Setup tab.
     */
    protected function makeGradeCoordinator(?User $user = null): User
    {
        $user ??= User::factory()->create();
        $category = \App\Models\FacultyLoading\DesignationCategory::firstOrCreate(
            ['code' => 'HR_COORD'],
            ['name' => 'HR_COORD', 'is_active' => true],
        );
        $designation = \App\Models\FacultyLoading\Designation::create([
            'designation_category_id' => $category->id, 'section_id' => null,
            'code' => 'COORD-HRG7&8', 'name' => 'Homeroom Coordinator G7&8', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $term = \App\Models\FacultyLoading\AcademicTerm::where('school_year_id', $this->sy->id)->first();
        $load = \App\Models\FacultyLoading\FacultyLoad::firstOrCreate([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id,
        ]);
        \App\Models\FacultyLoading\LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id,
            'academic_term_id' => $term->id, 'assignment_type' => 'admin',
            'load_units' => 3, 'description' => 'Homeroom Coordinator', 'designation_id' => $designation->id,
        ]);

        return $user->fresh();
    }

    protected function adminUser(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'class-records.admin'],
            ['module' => 'Class Records', 'description' => 'Admin'],
        );
        $role = Role::create(['name' => 'ClassRecordAdmin_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    /** The "Administrator" role — the only user who may act on any approval stage or submit for anyone. */
    protected function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $user->fresh();
    }

    /** A CID Chief exactly as the seeder grants it: role plus the class-records.admin permission. */
    protected function seededCidChief(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'class-records.admin'],
            ['module' => 'Class Records', 'description' => 'Admin'],
        );
        $role = Role::firstOrCreate(['name' => 'CID Chief']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }
}
