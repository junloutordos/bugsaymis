<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\Division;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\SCM\ScmSubjectGroupItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait BuildsScmWorld
{
    protected SchoolYear $sy;

    protected bool $scmS3Faked = false;

    protected AcademicTerm $term;

    protected Section $section;

    protected ScmSubjectGroup $group;

    protected function buildScmWorld(int $level = 7): void
    {
        $this->sy = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2026-06-01', 'end_date' => '2026-12-31', 'is_current' => true,
        ]);
        SchoolYearQuarter::create([
            'school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2026-07-01', 'end_date' => '2026-09-30',
        ]);
        $this->section = $this->makeScmSection($level);
        $this->group = ScmSubjectGroup::create([
            'school_year_id' => $this->sy->id, 'level_id' => $level, 'strand' => null, 'label' => "Grade {$level}",
        ]);
        $this->seedStanine();
    }

    protected function makeScmSection(int $level = 7, array $overrides = []): Section
    {
        return Section::create(array_merge([
            'levelid' => $level, 'sectionname' => 'Opal-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ], $overrides));
    }

    /** A simple monotone stanine table (39..100 → 4.5..1.0). Real values are irrelevant to SCM logic. */
    protected function seedStanine(): void
    {
        if (DB::table('stanine_lookup')->exists()) {
            return;
        }
        $rows = [];
        for ($pct = 100; $pct >= 39; $pct--) {
            $rows[] = [
                'percentage' => $pct, 'grade_equivalent' => round(1 + (100 - $pct) * (3.51 / 61), 3),
                'adjectival_equivalent' => $pct >= 75 ? 'Passed' : 'Failed', 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('stanine_lookup')->insert($rows);
    }

    protected function addSubjectItem(string $label, string $patterns, float $weight = 1.0, bool $smct = false, int $sort = 0): ScmSubjectGroupItem
    {
        return ScmSubjectGroupItem::create([
            'group_id' => $this->group->id, 'label' => $label, 'patterns' => $patterns,
            'weight' => $weight, 'in_smct' => $smct, 'sort' => $sort,
        ]);
    }

    /** @return int the new students.id */
    protected function makeScmStudent(string $last, string $first, string $sex = 'M', array $extra = []): int
    {
        return DB::table('students')->insertGetId(array_merge([
            'lastname' => $last, 'firstname' => $first, 'middlename' => 'X', 'sex' => $sex, 'batch' => '2026',
        ], $extra));
    }

    protected function enrollScm(int $studentId, ?Section $section = null, string $status = 'enrolled'): StudentEnrollment
    {
        $section ??= $this->section;

        return StudentEnrollment::create([
            'student_id' => $studentId, 'section_id' => $section->id, 'school_year_id' => $this->sy->id,
            'status' => $status, 'grade_level' => $section->levelid, 'enrollment_date' => '2026-06-15',
        ]);
    }

    /**
     * One class record with one numeric (or compliance) option, one category "Written Work" (weight 1.0), one
     * assessment (max $max) in quarter $quarterNo, and one score per student. Pass $existing to add another
     * quarter to an existing record (same option/category).
     *
     * @param  array<int,float|null>  $scoreByStudent  students.id => raw score (null = no score row)
     */
    protected function makeScmClassRecord(
        string $subjectName,
        array $scoreByStudent,
        bool $compliance = false,
        float $max = 100,
        int $quarterNo = 1,
        ?ClassRecord $existing = null,
    ): ClassRecord {
        if ($existing) {
            $record = $existing->loadMissing('gradingOption.categories');
            $option = $record->gradingOption;
            $category = $option->categories->first();
        } else {
            $subject = Subject::create([
                'school_year_id' => $this->sy->id, 'code' => 'S-'.uniqid(), 'name' => $subjectName,
                'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
                'grade_level' => $this->section->levelid, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
            ]);
            $option = GradingOption::create([
                'name' => 'Opt-'.uniqid(), 'is_active' => true, 'grading_mode' => $compliance ? 'compliance' : 'numeric',
            ]);
            $category = GradingCategory::create([
                'grading_option_id' => $option->id, 'name' => 'Written Work', 'code' => 'WW',
                'weight' => 1.0, 'max_assessments' => 5, 'sort_order' => 1,
            ]);
            $record = ClassRecord::create([
                'subject_id' => $subject->id, 'section_id' => $this->section->id, 'grading_option_id' => $option->id,
                'school_year_id' => $this->sy->id, 'school_year' => $this->sy->name, 'subject_name' => $subjectName,
                'year_level_section' => "G-{$this->section->levelid} {$this->section->sectionname}",
                'teacher_id' => User::factory()->create()->id, 'status' => 'draft',
            ]);
        }

        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $option->id, 'quarter' => $quarterNo, 'is_locked' => false,
        ]);
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $category->id,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
            'assessment_number' => 1, 'title' => 'Quiz 1', 'max_score' => $max, 'sort_order' => 1,
        ]);
        $seq = 1;
        foreach ($scoreByStudent as $studentId => $score) {
            $crs = ClassRecordStudent::create([
                'class_record_quarter_id' => $quarter->id, 'student_id' => $studentId,
                'family_name' => 'F', 'given_name' => 'G', 'sequence_number' => $seq++, 'is_active' => true,
            ]);
            if ($score !== null) {
                ClassRecordScore::create([
                    'class_record_student_id' => $crs->id, 'class_record_assessment_id' => $assessment->id, 'score' => $score,
                ]);
            }
        }

        return $record;
    }

    protected function makeScmPacket(int $quarter = 1, ?Section $section = null): ScmPacket
    {
        return ScmPacket::create([
            'section_id' => ($section ?? $this->section)->id, 'school_year_id' => $this->sy->id,
            'quarter' => $quarter, 'status' => 'draft',
        ]);
    }

    protected function assignAdviser(User $user, Section $section, string $categoryCode = 'HR_ADV'): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(['code' => $categoryCode], ['name' => $categoryCode, 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section->id,
            'code' => 'HRA-'.uniqid(), 'name' => 'HR Adviser', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::firstOrCreate([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section->id, 'load_units' => 3,
            'description' => 'HR Adviser', 'designation_id' => $designation->id,
        ]);
    }

    protected function assignGradeWideCoordinator(User $user, string $code): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(['code' => 'COORD'], ['name' => 'COORD', 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => null,
            'code' => $code, 'name' => 'HR Coordinator', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::firstOrCreate([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => null, 'load_units' => 3,
            'description' => 'HR Coordinator', 'designation_id' => $designation->id,
        ]);
    }

    /** @param list<string> $permissions */
    protected function grant(User $user, array $permissions): User
    {
        $role = Role::create(['name' => 'ScmRole_'.uniqid()]);
        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'SCM', 'description' => $name]);
            $role->permissions()->attach($permission->id);
        }
        $user->roles()->attach($role->id);

        return $user;
    }

    /** A grade-neutral designation (e.g. SSD-Chief, ACIDAA) held by $user in the current term. */
    protected function assignDesignation(User $user, string $code, string $category = 'SUPV'): LoadAssignment
    {
        $cat = DesignationCategory::firstOrCreate(['code' => $category], ['name' => $category, 'is_active' => true]);
        $designation = Designation::firstOrCreate(['code' => $code], [
            'designation_category_id' => $cat->id, 'section_id' => null, 'name' => $code, 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::firstOrCreate([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => null, 'load_units' => 3,
            'description' => $code, 'designation_id' => $designation->id,
        ]);
    }

    protected function makeDivision(string $acronym, ?User $chief): Division
    {
        return Division::create([
            'division_name' => $acronym.' Division', 'acronym' => $acronym, 'division_chief_id' => $chief?->id,
            'year' => '2026', 'status' => 'active',
        ]);
    }

    /** Gives a user what SCM signing now requires: a signature PIN and a signature image on (fake) S3. Returns the PIN. */
    protected function readyToSign(User $user, string $pin = '123456'): string
    {
        if (! ($this->scmS3Faked ?? false)) {
            \Illuminate\Support\Facades\Storage::fake('s3');
            $this->scmS3Faked = true;
        }
        $path = 'signatures/'.$user->id.'.png';
        \Illuminate\Support\Facades\Storage::disk('s3')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        app(\App\Services\DigitalSignatureService::class)->setPin($user, $pin);
        $user->forceFill(['electronic_signature' => $path])->save();

        return $pin;
    }
}
