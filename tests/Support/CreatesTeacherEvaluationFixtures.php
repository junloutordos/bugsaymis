<?php

namespace Tests\Support;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\FollowUpService;
use App\Services\TeacherEvaluation\PeriodService;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

trait CreatesTeacherEvaluationFixtures
{
    protected function sy(): SchoolYear
    {
        return SchoolYear::firstOrCreate(['name' => '2025-2026'], [
            'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active',
        ]);
    }

    protected function term(): AcademicTerm
    {
        return AcademicTerm::firstOrCreate(
            ['school_year_id' => $this->sy()->id, 'term_type' => '2nd_semester'],
            ['name' => '2nd Semester', 'start_date' => '2026-01-05', 'end_date' => '2026-05-30', 'is_current' => true],
        );
    }

    protected function form(): Form
    {
        return Form::where('code', 'PSHS-00-F-CID-17')->firstOrFail();
    }

    protected function section(string $name = 'Emerald', int $level = 10): Section
    {
        return Section::create([
            'levelid' => $level, 'sectionname' => $name, 'syid' => $this->sy()->id,
            'school_year_id' => $this->sy()->id, 'is_active' => true,
        ]);
    }

    protected function subject(string $name = 'STEM Research 1', string $type = 'lecture', int $grade = 10): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy()->id, 'code' => strtoupper(substr(md5($name.$grade), 0, 6)), 'name' => $name,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => $type,
            'grade_level' => $grade, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    protected function teacher(string $name = 'Mary Ann Ganzon'): User
    {
        return User::factory()->create(['name' => $name, 'status' => 'active', 'account_type' => 'employee']);
    }

    protected function teach(User $teacher, Subject $subject, Section $section): LoadAssignment
    {
        $load = FacultyLoad::firstOrCreate(
            ['user_id' => $teacher->id, 'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id],
            ['teaching_units' => 3, 'total_units' => 3, 'full_load_threshold' => 18, 'load_status' => 'underload'],
        );

        return LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $teacher->id,
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id,
            'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section->id, 'load_units' => 3,
        ]);
    }

    /** @return int[] student ids */
    protected function enroll(Section $section, int $count, string $status = 'enrolled'): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            // `students` is MyISAM (not rolled back between tests), so derive the next id from the table itself.
            $id = max(700000, (int) DB::table('students')->max('id')) + 1;
            DB::table('students')->insert(['id' => $id, 'pisaysystemID' => "PS{$id}", 'firstname' => "First{$id}", 'lastname' => "Last{$id}"]);
            StudentEnrollment::create([
                'student_id' => $id, 'school_year_id' => $this->sy()->id, 'section_id' => $section->id,
                'grade_level' => $section->levelid, 'status' => $status, 'enrollment_date' => now()->toDateString(),
            ]);
            $ids[] = $id;
        }

        return $ids;
    }

    protected function period(string $status = 'draft'): Period
    {
        return Period::create([
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id,
            'form_id' => $this->form()->id, 'name' => '2nd Semester Evaluation', 'status' => $status,
            'opens_on' => '2026-03-09', 'closes_on' => '2026-03-11',
        ]);
    }

    protected function loginAsStudent(int $studentId): void
    {
        session(['student_pisaysystemID' => "PS{$studentId}", 'student_grade_level' => 10]);
    }

    /** @return array{0: User, 1: int[]} teacher and the enrolled student ids of their new section */
    protected function classFor(string $teacherName, string $subjectName, int $students): array
    {
        $section = $this->section('Sec'.uniqid());
        $ids = $this->enroll($section, $students);
        $teacher = $this->teacher($teacherName);
        $this->teach($teacher, $this->subject($subjectName), $section);

        return [$teacher, $ids];
    }

    protected function openedPeriod(): Period
    {
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => '2nd Semester Evaluation',
            'opens_on' => '2026-03-09', 'closes_on' => '2026-03-11']);
        $svc->open($period, User::factory()->create(['account_type' => 'employee', 'status' => 'active']));

        return $period;
    }

    protected function respondAll(array $studentIds, int $score = 4, array $comments = []): void
    {
        $answers = Item::pluck('id')->mapWithKeys(fn ($id) => [$id => $score])->all();
        foreach ($studentIds as $i => $studentId) {
            app(StudentEvaluationService::class)->submit(
                Task::where('student_id', $studentId)->firstOrFail(), $answers,
                $comments[$i][0] ?? null, $comments[$i][1] ?? null,
            );
        }
    }

    protected function finalizePeriod(Period $period): void
    {
        $by = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $svc = app(PeriodService::class);
        $svc->close($period, $by, force: true);
        $svc->finalize($period, $by);
    }

    /** An active employee holding a role (created if missing) that carries the given permissions. */
    protected function userWithRole(string $role, array $permissions = [], array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['status' => 'active', 'account_type' => 'employee'], $attrs));
        $roleModel = Role::firstOrCreate(['name' => $role]);
        foreach ($permissions as $name) {
            $roleModel->permissions()->syncWithoutDetaching([
                Permission::firstOrCreate(['name' => $name], ['module' => 'CID', 'description' => $name])->id,
            ]);
        }
        $user->roles()->attach($roleModel);

        return $user;
    }

    /** @return array{0: Period, 1: User[], 2: User} */
    protected function releasedTeachers(array $names, int $respondents = 3): array
    {
        $teachers = [];
        $studentSets = [];
        foreach ($names as $name) {
            [$teacher, $ids] = $this->classFor($name, 'Subject '.uniqid(), $respondents);
            $teachers[] = $teacher;
            $studentSets[] = $ids;
        }
        $period = $this->openedPeriod();
        foreach ($studentSets as $ids) {
            $this->respondAll($ids, 4);
        }
        $this->finalizePeriod($period);

        $auh = $this->userWithRole('AUH', ['cid.teacher-eval.plan', 'cid.teacher-eval.view-unit'], ['name' => 'Unit Head']);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'FU'.uniqid(), 'name' => 'Follow-up Test Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $auh->id, 'is_active' => true,
        ]);
        DB::table('users')->whereIn('id', collect($teachers)->pluck('id')->all())->update(['academic_unit_id' => $unit->id]);

        Result::query()->update(['released_at' => now(), 'release_version' => 1]);
        foreach ($teachers as $teacher) {
            app(FollowUpService::class)->ensureRows($period, $teacher->id);
        }

        return [$period, $teachers, $auh];
    }

    /** A CID Chief with a signature PIN and image (fake S3), the only user who may sign a release. Returns [user, pin]. */
    protected function readyChief(): array
    {
        Storage::fake('s3');
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $path = 'signatures/'.$chief->id.'.png';
        Storage::disk('s3')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        app(\App\Services\DigitalSignatureService::class)->setPin($chief, '123456');
        $chief->forceFill(['electronic_signature' => $path])->save();

        return [$chief, '123456'];
    }

    /** Release results the way production does: signed with the CID Chief's PIN. */
    protected function releaseSigned(Period $period, array $ids, ?User $by = null): array
    {
        [$chief, $pin] = $this->readyChief();

        return app(\App\Services\TeacherEvaluation\ReleaseService::class)->release($period, $ids, $by ?? $chief, $pin);
    }
}
