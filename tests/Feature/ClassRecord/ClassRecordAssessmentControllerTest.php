<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ClassRecord\WatRuleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression coverage for the Setup tab's assessment "X" delete button.
 *
 * Before this fix, ClassRecordAssessmentController::upsert() only ever
 * inserted/updated rows present in the payload — a removed row silently
 * survived in the database and reappeared on the very next reload. Fixing
 * persistence also required switching identity matching from
 * (category, number) position to the stable row id, since position shifts
 * on every removal and would otherwise silently reassign one row's scores
 * to whatever content lands on its old slot.
 */
class ClassRecordAssessmentControllerTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private GradingOption $option;
    private GradingCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        // The dates below are fixed, so pin today ahead of their plotting deadline.
        \Carbon\Carbon::setTestNow('2026-08-01 08:00:00');

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->category = GradingCategory::create([
            'grading_option_id' => $this->option->id, 'name' => 'Formative', 'code' => 'FA',
            'weight' => 1.0, 'max_assessments' => 10, 'sort_order' => 1,
        ]);
    }

    private function makeSection(): Section
    {
        return Section::create([
            'levelid' => 8, 'sectionname' => 'Emerald', 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    private function makeSubject(): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ1', 'name' => 'Subject 1',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function makeRecordAndQuarter(User $teacher, Section $section, Subject $subject): ClassRecordQuarter
    {
        $record = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);

        return ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1,
        ]);
    }

    private function makeAssessment(ClassRecordQuarter $quarter, int $number, string $title): ClassRecordAssessment
    {
        return ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'assessment_number' => $number, 'title' => $title, 'assessment_type' => 'formative',
            'is_graded' => true, 'is_major' => false, 'max_score' => 20, 'sort_order' => $number,
        ]);
    }

    private function admin(): User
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

    private function payloadFor(ClassRecordAssessment $a): array
    {
        return [
            'id' => $a->id, 'grading_category_id' => $a->grading_category_id,
            'assessment_number' => $a->assessment_number, 'title' => $a->title,
            'is_graded' => true, 'activity_date' => $a->activity_date?->toDateString() ?? now()->addMonth()->toDateString(), 'max_score' => $a->max_score,
        ];
    }

    public function test_activity_date_is_required(): void
    {
        $teacher = User::factory()->create();
        $quarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $this->makeSubject());
        $assessment = $this->makeAssessment($quarter, 1, 'Quiz 1');

        $payload = $this->payloadFor($assessment);
        $payload['activity_date'] = null;

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => [$payload],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['assessments.0.activity_date']);
    }

    public function test_non_graded_assessment_does_not_require_a_max_score(): void
    {
        $admin = $this->admin();
        $quarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $this->makeSubject());

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]), [
                'assessments' => [[
                    'grading_category_id' => $this->category->id,
                    'assessment_number' => 1,
                    'title' => 'Reading Day',
                    'is_graded' => false,
                    'activity_date' => '2026-09-07',
                    'activity_dates' => ['2026-09-07'],
                    'max_score' => null,
                ]],
            ])
            ->assertOk();

        $this->assertDatabaseHas('class_record_assessments', [
            'class_record_quarter_id' => $quarter->id,
            'title' => 'Reading Day',
            'is_graded' => false,
            'max_score' => 0,
        ]);
    }

    public function test_graded_assessment_still_requires_a_positive_max_score(): void
    {
        $admin = $this->admin();
        $quarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $this->makeSubject());

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]), [
                'assessments' => [[
                    'grading_category_id' => $this->category->id,
                    'assessment_number' => 1,
                    'title' => 'Quiz',
                    'is_graded' => true,
                    'activity_date' => '2026-09-07',
                    'activity_dates' => ['2026-09-07'],
                    'max_score' => null,
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['assessments']);
    }

    public function test_two_different_assessments_can_share_the_same_activity_date(): void
    {
        $admin = $this->admin();
        $quarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $this->makeSubject());

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]), [
                'assessments' => [
                    [
                        'grading_category_id' => $this->category->id,
                        'assessment_number' => 1,
                        'title' => 'Quiz 1',
                        'is_graded' => true,
                        'activity_date' => '2026-09-07',
                        'activity_dates' => ['2026-09-07'],
                        'max_score' => 20,
                    ],
                    [
                        'grading_category_id' => $this->category->id,
                        'assessment_number' => 2,
                        'title' => 'Quiz 2',
                        'is_graded' => true,
                        'activity_date' => '2026-09-07',
                        'activity_dates' => ['2026-09-07'],
                        'max_score' => 20,
                    ],
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('class_record_assessments', ['title' => 'Quiz 1', 'activity_date' => '2026-09-07']);
        $this->assertDatabaseHas('class_record_assessments', ['title' => 'Quiz 2', 'activity_date' => '2026-09-07']);
    }

    public function test_assessment_with_the_same_date_listed_twice_is_rejected_with_a_clear_message(): void
    {
        $admin = $this->admin();
        $quarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $this->makeSubject());

        $response = $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]), [
                'assessments' => [[
                    'grading_category_id' => $this->category->id,
                    'assessment_number' => 1,
                    'title' => 'Quiz 1',
                    'is_graded' => true,
                    'activity_date' => '2026-09-07',
                    'activity_dates' => ['2026-09-07', '2026-09-07'],
                    'max_score' => 20,
                ]],
            ])
            ->assertStatus(422);

        $response->assertJson([
            'message' => '"Quiz 1" lists the same date more than once — remove the duplicate before saving.',
        ]);
    }

    public function test_changing_a_scored_assessment_to_non_graded_requires_confirmation_and_removes_scores(): void
    {
        $admin = $this->admin();
        $quarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $this->makeSubject());
        $assessment = $this->makeAssessment($quarter, 1, 'Quiz');
        $assessment->syncActivityDates(['2026-09-07']);
        $student = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id,
            'family_name' => 'Dela Cruz',
            'given_name' => 'Juan',
            'sex' => 'M',
            'sequence_number' => 1,
            'is_active' => true,
        ]);
        ClassRecordScore::create([
            'class_record_student_id' => $student->id,
            'class_record_assessment_id' => $assessment->id,
            'score' => 18,
        ]);
        $payload = $this->payloadFor($assessment);
        $payload['is_graded'] = false;
        $payload['max_score'] = null;
        $payload['activity_dates'] = ['2026-09-07'];

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]), ['assessments' => [$payload]])
            ->assertStatus(409)
            ->assertJson([
                'requires_confirmation' => true,
                'score_count' => 1,
            ]);

        $this->assertTrue($assessment->fresh()->is_graded);
        $this->assertDatabaseHas('class_record_scores', [
            'class_record_assessment_id' => $assessment->id,
        ]);

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]), [
                'assessments' => [$payload],
                'confirm_non_graded_score_removal' => true,
            ])
            ->assertOk();

        $assessment->refresh();
        $this->assertFalse($assessment->is_graded);
        $this->assertSame('0.00', $assessment->max_score);
        $this->assertDatabaseMissing('class_record_scores', [
            'class_record_assessment_id' => $assessment->id,
        ]);

        ClassRecordScore::create([
            'class_record_student_id' => $student->id,
            'class_record_assessment_id' => $assessment->id,
            'score' => 0,
        ]);
        $this->actingAs($admin)
            ->getJson(route('class-records.scores.index', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]))
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_score_endpoint_rejects_a_non_graded_assessment(): void
    {
        $admin = $this->admin();
        $quarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $this->makeSubject());
        $assessment = $this->makeAssessment($quarter, 1, 'Reading Day');
        $assessment->update(['is_graded' => false, 'max_score' => 0]);
        $student = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id,
            'family_name' => 'Dela Cruz',
            'given_name' => 'Juan',
            'sex' => 'M',
            'sequence_number' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->postJson(route('class-records.scores.upsert', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]), [
                'scores' => [[
                    'student_id' => $student->id,
                    'assessment_id' => $assessment->id,
                    'score' => 0,
                ]],
            ])
            ->assertUnprocessable()
            ->assertJson(['message' => 'Scores cannot be entered for non-graded assessments.']);

        $this->assertDatabaseMissing('class_record_scores', [
            'class_record_assessment_id' => $assessment->id,
        ]);
    }

    public function test_calendar_can_plot_a_non_graded_assessment_without_a_max_score(): void
    {
        $admin = $this->admin();
        $quarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $this->makeSubject());

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.plot', [
                'classRecord' => $quarter->class_record_id, 'q' => 1,
            ]), [
                'grading_category_id' => $this->category->id,
                'title' => 'Consultation',
                'is_graded' => false,
                'activity_date' => '2026-09-07',
                'activity_dates' => ['2026-09-07', '2026-09-09'],
                'max_score' => null,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('class_record_assessments', [
            'class_record_quarter_id' => $quarter->id,
            'title' => 'Consultation',
            'is_graded' => false,
            'max_score' => 0,
        ]);
    }

    public function test_calendar_plot_is_rejected_entirely_when_a_sibling_section_cannot_take_it(): void
    {
        $admin = $this->admin();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $openQuarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $blockedQuarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $blockedQuarter->update(['is_locked' => true]);

        $response = $this->actingAs($admin)
            ->postJson(route('class-records.assessments.plot', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), [
                'grading_category_id' => $this->category->id,
                'title' => 'All Sections Quiz',
                'max_score' => 20,
                'is_graded' => true,
                'activity_date' => '2026-09-07',
            ])
            ->assertStatus(422);

        $this->assertStringContainsString($blockedQuarter->classRecord->year_level_section, $response->json('errors.assessment.0'));
        $this->assertDatabaseMissing('class_record_assessments', ['title' => 'All Sections Quiz']);
    }

    public function test_calendar_plot_links_every_section_copy_with_one_plot_group(): void
    {
        $admin = $this->admin();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.plot', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), [
                'grading_category_id' => $this->category->id,
                'title' => 'Linked Quiz',
                'max_score' => 20,
                'is_graded' => true,
                'activity_date' => '2026-09-07',
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'created');

        $groups = ClassRecordAssessment::where('title', 'Linked Quiz')->pluck('plot_group_id');
        $this->assertCount(2, $groups);
        $this->assertNotNull($groups->first());
        $this->assertCount(1, $groups->unique());
    }

    private function researchSubject(string $code): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => $code, 'name' => 'STEM Research',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 11, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    public function test_grade_11_and_12_research_plots_only_in_the_edited_section(): void
    {
        foreach (['STEMR2-G11', 'STEMR3-G12'] as $code) {
            $admin = $this->admin();
            $subject = $this->researchSubject($code);
            $source = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
            $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);

            $this->actingAs($admin)
                ->postJson(route('class-records.assessments.plot', [
                    'classRecord' => $source->class_record_id, 'q' => 1,
                ]), [
                    'grading_category_id' => $this->category->id,
                    'title' => "Research {$code}",
                    'max_score' => 20,
                    'is_graded' => true,
                    'activity_date' => '2026-09-07',
                ])
                ->assertCreated()
                ->assertJsonCount(1, 'created');

            $this->assertSame(1, ClassRecordAssessment::where('title', "Research {$code}")->count());
        }
    }

    public function test_grade_10_research_is_still_plotted_in_every_section(): void
    {
        $admin = $this->admin();
        $subject = $this->researchSubject('STEMR1-G10');
        $source = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.plot', [
                'classRecord' => $source->class_record_id, 'q' => 1,
            ]), [
                'grading_category_id' => $this->category->id,
                'title' => 'Research G10',
                'max_score' => 20,
                'is_graded' => true,
                'activity_date' => '2026-09-07',
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'created');
    }

    public function test_apply_to_sections_is_refused_for_grade_11_research(): void
    {
        $admin = $this->admin();
        $subject = $this->researchSubject('STEMR2-G11');
        $source = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $this->makeAssessment($source, 1, 'Seed');

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.apply-to-sections', ['classRecord' => $source->class_record_id, 'q' => 1]))
            ->assertStatus(422);
    }

    private function plotLinkedQuiz(User $admin, ClassRecordQuarter $source): void
    {
        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.plot', [
                'classRecord' => $source->class_record_id, 'q' => 1,
            ]), [
                'grading_category_id' => $this->category->id,
                'title' => 'Linked Quiz',
                'max_score' => 20,
                'is_graded' => true,
                'activity_date' => '2026-09-07',
            ])
            ->assertCreated();
    }

    private function upsertPayloadFor(ClassRecordAssessment $a, array $over = []): array
    {
        return ['assessments' => [array_merge([
            'id' => $a->id, 'grading_category_id' => $a->grading_category_id,
            'assessment_number' => $a->assessment_number, 'title' => $a->title, 'is_graded' => true,
            'activity_date' => '2026-09-07', 'max_score' => 20,
        ], $over)]];
    }

    public function test_editing_a_linked_assessment_updates_the_copy_in_every_other_section(): void
    {
        $admin = $this->admin();
        $subject = $this->makeSubject();
        $source = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $other = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $this->plotLinkedQuiz($admin, $source);

        $sourceRow = ClassRecordAssessment::where('class_record_quarter_id', $source->id)->firstOrFail();
        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $source->class_record_id, 'q' => 1]),
                $this->upsertPayloadFor($sourceRow, ['title' => 'Renamed Quiz', 'max_score' => 30, 'activity_date' => '2026-09-08']))
            ->assertOk();

        $copy = ClassRecordAssessment::where('class_record_quarter_id', $other->id)->firstOrFail();
        $this->assertSame('Renamed Quiz', $copy->title);
        $this->assertEquals(30, (float) $copy->max_score);
        $this->assertSame('2026-09-08', $copy->activity_date->toDateString());
    }

    public function test_editing_a_linked_assessment_is_refused_when_another_section_is_locked(): void
    {
        $admin = $this->admin();
        $subject = $this->makeSubject();
        $source = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $other = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $this->plotLinkedQuiz($admin, $source);
        $other->update(['is_locked' => true]);

        $sourceRow = ClassRecordAssessment::where('class_record_quarter_id', $source->id)->firstOrFail();
        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $source->class_record_id, 'q' => 1]),
                $this->upsertPayloadFor($sourceRow, ['title' => 'Renamed Quiz']))
            ->assertStatus(422);

        $this->assertSame('Linked Quiz', $sourceRow->fresh()->title);
    }

    public function test_parity_service_flags_a_section_missing_a_sibling_assessment_and_ignores_legacy_weeks(): void
    {
        $admin = $this->admin();
        $subject = $this->makeSubject();
        $source = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $other = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.plot', ['classRecord' => $source->class_record_id, 'q' => 1]), [
                'grading_category_id' => $this->category->id, 'title' => 'Parity Quiz', 'max_score' => 20,
                'is_graded' => true, 'activity_date' => '2026-11-04',
            ])->assertCreated();
        $parity = app(\App\Services\ClassRecord\WatSiblingParityService::class);
        $sourceSection = (int) $source->classRecord->section_id;

        $this->assertSame([], $parity->gaps($sourceSection, $this->sy->id, '2026-11-02'));

        ClassRecordAssessment::where('class_record_quarter_id', $other->id)->delete();
        $gaps = $parity->gaps($sourceSection, $this->sy->id, '2026-11-02');
        $this->assertCount(1, $gaps);
        $this->assertStringContainsString($other->classRecord->year_level_section, $gaps[0]);

        $this->assertSame([], $parity->gaps($sourceSection, $this->sy->id, '2026-09-07'));
    }

    public function test_assessment_chronological_order_uses_earliest_date_then_number(): void
    {
        $teacher = User::factory()->create();
        $quarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $this->makeSubject());
        $later = $this->makeAssessment($quarter, 3, 'Later');
        $sameDateSecond = $this->makeAssessment($quarter, 2, 'Same Date Second');
        $sameDateFirst = $this->makeAssessment($quarter, 1, 'Same Date First');
        $later->syncActivityDates(['2026-09-14', '2026-09-16']);
        $sameDateSecond->syncActivityDates(['2026-09-07']);
        $sameDateFirst->syncActivityDates(['2026-09-07']);

        $ordered = $quarter->fresh()->assessments
            ->pluck('title')
            ->values()
            ->all();

        $this->assertSame(['Same Date First', 'Same Date Second', 'Later'], $ordered);
    }

    public function test_calendar_plot_appends_to_setup_and_applies_to_same_subject_without_removing_existing_rows(): void
    {
        $admin = $this->admin();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);
        $targetQuarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $subject);

        $sourceExisting = $this->makeAssessment($sourceQuarter, 1, 'Existing Source Quiz');
        $targetExisting = $this->makeAssessment($targetQuarter, 1, 'Existing Target Quiz');

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.plot', [
                'classRecord' => $sourceQuarter->class_record_id,
                'q' => 1,
            ]), [
                'grading_category_id' => $this->category->id,
                'title' => 'Calendar Quiz',
                'max_score' => 25,
                'is_graded' => true,
                'activity_date' => '2026-09-07',
                'activity_dates' => ['2026-09-07', '2026-09-09'],
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'created');

        $this->assertDatabaseHas('class_record_assessments', ['id' => $sourceExisting->id]);
        $this->assertDatabaseHas('class_record_assessments', ['id' => $targetExisting->id]);
        $this->assertDatabaseHas('class_record_assessments', [
            'class_record_quarter_id' => $sourceQuarter->id,
            'assessment_number' => 2,
            'title' => 'Calendar Quiz',
            'activity_date' => '2026-09-07',
        ]);
        $sourceCreatedId = ClassRecordAssessment::where('class_record_quarter_id', $sourceQuarter->id)
            ->where('title', 'Calendar Quiz')
            ->value('id');
        $targetCreatedId = ClassRecordAssessment::where('class_record_quarter_id', $targetQuarter->id)
            ->where('title', 'Calendar Quiz')
            ->value('id');
        foreach ([$sourceCreatedId, $targetCreatedId] as $assessmentId) {
            $this->assertDatabaseHas('class_record_assessment_dates', [
                'class_record_assessment_id' => $assessmentId,
                'activity_date' => '2026-09-07',
                'is_primary' => true,
            ]);
            $this->assertDatabaseHas('class_record_assessment_dates', [
                'class_record_assessment_id' => $assessmentId,
                'activity_date' => '2026-09-09',
                'is_primary' => false,
            ]);
        }

        $sourceRecord = $sourceQuarter->classRecord;
        $mondayCounts = WatRuleService::gradeCountsOnDate(
            $sourceRecord->section_id,
            8,
            $this->sy->id,
            '2026-09-07'
        );
        $wednesdayCounts = WatRuleService::gradeCountsOnDate(
            $sourceRecord->section_id,
            8,
            $this->sy->id,
            '2026-09-09'
        );
        $weekCounts = WatRuleService::gradeCountsInWeek(
            $sourceRecord->section_id,
            8,
            $this->sy->id,
            '2026-09-07'
        );
        $this->assertSame(1, $mondayCounts['graded']);
        $this->assertSame(1, $wednesdayCounts['graded']);
        $this->assertSame(1, $weekCounts['graded'], 'A multi-date assessment counts once in its week.');
        $weekData = WatRuleService::weekData(
            $sourceRecord->section_id,
            $this->sy->id,
            '2026-09-07'
        );
        $this->assertSame(1, $weekData['totals']['graded']);
        $myWeekData = WatRuleService::facultyWeekData(
            $admin->id,
            $this->sy->id,
            '2026-09-07'
        );
        $this->assertSame(
            2,
            $myWeekData['totals']['graded'],
            'The source and target assessments each count once despite having two dates.'
        );
        $this->assertDatabaseHas('class_record_assessments', [
            'class_record_quarter_id' => $targetQuarter->id,
            'assessment_number' => 2,
            'title' => 'Calendar Quiz',
            'activity_date' => '2026-09-07',
        ]);
    }

    public function test_removing_an_assessment_from_the_payload_deletes_it(): void
    {
        $teacher = User::factory()->create();
        $quarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $this->makeSubject());
        $keep = $this->makeAssessment($quarter, 1, 'Quiz 1');
        $remove = $this->makeAssessment($quarter, 2, 'Quiz 2');

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => [$this->payloadFor($keep)],
            ])
            ->assertOk();

        $this->assertDatabaseHas('class_record_assessments', ['id' => $keep->id]);
        $this->assertDatabaseMissing('class_record_assessments', ['id' => $remove->id]);
    }

    public function test_legacy_primary_date_update_remains_authoritative_during_rolling_deployment(): void
    {
        $teacher = User::factory()->create();
        $quarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $this->makeSubject());
        $assessment = $this->makeAssessment($quarter, 1, 'Performance Task');
        $assessment->syncActivityDates(['2026-09-07', '2026-09-09']);

        // Simulate the currently deployed blue code, which only knows about
        // the legacy activity_date column.
        $assessment->update([
            'activity_date' => '2026-09-08',
            'plotted_at' => now(),
        ]);
        $assessment = $assessment->fresh('dates');

        $this->assertSame(
            ['2026-09-08', '2026-09-09'],
            $assessment->activityDateStrings()->all()
        );
        $this->assertSame(
            1,
            WatRuleService::gradeCountsOnDate(
                $quarter->classRecord->section_id,
                8,
                $this->sy->id,
                '2026-09-08'
            )['graded']
        );
        $this->assertSame(
            0,
            WatRuleService::gradeCountsOnDate(
                $quarter->classRecord->section_id,
                8,
                $this->sy->id,
                '2026-09-07'
            )['graded']
        );
    }

    public function test_removing_an_assessment_with_scores_is_blocked_and_nothing_is_deleted(): void
    {
        $teacher = User::factory()->create();
        $quarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $this->makeSubject());
        $keep = $this->makeAssessment($quarter, 1, 'Quiz 1');
        $remove = $this->makeAssessment($quarter, 2, 'Quiz 2');

        $student = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'family_name' => 'Dela Cruz', 'given_name' => 'Juan',
            'sex' => 'M', 'sequence_number' => 1, 'is_active' => true,
        ]);
        ClassRecordScore::create([
            'class_record_student_id' => $student->id, 'class_record_assessment_id' => $remove->id, 'score' => 18,
        ]);

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => [$this->payloadFor($keep)],
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('class_record_assessments', ['id' => $keep->id]);
        $this->assertDatabaseHas('class_record_assessments', ['id' => $remove->id]);
    }

    public function test_removing_an_assessment_whose_scores_were_cleared_succeeds(): void
    {
        $teacher = User::factory()->create();
        $quarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $this->makeSubject());
        $keep = $this->makeAssessment($quarter, 1, 'Quiz 1');
        $remove = $this->makeAssessment($quarter, 2, 'Quiz 2');

        $student = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'family_name' => 'Dela Cruz', 'given_name' => 'Juan',
            'sex' => 'M', 'sequence_number' => 1, 'is_active' => true,
        ]);
        // Clearing a score in the grid upserts the row with score = NULL.
        ClassRecordScore::create([
            'class_record_student_id' => $student->id, 'class_record_assessment_id' => $remove->id, 'score' => null,
        ]);

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => [$this->payloadFor($keep)],
            ])
            ->assertOk();

        $this->assertDatabaseMissing('class_record_assessments', ['id' => $remove->id]);
        $this->assertDatabaseMissing('class_record_scores', ['class_record_assessment_id' => $remove->id]);
    }

    public function test_deleting_a_middle_row_and_renumbering_does_not_corrupt_a_surviving_rows_content_or_scores(): void
    {
        $teacher = User::factory()->create();
        $quarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $this->makeSubject());
        $a = $this->makeAssessment($quarter, 1, 'Quiz 1');
        $b = $this->makeAssessment($quarter, 2, 'Quiz 2'); // will be removed — no scores
        $c = $this->makeAssessment($quarter, 3, 'Quiz 3'); // has scores, renumbers down to slot 2

        $student = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'family_name' => 'Dela Cruz', 'given_name' => 'Juan',
            'sex' => 'M', 'sequence_number' => 1, 'is_active' => true,
        ]);
        ClassRecordScore::create([
            'class_record_student_id' => $student->id, 'class_record_assessment_id' => $c->id, 'score' => 15,
        ]);

        // Simulate the frontend: B removed, C renumbered from 3 down to 2 — but C's id is preserved.
        $cPayload = $this->payloadFor($c);
        $cPayload['assessment_number'] = 2;

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => [$this->payloadFor($a), $cPayload],
            ])
            ->assertOk();

        $this->assertDatabaseMissing('class_record_assessments', ['id' => $b->id]);

        $c->refresh();
        $this->assertSame(2, $c->assessment_number);
        $this->assertSame('Quiz 3', $c->title, 'The row that had scores must keep its own title, not adopt slot 2\'s old content.');

        // The score must still point at C's original assessment id.
        $this->assertDatabaseHas('class_record_scores', [
            'class_record_assessment_id' => $c->id,
            'class_record_student_id'    => $student->id,
        ]);
    }

    // ── Apply this setup to other sections (push direction) ────────────────

    public function test_apply_to_sections_copies_assessments_with_dates_to_a_valid_target(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $assessment = $this->makeAssessment($sourceQuarter, 1, 'Quiz 1');
        $assessment->syncActivityDates(['2026-12-07', '2026-12-09']);

        $targetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), ['target_class_record_ids' => [$targetQuarter->class_record_id]])
            ->assertOk()
            ->assertJsonCount(1, 'applied')
            ->assertJsonCount(0, 'skipped');

        $this->assertDatabaseHas('class_record_assessments', [
            'class_record_quarter_id' => $targetQuarter->id,
            'title'                   => 'Quiz 1',
            'activity_date'           => '2026-12-07',
        ]);
        $targetAssessmentId = ClassRecordAssessment::where('class_record_quarter_id', $targetQuarter->id)
            ->where('title', 'Quiz 1')
            ->value('id');
        $this->assertDatabaseHas('class_record_assessment_dates', [
            'class_record_assessment_id' => $targetAssessmentId,
            'activity_date' => '2026-12-09',
        ]);
    }

    public function test_apply_to_sections_skips_target_with_mismatched_grading_option(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $assessment = $this->makeAssessment($sourceQuarter, 1, 'Quiz 1');
        $assessment->update(['activity_date' => '2026-12-07']);

        $otherOption = GradingOption::create(['name' => 'Other', 'is_active' => true]);
        $targetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $targetQuarter->update(['grading_option_id' => $otherOption->id]);

        $response = $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), ['target_class_record_ids' => [$targetQuarter->class_record_id]])
            ->assertStatus(422)
            ->assertJsonCount(0, 'applied')
            ->assertJsonCount(1, 'skipped');

        $this->assertStringContainsString('grading option', $response->json('skipped.0.reason'));
    }

    public function test_apply_to_sections_skips_target_that_already_has_assessments(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $assessment = $this->makeAssessment($sourceQuarter, 1, 'Quiz 1');
        $assessment->update(['activity_date' => '2026-12-07']);

        $targetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $this->makeAssessment($targetQuarter, 1, 'Existing');

        $response = $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), ['target_class_record_ids' => [$targetQuarter->class_record_id]])
            ->assertStatus(422)
            ->assertJsonCount(0, 'applied')
            ->assertJsonCount(1, 'skipped');

        $this->assertSame('Already has assessments this quarter.', $response->json('skipped.0.reason'));
    }

    public function test_apply_to_sections_skips_a_target_when_the_subject_does_not_meet_on_the_copied_date(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $assessment = $this->makeAssessment($sourceQuarter, 1, 'Monday Quiz');
        $assessment->update(['activity_date' => '2026-12-07']); // Monday

        $targetSection = $this->makeSection();
        $targetQuarter = $this->makeRecordAndQuarter($teacher, $targetSection, $subject);
        ClassSchedule::create([
            'user_id' => $teacher->id,
            'subject_id' => $subject->id,
            'section_id' => $targetSection->id,
            'school_year_id' => $this->sy->id,
            'academic_term_id' => $this->term->id,
            'day_of_week' => 'Tuesday',
            'start_time' => '08:00:00',
            'end_time' => '09:00:00',
            'status' => 'active',
        ]);

        $response = $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), ['target_class_record_ids' => [$targetQuarter->class_record_id]])
            ->assertStatus(422)
            ->assertJsonCount(0, 'applied')
            ->assertJsonCount(1, 'skipped');

        $this->assertStringContainsString('no scheduled class', $response->json('skipped.0.reason'));
        $this->assertDatabaseMissing('class_record_assessments', [
            'class_record_quarter_id' => $targetQuarter->id,
            'title' => 'Monday Quiz',
        ]);
    }

    public function test_apply_to_sections_rejects_a_locked_source_quarter(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $this->makeAssessment($sourceQuarter, 1, 'Quiz 1');
        $sourceQuarter->update(['is_locked' => true]);
        $targetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), ['target_class_record_ids' => [$targetQuarter->class_record_id]])
            ->assertStatus(422)
            ->assertSeeText('Unlock this quarter');
    }

    public function test_apply_to_sections_uses_subject_id_instead_of_matching_only_by_name(): void
    {
        $teacher = User::factory()->create();
        $sourceSubject = $this->makeSubject();
        $differentSubject = Subject::create([
            'school_year_id' => $this->sy->id,
            'code' => 'DIFFERENT',
            'name' => $sourceSubject->name,
            'credit_units' => 3,
            'lecture_hours' => 3,
            'load_units' => 3,
            'subject_type' => 'lecture',
            'grade_level' => 8,
            'sessions_per_week' => 5,
            'minutes_per_session' => 60,
            'is_active' => true,
        ]);

        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $sourceSubject);
        $this->makeAssessment($sourceQuarter, 1, 'Quiz 1');
        $targetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $differentSubject);

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), ['target_class_record_ids' => [$targetQuarter->class_record_id]])
            ->assertStatus(422)
            ->assertSeeText('do not handle this subject in any other section');

        $this->assertDatabaseMissing('class_record_assessments', ['class_record_quarter_id' => $targetQuarter->id]);
    }

    // ── Resubmitting unchanged rows must not double-count toward the cap ─────
    // Regression: every Setup tab save resubmits the WHOLE quarter, including
    // rows nobody touched. The cap check used to exclude those rows from the
    // "existing" baseline (correctly) but then add them straight back in via
    // their own group, landing right back at the full (possibly already
    // over-cap, from OTHER subjects/sections pooling into the same grade)
    // total — incorrectly blocking the entire save even when the change has
    // nothing to do with that date.

    public function test_saving_an_unrelated_new_row_succeeds_even_when_an_unchanged_existing_date_is_already_over_the_pooled_cap(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $section = $this->makeSection();

        // Fill the grade's pooled daily cap for 2026-12-07 entirely from an
        // UNRELATED subject/record — same section, different subject, same
        // day. This is the "other subjects already maxed out this day"
        // scenario reported in production (English 6 / Del Mundo, Jul 30).
        $otherSubject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ2', 'name' => 'Subject 2',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $busyQuarter = $this->makeRecordAndQuarter($teacher, $section, $otherSubject);
        for ($i = 1; $i <= 3; $i++) {
            $a = $this->makeAssessment($busyQuarter, $i, "Other Subject {$i}");
            $a->update(['activity_date' => '2026-12-07']);
        }

        // This class record already has ONE assessment saved on that same
        // now-over-cap day (its own, legitimately saved before the day
        // became over-capacity) plus is now adding a brand-new row on a
        // DIFFERENT, uncrowded day.
        $quarter = $this->makeRecordAndQuarter($teacher, $section, $subject);
        $existing = $this->makeAssessment($quarter, 1, 'Existing Quiz');
        $existing->update(['activity_date' => '2026-12-07']);

        $response = $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => [
                    // Resubmitted UNCHANGED — same id, same date, same everything.
                    $this->payloadFor($existing),
                    // Genuinely new row, unrelated date.
                    [
                        'grading_category_id' => $this->category->id,
                        'assessment_number'   => 2,
                        'title'                => 'New Quiz',
                        'is_graded'            => true,
                        'activity_date'        => '2026-12-08',
                        'max_score'            => 20,
                    ],
                ],
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('class_record_assessments', [
            'class_record_quarter_id' => $quarter->id, 'title' => 'New Quiz', 'activity_date' => '2026-12-08',
        ]);
        // The unchanged row on the over-cap day is untouched, not duplicated
        // or altered — its date/title/id all remain exactly as before.
        $this->assertDatabaseHas('class_record_assessments', [
            'id' => $existing->id, 'activity_date' => '2026-12-07', 'title' => 'Existing Quiz',
        ]);
    }

    public function test_saving_a_genuinely_new_row_on_an_already_over_cap_day_is_still_blocked(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $section = $this->makeSection();

        // Fill the grade's pooled daily cap for 2026-12-07 from another subject.
        $otherSubject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ2', 'name' => 'Subject 2',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $busyQuarter = $this->makeRecordAndQuarter($teacher, $section, $otherSubject);
        for ($i = 1; $i <= 3; $i++) {
            $a = $this->makeAssessment($busyQuarter, $i, "Other Subject {$i}");
            $a->update(['activity_date' => '2026-12-07']);
        }

        $quarter = $this->makeRecordAndQuarter($teacher, $section, $subject);

        // A genuinely NEW row (no id) dated on the already-full day must
        // still be rejected — real enforcement is preserved, only the
        // "unchanged row resubmission" false positive is fixed.
        $response = $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => [[
                    'grading_category_id' => $this->category->id,
                    'assessment_number'   => 1,
                    'title'                => 'New Quiz',
                    'is_graded'            => true,
                    'activity_date'        => '2026-12-07',
                    'max_score'            => 20,
                ]],
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('WAT limit', $response->json('message'));
        $this->assertDatabaseMissing('class_record_assessments', [
            'class_record_quarter_id' => $quarter->id, 'title' => 'New Quiz',
        ]);
    }

    public function test_re_dating_an_existing_row_onto_an_already_over_cap_day_is_still_blocked(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $section = $this->makeSection();

        $otherSubject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ2', 'name' => 'Subject 2',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $busyQuarter = $this->makeRecordAndQuarter($teacher, $section, $otherSubject);
        for ($i = 1; $i <= 3; $i++) {
            $a = $this->makeAssessment($busyQuarter, $i, "Other Subject {$i}");
            $a->update(['activity_date' => '2026-12-07']);
        }

        $quarter = $this->makeRecordAndQuarter($teacher, $section, $subject);
        $existing = $this->makeAssessment($quarter, 1, 'Existing Quiz');
        $existing->update(['activity_date' => '2026-09-01']);

        // MOVING an existing row's date onto the over-cap day is a real
        // change (_date_changed = true) and must still be blocked.
        $payload = $this->payloadFor($existing);
        $payload['activity_date'] = '2026-12-07';

        $response = $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => [$payload],
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('WAT limit', $response->json('message'));
        $this->assertDatabaseHas('class_record_assessments', [
            'id' => $existing->id, 'activity_date' => '2026-09-01',
        ]);
    }

    public function test_apply_to_sections_skips_target_that_would_exceed_the_daily_graded_cap(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $targetSection = $this->makeSection();

        // Existing load already on the target section from an unrelated subject —
        // the daily cap pools by section regardless of subject.
        $otherSubject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ2', 'name' => 'Subject 2',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $busyQuarter = $this->makeRecordAndQuarter($teacher, $targetSection, $otherSubject);
        for ($i = 1; $i <= 3; $i++) {
            $a = $this->makeAssessment($busyQuarter, $i, "Existing {$i}");
            $a->update(['activity_date' => '2026-12-07']);
        }

        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $srcAssessment = $this->makeAssessment($sourceQuarter, 1, 'New Quiz');
        $srcAssessment->update(['activity_date' => '2026-12-07']);

        $targetQuarter = $this->makeRecordAndQuarter($teacher, $targetSection, $subject);

        $response = $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), ['target_class_record_ids' => [$targetQuarter->class_record_id]])
            ->assertStatus(422)
            ->assertJsonCount(0, 'applied')
            ->assertJsonCount(1, 'skipped');

        $this->assertStringContainsString('WAT limit', $response->json('skipped.0.reason'));
    }

    public function test_apply_to_sections_skips_target_when_source_date_is_past_the_plotting_deadline(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();

        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $assessment = $this->makeAssessment($sourceQuarter, 1, 'Quiz 1');
        $assessment->update(['activity_date' => '2020-01-06']);

        $targetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);

        $response = $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), ['target_class_record_ids' => [$targetQuarter->class_record_id]])
            ->assertStatus(422)
            ->assertJsonCount(0, 'applied')
            ->assertJsonCount(1, 'skipped');

        $this->assertStringContainsString('plotting deadline', $response->json('skipped.0.reason'));
    }

    public function test_apply_to_sections_ignores_sections_belonging_to_a_different_teacher(): void
    {
        $teacher = User::factory()->create();
        $otherTeacher = User::factory()->create();
        $subject = $this->makeSubject();

        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $assessment = $this->makeAssessment($sourceQuarter, 1, 'Quiz 1');
        $assessment->update(['activity_date' => '2026-12-07']);

        $otherQuarter = $this->makeRecordAndQuarter($otherTeacher, $this->makeSection(), $subject);

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), [])
            ->assertStatus(422)
            ->assertSeeText('do not handle this subject in any other section');

        $this->assertDatabaseMissing('class_record_assessments', ['class_record_quarter_id' => $otherQuarter->id]);
    }

    // ── Plotting more assessments than a category's configured cap allows ────
    // Regression: nothing blocks a teacher from plotting more rows under a
    // category than its configured max_assessments — isMajor() used to keep
    // dividing by that stale, too-small cap regardless, overstating every
    // item's true share of the quarter grade.

    public function test_plotting_more_assessments_than_the_configured_cap_shrinks_each_ones_major_share(): void
    {
        $admin = $this->admin();
        $category = GradingCategory::create([
            'grading_option_id' => $this->option->id, 'name' => 'Formative', 'code' => 'FA',
            'weight' => 0.25, 'max_assessments' => 1, 'sort_order' => 2,
        ]);
        $quarter = $this->makeRecordAndQuarter($admin, $this->makeSection(), $this->makeSubject());

        $dates = ['2026-09-07', '2026-09-08', '2026-09-09', '2026-09-10', '2026-09-11', '2026-09-14'];
        $assessments = collect($dates)->map(fn ($date, $i) => [
            'grading_category_id' => $category->id,
            'assessment_number'   => $i + 1,
            'title'               => 'Formative '.($i + 1),
            'is_graded'           => true,
            'activity_date'       => $date,
            'max_score'           => 20,
        ])->all();

        $this->actingAs($admin)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $quarter->class_record_id, 'q' => 1]), [
                'assessments' => $assessments,
            ])
            ->assertOk();

        // 0.25 / 6 = 4.1667% — below the 10% floor, even though the
        // configured cap of 1 would have wrongly computed 0.25 / 1 = 25%.
        $this->assertSame(
            0,
            ClassRecordAssessment::where('class_record_quarter_id', $quarter->id)
                ->where('grading_category_id', $category->id)
                ->where('is_major', true)
                ->count()
        );
    }

    public function test_apply_to_sections_copies_to_none_when_any_section_cannot_take_it(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();

        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $assessment = $this->makeAssessment($sourceQuarter, 1, 'Quiz 1');
        $assessment->update(['activity_date' => '2026-12-07']);

        $goodTargetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);

        $busyTargetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $this->makeAssessment($busyTargetQuarter, 1, 'Already Here');

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), [])
            ->assertStatus(422)
            ->assertJsonCount(0, 'applied')
            ->assertJsonCount(1, 'skipped');

        $this->assertDatabaseMissing('class_record_assessments', [
            'class_record_quarter_id' => $goodTargetQuarter->id,
            'title'                   => 'Quiz 1',
        ]);
    }

    public function test_apply_to_sections_links_the_copies_to_the_source_assessment(): void
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $sourceQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);
        $this->makeAssessment($sourceQuarter, 1, 'Quiz 1')->syncActivityDates(['2026-12-07']);
        $targetQuarter = $this->makeRecordAndQuarter($teacher, $this->makeSection(), $subject);

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.apply-to-sections', [
                'classRecord' => $sourceQuarter->class_record_id, 'q' => 1,
            ]), [])
            ->assertOk();

        $source = ClassRecordAssessment::where('class_record_quarter_id', $sourceQuarter->id)->firstOrFail();
        $copy = ClassRecordAssessment::where('class_record_quarter_id', $targetQuarter->id)->firstOrFail();
        $this->assertNotNull($source->plot_group_id);
        $this->assertSame($source->plot_group_id, $copy->plot_group_id);
    }
}
