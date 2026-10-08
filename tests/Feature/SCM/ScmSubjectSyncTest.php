<?php

namespace Tests\Feature\SCM;

use App\Models\FacultyLoading\Subject;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\User;
use App\Services\SCM\ScmGradeSource;
use App\Services\SCM\ScmSubjectSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmSubjectSyncTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->group->delete();                                                            // tests build their own groups from Subjects
    }

    private function subject(int $level, string $name, int $units, array $extra = []): Subject
    {
        return Subject::create(array_merge([
            'school_year_id' => $this->sy->id, 'code' => 'S-'.uniqid(), 'name' => $name, 'credit_units' => $units,
            'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => $level,
            'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true, 'is_stem' => false,
        ], $extra));
    }

    private function grade7(): void
    {
        $this->subject(7, 'AdTech 1', 3, ['is_stem' => true]);
        $this->subject(7, 'Computer Science 1', 3, ['is_stem' => true]);
        $this->subject(7, 'Earth Science', 3, ['is_stem' => true]);
        $this->subject(7, 'English 1', 4);
        $this->subject(7, 'Filipino 1', 3);
        $this->subject(7, 'Health 1', 1, ['subject_group' => 'PEHM']);
        $this->subject(7, 'Integrated Science 1', 5, ['is_stem' => true]);
        $this->subject(7, 'Mathematics 1', 5, ['is_stem' => true]);
        $this->subject(7, 'Music 1', 1, ['subject_group' => 'PEHM']);
        $this->subject(7, 'Physical Education 1', 1, ['subject_group' => 'PEHM']);
        $this->subject(7, 'Social Science 1', 3);
        $this->subject(7, 'Values Education 1', 2);
    }

    /** @return array<string,array> label => slot */
    private function slots(int $level): array
    {
        return collect(app(ScmSubjectSync::class)->slots($this->sy->id, $level))->keyBy('label')->all();
    }

    public function test_grade_7_subjects_become_the_template_columns_with_unit_based_weights(): void
    {
        $this->grade7();

        $slots = $this->slots(7);

        $this->assertSame(
            ['ADTECH 1', 'COM SCI 1', 'EARTH SCI', 'ENGLISH 1', 'FILIPINO 1', 'IS 1', 'MATH 1', 'PEHM 1', 'SOC SCI 1', 'VAL ED 1'],
            collect($slots)->keys()->sort()->values()->all(),                               // 12 subjects → 10 columns (PEHM pools 3)
        );
        $this->assertSame(1.7, $slots['IS 1']['weight']);                                   // units ÷ 3, rounded to 0.1
        $this->assertSame(1.7, $slots['MATH 1']['weight']);
        $this->assertSame(1.3, $slots['ENGLISH 1']['weight']);
        $this->assertSame(1.0, $slots['COM SCI 1']['weight']);
        $this->assertSame(0.7, $slots['VAL ED 1']['weight']);
        $this->assertSame(1.0, $slots['PEHM 1']['weight']);                                 // Health + Music + PE = 3 units
        $this->assertCount(3, $slots['PEHM 1']['subject_ids']);
        $this->assertSame(
            ['ADTECH 1', 'COM SCI 1', 'EARTH SCI', 'IS 1', 'MATH 1'],
            collect($slots)->filter(fn ($s) => $s['in_smct'])->keys()->sort()->values()->all(),   // SMCT follows the Subjects is_stem flag
        );
    }

    public function test_grade_11_pools_science_core_electives_and_math_levels_and_weights_research_at_two(): void
    {
        foreach (['Biology 3 Level 2', 'Chemistry 3 Level 2', 'Physics 3 Level 2'] as $n) {
            $this->subject(11, $n, 5, ['is_stem' => true]);
        }
        $this->subject(11, 'Elective: Agriculture', 5, ['is_stem' => true]);
        $this->subject(11, 'Elective: Engineering', 5, ['is_stem' => true]);
        $this->subject(11, 'Mathematics 5 Level 1', 3, ['is_stem' => true]);
        $this->subject(11, 'Mathematics 5 Level 2', 3, ['is_stem' => true]);
        $this->subject(11, 'English 5', 3);
        $this->subject(11, 'STEM Research 2', 3);                                           // not is_stem, but Research is always SMCT

        $slots = $this->slots(11);

        $this->assertSame(['ELECTIVE', 'ENGLISH 5', 'MATH 5', 'RES 2', 'SCIENCE CORE'], collect($slots)->keys()->sort()->values()->all());
        $this->assertCount(3, $slots['SCIENCE CORE']['subject_ids']);
        $this->assertCount(2, $slots['ELECTIVE']['subject_ids']);
        $this->assertCount(2, $slots['MATH 5']['subject_ids']);
        $this->assertSame(1.7, $slots['SCIENCE CORE']['weight']);                           // pooled alternatives weigh ONE subject, not the sum
        $this->assertSame(1.7, $slots['ELECTIVE']['weight']);
        $this->assertSame(1.0, $slots['MATH 5']['weight']);
        $this->assertSame(2.0, $slots['RES 2']['weight']);
        $this->assertTrue($slots['RES 2']['in_smct']);
        $this->assertFalse($slots['ENGLISH 5']['in_smct']);
    }

    public function test_inactive_subjects_other_years_and_other_grades_are_ignored(): void
    {
        $this->grade7();
        $this->subject(7, 'Retired 1', 3, ['is_active' => false]);
        $this->subject(8, 'Biology 1', 3);
        $other = \App\Models\FacultyLoading\SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-06-01', 'end_date' => '2026-03-31', 'is_current' => false, 'status' => 'active']);
        $this->subject(7, 'Last Year 1', 3, ['school_year_id' => $other->id]);

        $labels = collect($this->slots(7))->keys()->all();

        $this->assertNotContains('RETIRED 1', $labels);
        $this->assertNotContains('BIO 1', $labels);
        $this->assertNotContains('LAST YEAR 1', $labels);
        $this->assertCount(10, $labels);
    }

    public function test_resync_keeps_admin_edits_adds_new_subjects_and_reports_orphans(): void
    {
        $this->grade7();
        $sync = app(ScmSubjectSync::class);
        $first = $sync->sync($this->sy->id, 7);
        $this->assertSame(10, $first['added']);

        $math = $first['group']->items()->where('label', 'MATH 1')->first();
        $math->update(['weight' => 2.0, 'in_smct' => false, 'label' => 'MATH 1 (edited)']);          // admin edits
        $this->subject(7, 'Statistics 1', 3, ['is_stem' => true]);                                     // a subject added later
        Subject::where('name', 'Filipino 1')->update(['is_active' => false]);                          // one retired

        $second = $sync->sync($this->sy->id, 7);

        $this->assertSame(1, $second['added']);
        $this->assertSame(['FILIPINO 1'], $second['orphaned']);
        $kept = $second['group']->items()->where('slot_key', $math->slot_key)->first();
        $this->assertSame(['MATH 1 (edited)', 2.0, false], [$kept->label, $kept->weight, $kept->in_smct]);
        $this->assertSame(1, ScmSubjectGroup::where('school_year_id', $this->sy->id)->where('level_id', 7)->count());
        $this->assertTrue($second['group']->items()->where('label', 'STAT 1')->exists());
    }

    public function test_class_records_match_by_subject_id_even_when_the_name_differs(): void
    {
        $subject = $this->subject(7, 'Mathematics 1', 5, ['is_stem' => true]);
        $this->group = ScmSubjectGroup::create(['school_year_id' => $this->sy->id, 'level_id' => 7, 'strand' => null, 'label' => 'Grade 7']);
        $item = $this->addSubjectItem('MATH 1', 'zzz-no-match', 1.7, true);
        $item->update(['subject_ids' => [$subject->id]]);
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $record = $this->makeScmClassRecord('Totally Different Name', [$sid => 90]);
        $record->update(['subject_id' => $subject->id]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item->fresh()]);

        $this->assertSame('Totally Different Name', $out[$sid]['MATH 1']['subject']);
        $this->assertNotNull($out[$sid]['MATH 1']['grade']);
    }

    public function test_the_sync_endpoint_creates_a_group_is_idempotent_and_needs_the_config_permission(): void
    {
        $this->grade7();
        $admin = $this->grant(User::factory()->create(), ['scm.config.manage']);
        $url = route('scm.settings.groups.sync');
        $body = ['school_year_id' => $this->sy->id, 'level_id' => 7];

        $this->actingAs(User::factory()->create())->post($url, $body)->assertForbidden();
        $this->actingAs($admin)->post($url, $body)->assertRedirect()->assertSessionHas('success');
        $this->actingAs($admin)->post($url, $body)->assertRedirect();

        $group = ScmSubjectGroup::where('level_id', 7)->firstOrFail();
        $this->assertSame(1, ScmSubjectGroup::where('level_id', 7)->count());
        $this->assertSame(10, $group->items()->count());
    }

    public function test_sync_all_only_creates_groups_for_grades_that_have_subjects(): void
    {
        $this->grade7();
        $this->subject(9, 'Mathematics 3', 3, ['is_stem' => true]);
        $admin = $this->grant(User::factory()->create(), ['scm.config.manage']);

        $this->actingAs($admin)->post(route('scm.settings.groups.sync'), ['school_year_id' => $this->sy->id])->assertRedirect();

        $this->assertSame([7, 9], ScmSubjectGroup::where('school_year_id', $this->sy->id)->orderBy('level_id')->pluck('level_id')->all());
    }

    public function test_sync_warns_about_class_records_whose_subject_is_in_no_slot(): void
    {
        $this->grade7();
        $admin = $this->grant(User::factory()->create(), ['scm.config.manage']);
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $this->makeScmClassRecord('Zumba Club', [$sid => 90]);                                      // its Subject is not part of the sync (name does not match any slot)
        Subject::where('name', 'Zumba Club')->update(['is_active' => false]);

        $this->actingAs($admin)->post(route('scm.settings.groups.sync'), ['school_year_id' => $this->sy->id, 'level_id' => 7])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Zumba Club'));
    }

    private function grade10WithLongElectives(): void
    {
        foreach (['Agricultural Technology', 'Biomedical Engineering Foundations', 'Computer Programming Fundamentals',
                  'Environmental Science Applications', 'Industrial Chemistry Processes', 'Robotics and Automation Basics'] as $n) {
            $this->subject(10, 'Elective: '.$n.' for Science and Technology', 3, ['is_stem' => true]);
        }
        $this->subject(10, 'English 4', 3);
    }

    public function test_sync_saves_a_grade_whose_pooled_elective_patterns_exceed_255_characters(): void
    {
        $this->grade10WithLongElectives();

        $result = app(ScmSubjectSync::class)->sync($this->sy->id, 10);

        $elective = $result['group']->items()->where('slot_key', 'elective')->firstOrFail();
        $this->assertGreaterThan(255, strlen($elective->patterns));
        $this->assertSame(2, $result['added']);
    }

    public function test_sync_all_reports_a_failing_grade_and_still_syncs_the_others(): void
    {
        $this->grade7();
        $this->subject(9, 'Mathematics 3', 3, ['is_stem' => true]);
        $admin = $this->grant(User::factory()->create(), ['scm.config.manage']);
        $this->mock(ScmSubjectSync::class, function ($m) {
            $real = new ScmSubjectSync;
            $m->shouldReceive('sync')->andReturnUsing(function ($sy, $level) use ($real) {
                if ($level === 9) {
                    throw new \RuntimeException('boom');
                }

                return $real->sync($sy, $level);
            });
        });

        $this->actingAs($admin)->post(route('scm.settings.groups.sync'), ['school_year_id' => $this->sy->id])
            ->assertRedirect()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Grade 9 failed') && str_contains($m, 'Grade 7:'));

        $this->assertTrue(ScmSubjectGroup::where('level_id', 7)->exists());
    }
}
