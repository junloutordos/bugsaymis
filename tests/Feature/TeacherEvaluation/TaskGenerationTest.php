<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\GradingOption;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\TaskGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class TaskGenerationTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures;

    private function gradingOptionId(): int
    {
        return GradingOption::firstOrCreate(['name' => 'Standard'], ['is_active' => true])->id;
    }

    public function test_generates_one_task_per_enrolled_student_per_teacher_subject(): void
    {
        $section = $this->section('Emerald');
        $students = $this->enroll($section, 3);
        $withdrawn = $this->enroll($section, 1, 'withdrawn');
        $this->teach($this->teacher('A'), $this->subject('Biology 4'), $section);
        $this->teach($this->teacher('B'), $this->subject('STEM Research 1'), $section);
        $period = $this->period();

        $result = app(TaskGenerationService::class)->generate($period);

        $this->assertSame(6, $result['created']);
        $this->assertSame(6, Task::where('period_id', $period->id)->count());
        $this->assertSame(0, Task::whereIn('student_id', $withdrawn)->count());
        $this->assertEqualsCanonicalizing($students, Task::distinct()->pluck('student_id')->all());
    }

    public function test_sync_is_idempotent(): void
    {
        $section = $this->section();
        $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);

        $svc->generate($period);
        $second = $svc->generate($period);

        $this->assertSame(['created' => 0, 'removed' => 0, 'updated' => 0], $second);
        $this->assertSame(2, Task::count());
    }

    public function test_sync_removes_stale_pending_tasks_but_keeps_submitted_ones(): void
    {
        $section = $this->section();
        [$a, $b] = $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);
        $svc->generate($period);

        Task::where('student_id', $a)->update(['status' => 'submitted', 'submitted_on' => now()->toDateString()]);
        // Both students withdraw after generation.
        DB::table('student_enrollments')->whereIn('student_id', [$a, $b])->update(['status' => 'withdrawn']);

        $result = $svc->generate($period);

        $this->assertSame(1, $result['removed']);
        $this->assertSame([$a], Task::pluck('student_id')->all());
    }

    public function test_sync_retargets_pending_tasks_when_the_teacher_changes(): void
    {
        $section = $this->section();
        $this->enroll($section, 1);
        $subject = $this->subject();
        $assignment = $this->teach($this->teacher('Old'), $subject, $section);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);
        $svc->generate($period);

        $new = $this->teacher('New');
        $assignment->update(['user_id' => $new->id]);
        $result = $svc->generate($period);

        $this->assertSame(1, $result['updated']);
        $this->assertSame($new->id, (int) Task::first()->teacher_id);
    }

    public function test_elective_roster_comes_from_the_class_record_even_when_the_load_section_is_null(): void
    {
        $homeroom = $this->section('Emerald');
        $inElective = $this->enroll($homeroom, 2);
        $this->enroll($homeroom, 2); // classmates NOT in the elective
        $teacher = $this->teacher();
        $elective = $this->subject('AYP Elective', 'elective', 10);

        $assignment = $this->teach($teacher, $elective, $homeroom);
        $assignment->update(['section_id' => null]); // legacy elective load with no section

        $record = ClassRecord::create([
            'subject_id' => $elective->id, 'section_id' => null, 'teacher_id' => $teacher->id,
            'grading_option_id' => $this->gradingOptionId(), 'year_level_section' => 'G-10 Test', 'school_year_id' => $this->sy()->id, 'school_year' => '2025-2026', 'subject_name' => 'AYP Elective',
            'status' => 'draft',
        ]);
        $quarterId = DB::table('class_record_quarters')->insertGetId([
            'class_record_id' => $record->id, 'quarter' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($inElective as $i => $sid) {
            DB::table('class_record_students')->insert([
                'class_record_quarter_id' => $quarterId, 'student_id' => $sid, 'family_name' => 'L', 'given_name' => 'F',
                'sex' => 'M', 'sequence_number' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertEqualsCanonicalizing($inElective, Task::pluck('student_id')->all());
    }

    public function test_assignment_with_no_enrolled_students_creates_nothing(): void
    {
        $this->teach($this->teacher(), $this->subject(), $this->section());

        $result = app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(['created' => 0, 'removed' => 0, 'updated' => 0], $result);
    }

    private function roster($teacher, $subject, $section, array $studentIds): void
    {
        $record = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section?->id, 'teacher_id' => $teacher->id,
            'grading_option_id' => $this->gradingOptionId(), 'year_level_section' => 'G-10 Test', 'school_year_id' => $this->sy()->id, 'school_year' => '2025-2026', 'subject_name' => $subject->name, 'status' => 'draft',
        ]);
        $quarterId = DB::table('class_record_quarters')->insertGetId([
            'class_record_id' => $record->id, 'quarter' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($studentIds as $i => $sid) {
            DB::table('class_record_students')->insert([
                'class_record_quarter_id' => $quarterId, 'student_id' => $sid, 'family_name' => 'L', 'given_name' => 'F',
                'sex' => 'M', 'sequence_number' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_science_core_parallel_classes_only_reach_their_own_roster(): void
    {
        $ids = $this->enroll($this->section('Emerald', 11), 4);
        $subject = $this->subject('Biology 3 Level 2', 'science_core', 11);
        $sci1 = $this->section('SCI-BIO3L2-G11-1', 11);
        $sci2 = $this->section('SCI-BIO3L2-G11-2', 11);
        $one = $this->teacher('Teacher One');
        $two = $this->teacher('Teacher Two');
        $this->teach($one, $subject, $sci1);
        $this->teach($two, $subject, $sci2);
        $this->roster($one, $subject, $sci1, [$ids[0], $ids[1]]);
        $this->roster($two, $subject, $sci2, [$ids[2], $ids[3]]);

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(4, Task::count());
        $this->assertEqualsCanonicalizing([$ids[0], $ids[1]], Task::where('teacher_id', $one->id)->pluck('student_id')->all());
        $this->assertEqualsCanonicalizing([$ids[2], $ids[3]], Task::where('teacher_id', $two->id)->pluck('student_id')->all());
        $this->assertSame(11, (int) Task::first()->grade_level);
    }

    public function test_one_teacher_with_two_parallel_science_core_classes_never_doubles_a_student_up(): void
    {
        $ids = $this->enroll($this->section('Emerald', 11), 4);
        $subject = $this->subject('Biology 3 Level 2', 'science_core', 11);
        $sci1 = $this->section('SCI-BIO3L2-G11-1', 11);
        $sci2 = $this->section('SCI-BIO3L2-G11-2', 11);
        $teacher = $this->teacher();
        $this->teach($teacher, $subject, $sci1);
        $this->teach($teacher, $subject, $sci2);
        $this->roster($teacher, $subject, $sci1, [$ids[0], $ids[1]]);
        $this->roster($teacher, $subject, $sci2, [$ids[2], $ids[3]]);

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(4, Task::count());
        $this->assertSame(4, Task::distinct()->count('student_id'));
    }

    public function test_a_student_in_a_homeroom_subject_and_a_science_core_class_gets_a_task_for_each(): void
    {
        $homeroom = $this->section('Emerald', 11);
        [$sid] = $this->enroll($homeroom, 1);
        $this->teach($this->teacher('Homeroom Teacher'), $this->subject('Statistics', 'lecture', 11), $homeroom);
        $subject = $this->subject('Physics 3 Level 2', 'science_core', 11);
        $sci = $this->section('SCI-PHY3L2-G11-1', 11);
        $physics = $this->teacher('Physics Teacher');
        $this->teach($physics, $subject, $sci);
        $this->roster($physics, $subject, $sci, [$sid]);

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(2, Task::where('student_id', $sid)->count());
    }

    public function test_empty_assignments_lists_classes_whose_roster_produced_no_tasks(): void
    {
        $subject = $this->subject('Chemistry 3 Level 2', 'science_core', 11);
        $sci = $this->section('SCI-CHEM3L2-G11-1', 11);
        $this->teach($this->teacher('Chem Teacher'), $subject, $sci); // no class record / roster yet
        $homeroom = $this->section('Emerald');
        $this->enroll($homeroom, 1);
        $this->teach($this->teacher('Regular Teacher'), $this->subject('Biology 4'), $homeroom);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);
        $svc->generate($period);

        $this->assertSame(
            [['teacher' => 'Chem Teacher', 'subject' => 'Chemistry 3 Level 2', 'section' => 'SCI-CHEM3L2-G11-1']],
            $svc->emptyAssignments($period),
        );
    }

    public function test_retargeting_clears_an_in_progress_draft(): void
    {
        $section = $this->section();
        [$sid] = $this->enroll($section, 1);
        $assignment = $this->teach($this->teacher('Old'), $this->subject(), $section);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);
        $svc->generate($period);
        Task::where('student_id', $sid)->first()->update(['status' => 'in_progress', 'draft' => ['answers' => [1 => 5], 'strengths' => 'Great']]);

        $new = $this->teacher('New');
        $assignment->update(['user_id' => $new->id]);
        $svc->generate($period);

        $task = Task::first();
        $this->assertSame($new->id, (int) $task->teacher_id);
        $this->assertSame('pending', $task->status);
        $this->assertNull($task->draft);
    }

    public function test_a_legacy_null_section_record_cannot_double_up_parallel_science_core_loads(): void
    {
        $ids = $this->enroll($this->section('Emerald', 11), 2);
        $subject = $this->subject('Biology 3 Level 2', 'science_core', 11);
        $teacher = $this->teacher();
        $this->teach($teacher, $subject, $this->section('SCI-BIO3L2-G11-1', 11));
        $this->teach($teacher, $subject, $this->section('SCI-BIO3L2-G11-2', 11));
        $this->roster($teacher, $subject, null, $ids); // pre-backfill record: section_id NULL

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(2, Task::count());
        $this->assertSame(2, Task::distinct()->count('student_id'));
    }
}
