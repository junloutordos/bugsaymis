<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\ClassRecord\StanineLookup;
use App\Models\FacultyLoading\Subject;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\User;
use App\Services\ClassRecord\GradeComputationService;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmGradeSource;
use App\Services\SCM\ScmSubjectSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** How SCM reads class records: by the STUDENT's membership (cross-section electives) and preferring the shared PEHM record. */
class ScmClassRecordWiringTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
    }

    /** The Q1 grade SCM reports: the stanine GE, truncated (never rounded) to 2dp per STA-9. */
    private function ge(float $pct): float
    {
        $grader = app(GradeComputationService::class);

        return $grader->truncateGrade(
            $grader->lookupGradeEquivalent($pct, StanineLookup::orderByDesc('percentage')->get())['gradeEquivalent']
        );
    }

    private function subject(string $name, int $units = 3, array $extra = []): Subject
    {
        return Subject::create(array_merge([
            'school_year_id' => $this->sy->id, 'code' => 'S-'.uniqid(), 'name' => $name, 'credit_units' => $units,
            'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 7,
            'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true, 'is_stem' => false,
        ], $extra));
    }

    /** A class record that belongs to ANOTHER section (like an elective / science-core pool) but includes our students. */
    private function recordInOtherSection(string $subjectName, array $scores, int $poolSectionLevel = 7)
    {
        $home = $this->section;
        $this->section = $this->makeScmSection($poolSectionLevel, ['sectionname' => 'ELEC-'.uniqid()]);
        $record = $this->makeScmClassRecord($subjectName, $scores);
        $this->section = $home;

        return $record;
    }

    public function test_a_class_record_under_another_section_still_grades_the_students_enrolled_here(): void
    {
        $item = $this->addSubjectItem('ELECTIVE', 'elective:');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $this->recordInOtherSection('Elective: Engineering', [$sid => 90]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item], [$sid]);

        $this->assertSame($this->ge(90.0), $out[$sid]['ELECTIVE']['grade']);
    }

    public function test_the_collector_computes_a_gwa_from_cross_section_records(): void
    {
        $this->addSubjectItem('ELECTIVE', 'elective:', 1.0, true);
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $this->recordInOtherSection('Elective: Engineering', [$sid => 90]);

        $data = app(ScmDataCollector::class)->collect($this->makeScmPacket());

        $this->assertNotNull($data['students'][0]['gwa']);
        $this->assertSame($this->ge(90.0), $data['students'][0]['gwa']);
    }

    public function test_the_shared_pehm_record_wins_over_legacy_component_records(): void
    {
        $health = $this->subject('Health 1', 1, ['subject_group' => 'PEHM']);
        $pe = $this->subject('Physical Education 1', 1, ['subject_group' => 'PEHM']);
        $item = $this->addSubjectItem('PEHM 1', 'health 1|physical education 1');
        $item->update(['subject_ids' => [$health->id, $pe->id]]);
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);

        $legacy = $this->makeScmClassRecord('Health 1', [$sid => 40]);               // older, lower id, stale component record
        $legacy->update(['subject_id' => $health->id]);
        $shared = $this->makeScmClassRecord('PEHM 1', [$sid => 90]);                 // the real, shared grading record
        $shared->update(['subject_id' => $health->id]);
        foreach ([$health, $pe] as $s) {
            ClassRecordTeacher::create(['class_record_id' => $shared->id, 'subject_id' => $s->id, 'user_id' => User::factory()->create()->id, 'is_primary' => false]);
        }

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item->fresh()], [$sid]);

        $this->assertSame($shared->id, $out[$sid]['PEHM 1']['class_record_id']);
        $this->assertSame($this->ge(90.0), $out[$sid]['PEHM 1']['grade']);
    }

    public function test_pooled_slots_claim_class_records_that_are_not_in_the_subjects_list(): void
    {
        foreach ([['Elective: Agriculture', 5], ['Elective: Engineering', 5], ['Mathematics 5 Level 1', 3], ['Mathematics 5 Level 2', 3]] as [$n, $u]) {
            $this->subject($n, $u, ['grade_level' => 11]);
        }

        $slots = collect(app(ScmSubjectSync::class)->slots($this->sy->id, 11))->keyBy('label');

        // "Elective: Computer Science 5" is not in Subjects but is still an elective: the slot needs the GENERIC prefix as its own entry.
        $this->assertContains('Elective:', explode('|', $slots['ELECTIVE']['patterns']));
        $this->assertContains('Mathematics 5 Level', explode('|', $slots['MATH 5']['patterns']));
    }

    public function test_unmatched_warning_follows_the_students_of_the_grade_across_sections(): void
    {
        $group = ScmSubjectGroup::create(['school_year_id' => $this->sy->id, 'level_id' => 7, 'strand' => null, 'label' => 'Grade 7']);
        $group->items()->create(['label' => 'ELECTIVE', 'slot_key' => 'elective', 'patterns' => 'Elective:', 'weight' => 1, 'in_smct' => true, 'sort' => 0]);
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        // Pool sections (ELEC-/SCI-) are not tied to the students' grade level: look at the STUDENTS, not the section's level.
        $this->recordInOtherSection('Elective: Computer Science 5', [$sid => 90], 12);        // covered by the generic elective pattern
        $this->recordInOtherSection('Mathematics 7', [$sid => 90], 12);                       // in no column

        $unmatched = app(ScmSubjectSync::class)->unmatchedClassRecordSubjects($group->fresh('items'));

        $this->assertSame(['Mathematics 7'], $unmatched);
    }
}
