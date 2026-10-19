<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;
use App\Services\Registrar\StudentTranscriptService;
use Database\Seeders\StanineLookupSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClassRecordRosterTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_candidates_are_limited_to_the_exact_section(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $sectionA = $this->section($schoolYear, 11, 'Electron');
        $sectionB = $this->section($schoolYear, 11, 'Photon');
        $subject = $this->subject($schoolYear, 'MATH11', 'Mathematics 5', 'lecture', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, $sectionA);

        $eligibleId = $this->enrolledStudent($schoolYear, $sectionA, 11, 'ALPHA', 'ANA');
        $this->enrolledStudent($schoolYear, $sectionB, 11, 'BETA', 'BEN');

        $response = $this->actingAs($teacher)->getJson(route('class-records.students.candidates', [
            'classRecord' => $record->id,
            'q' => 1,
            'search' => 'A',
        ]));

        $response->assertOk()
            ->assertJsonCount(1, 'students')
            ->assertJsonPath('students.0.student_id', $eligibleId)
            ->assertJsonPath('is_cross_section', false);
    }

    public function test_science_core_candidates_include_all_sections_in_the_same_grade_only(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $grade11A = $this->section($schoolYear, 11, 'Electron');
        $grade11B = $this->section($schoolYear, 11, 'Photon');
        $grade12 = $this->section($schoolYear, 12, 'Graviton');
        $subject = $this->subject($schoolYear, 'SCI-CORE-11', 'Science Core 11', 'science_core', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);

        $firstId = $this->enrolledStudent($schoolYear, $grade11A, 11, 'ALPHA', 'ANA');
        $secondId = $this->enrolledStudent($schoolYear, $grade11B, 11, 'BETA', 'BEN');
        $this->enrolledStudent($schoolYear, $grade12, 12, 'GAMMA', 'GIA');

        $response = $this->actingAs($teacher)->getJson(route('class-records.students.candidates', [
            'classRecord' => $record->id,
            'q' => 1,
        ]));

        $response->assertOk()
            ->assertJsonPath('is_cross_section', true)
            ->assertJsonPath('grade_levels', [11]);

        $this->assertEqualsCanonicalizing(
            [$firstId, $secondId],
            collect($response->json('students'))->pluck('student_id')->all(),
        );

        $this->actingAs($teacher)
            ->getJson(route('class-records.students.from-enrollment', [
                'classRecord' => $record->id,
                'q' => 1,
            ]))
            ->assertStatus(422);
    }

    public function test_roster_reordering_preserves_row_identity_and_deactivates_omitted_students(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $section = $this->section($schoolYear, 11, 'Electron');
        $subject = $this->subject($schoolYear, 'SCI-CORE-11', 'Science Core 11', 'science_core', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);
        $studentA = $this->enrolledStudent($schoolYear, $section, 11, 'ALPHA', 'ANA');
        $studentB = $this->enrolledStudent($schoolYear, $section, 11, 'BETA', 'BEN');
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id,
            'quarter' => 1,
            'is_locked' => false,
        ]);
        $rowA = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id,
            'student_id' => $studentA,
            'family_name' => 'ALPHA',
            'given_name' => 'ANA',
            'sex' => 'F',
            'sequence_number' => 1,
            'is_active' => true,
        ]);
        $rowB = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id,
            'student_id' => $studentB,
            'family_name' => 'BETA',
            'given_name' => 'BEN',
            'sex' => 'M',
            'sequence_number' => 2,
            'is_active' => true,
        ]);

        $payload = [
            'students' => [[
                'id' => $rowA->id,
                'student_id' => $studentA,
                'family_name' => 'IGNORED',
                'given_name' => 'IGNORED',
                'middle_initial' => null,
                'sex' => 'F',
                'sequence_number' => 1,
            ]],
        ];

        $this->actingAs($teacher)
            ->postJson(route('class-records.students.upsert', [
                'classRecord' => $record->id,
                'q' => 1,
            ]), $payload)
            ->assertOk();

        $this->assertDatabaseHas('class_record_students', [
            'id' => $rowA->id,
            'student_id' => $studentA,
            'family_name' => 'ALPHA',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('class_record_students', [
            'id' => $rowB->id,
            'student_id' => $studentB,
            'is_active' => false,
        ]);
    }

    public function test_roster_rejects_a_student_outside_the_allowed_scope(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $sectionA = $this->section($schoolYear, 11, 'Electron');
        $sectionB = $this->section($schoolYear, 11, 'Photon');
        $subject = $this->subject($schoolYear, 'MATH11', 'Mathematics 5', 'lecture', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, $sectionA);
        $outsideId = $this->enrolledStudent($schoolYear, $sectionB, 11, 'OUTSIDE', 'STUDENT');

        $this->actingAs($teacher)
            ->postJson(route('class-records.students.upsert', [
                'classRecord' => $record->id,
                'q' => 1,
            ]), [
                'students' => [[
                    'student_id' => $outsideId,
                    'family_name' => 'OUTSIDE',
                    'given_name' => 'STUDENT',
                    'middle_initial' => null,
                    'sex' => 'M',
                    'sequence_number' => 1,
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('students');
    }

    public function test_the_database_rejects_two_active_rows_for_the_same_student_in_one_quarter(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $section = $this->section($schoolYear, 11, 'Electron');
        $subject = $this->subject($schoolYear, 'MATH11', 'Mathematics 5', 'lecture', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, $section);
        $studentId = $this->enrolledStudent($schoolYear, $section, 11, 'ALPHA', 'ANA');
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id,
            'quarter' => 1,
            'is_locked' => false,
        ]);
        ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id,
            'student_id' => $studentId,
            'family_name' => 'ALPHA',
            'given_name' => 'ANA',
            'sex' => 'F',
            'sequence_number' => 1,
            'is_active' => true,
        ]);

        $this->expectException(QueryException::class);

        ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id,
            'student_id' => $studentId,
            'family_name' => 'ALPHA',
            'given_name' => 'ANA',
            'sex' => 'F',
            'sequence_number' => 2,
            'is_active' => true,
        ]);
    }

    public function test_dedupe_migration_survives_duplicate_rows_including_already_deactivated_ones(): void
    {
        // Runs on its own throwaway in-memory SQLite database: the migration's
        // index DDL would implicitly commit on the shared MySQL test schema and
        // corrupt Laravel's transaction bookkeeping for every later test.
        config(['database.connections.dedupe_probe' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge('dedupe_probe');
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('dedupe_probe');

        try {
            Schema::create('class_record_students', function ($t) {
                $t->id();
                $t->unsignedBigInteger('class_record_quarter_id');
                $t->unsignedInteger('student_id')->nullable();
                $t->boolean('is_active')->default(true);
                $t->timestamps();
                // The pre-fix schema: a plain, non-unique index.
                $t->index(['class_record_quarter_id', 'student_id'], 'crstud_quarter_student_idx');
            });
            Schema::create('class_record_scores', function ($t) {
                $t->id();
                $t->unsignedBigInteger('class_record_student_id');
                $t->unsignedBigInteger('class_record_assessment_id');
                $t->decimal('score', 8, 2)->nullable();
                $t->timestamps();
            });
            Schema::create('class_record_attendance_records', function ($t) {
                $t->id();
                $t->unsignedBigInteger('class_record_attendance_date_id');
                $t->unsignedBigInteger('class_record_student_id');
                $t->string('status')->nullable();
                $t->boolean('synced_from_homeroom')->default(false);
                $t->boolean('incomplete_uniform')->default(false);
                $t->timestamps();
            });

            $row = fn (int $studentId, bool $active) => DB::table('class_record_students')->insertGetId([
                'class_record_quarter_id' => 1, 'student_id' => $studentId, 'is_active' => $active,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // A: two active duplicates.  B: keeper active + loser already
            // deactivated but still pointing at the student (a partly-run earlier
            // attempt) — the state that broke the first production deploy.
            $keeperA = $row(10, true);
            $loserA = $row(10, true);
            $keeperB = $row(20, true);
            $loserB = $row(20, false);
            DB::table('class_record_scores')->insert([
                'class_record_student_id' => $loserA, 'class_record_assessment_id' => 5, 'score' => 9,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // Resume from the half-applied state the failed run left: old plain
            // index already dropped, unique index not yet built.
            Schema::table('class_record_students', fn ($t) => $t->dropIndex('crstud_quarter_student_idx'));

            $migration = require database_path('migrations/2026_09_30_100000_dedupe_and_constrain_class_record_students.php');
            $migration->up();

            $this->assertSame(4, DB::table('class_record_students')->count(), 'no roster row may be deleted');
            foreach ([$keeperA, $keeperB] as $id) {
                $kept = DB::table('class_record_students')->find($id);
                $this->assertSame(1, (int) $kept->is_active);
                $this->assertNotNull($kept->student_id);
            }
            foreach ([$loserA, $loserB] as $id) {
                $lost = DB::table('class_record_students')->find($id);
                $this->assertSame(0, (int) $lost->is_active);
                $this->assertNull($lost->student_id);
            }
            // The loser's score was merged onto the keeper, not lost.
            $this->assertSame(
                9.0,
                (float) DB::table('class_record_scores')->where('class_record_student_id', $keeperA)->value('score'),
            );

            // The unique index is in force, and re-running the migration is a no-op.
            $migration->up();
            $this->expectException(QueryException::class);
            $row(10, true);
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    public function test_upsert_merges_onto_the_winner_when_it_loses_a_concurrent_insert_race(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $section = $this->section($schoolYear, 11, 'Electron');
        $subject = $this->subject($schoolYear, 'MATH11', 'Mathematics 5', 'lecture', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, $section);
        $studentId = $this->enrolledStudent($schoolYear, $section, 11, 'ALPHA', 'ANA');
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id,
            'quarter' => 1,
            'is_locked' => false,
        ]);

        // Simulate another request's transaction committing a roster row for
        // this exact student in this exact quarter the instant before ours
        // tries to insert its own — the race the controller must survive
        // without creating a second active row for the same student.
        $winnerId = null;
        ClassRecordStudent::creating(function () use (&$winnerId, $quarter, $studentId) {
            if ($winnerId === null) {
                $winnerId = DB::table('class_record_students')->insertGetId([
                    'class_record_quarter_id' => $quarter->id,
                    'student_id' => $studentId,
                    'family_name' => 'ALPHA',
                    'given_name' => 'ANA',
                    'sex' => 'F',
                    'sequence_number' => 9,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        try {
            $this->actingAs($teacher)
                ->postJson(route('class-records.students.upsert', [
                    'classRecord' => $record->id,
                    'q' => 1,
                ]), [
                    'students' => [[
                        'student_id' => $studentId,
                        'family_name' => 'ALPHA',
                        'given_name' => 'ANA',
                        'middle_initial' => null,
                        'sex' => 'F',
                        'sequence_number' => 1,
                    ]],
                ])
                ->assertOk();
        } finally {
            ClassRecordStudent::flushEventListeners();
        }

        $this->assertSame(1, ClassRecordStudent::where('class_record_quarter_id', $quarter->id)
            ->where('student_id', $studentId)
            ->where('is_active', true)
            ->count());

        $this->assertDatabaseHas('class_record_students', [
            'id' => $winnerId,
            'student_id' => $studentId,
            'sequence_number' => 1,
            'is_active' => true,
        ]);
    }

    public function test_science_core_class_record_can_be_created_without_a_section(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $subject = $this->subject($schoolYear, 'SCI-CORE-12', 'Science Core 12', 'science_core', 12);

        $response = $this->actingAs($teacher)->postJson(route('class-records.store'), [
            'subject_id' => $subject->id,
            'grading_option_id' => $option->id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.section_id', null)
            ->assertJsonPath('data.year_level_section', 'Grade 12 — Science Core');
    }

    public function test_final_grades_match_the_master_student_across_different_quarter_row_ids(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $category = GradingCategory::create([
            'grading_option_id' => $option->id,
            'name' => 'Assessments',
            'code' => 'AA',
            'weight' => 1,
            'max_assessments' => 1,
            'sort_order' => 1,
        ]);
        $section = $this->section($schoolYear, 11, 'Electron');
        $subject = $this->subject($schoolYear, 'SCI-CORE-11', 'Science Core 11', 'science_core', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);
        $studentId = $this->enrolledStudent($schoolYear, $section, 11, 'ALPHA', 'ANA');
        $this->seed(StanineLookupSeeder::class);

        $rosterRowIds = [];
        foreach ([1, 2, 3, 4] as $quarterNumber) {
            $quarter = ClassRecordQuarter::create([
                'class_record_id' => $record->id,
                'quarter' => $quarterNumber,
                'is_locked' => false,
            ]);
            $rosterRow = ClassRecordStudent::create([
                'class_record_quarter_id' => $quarter->id,
                'student_id' => $studentId,
                'family_name' => 'ALPHA',
                'given_name' => 'ANA',
                'sex' => 'F',
                'sequence_number' => 1,
                'is_active' => true,
            ]);
            $assessment = ClassRecordAssessment::create([
                'class_record_quarter_id' => $quarter->id,
                'grading_category_id' => $category->id,
                'assessment_type' => 'formative',
                'is_graded' => true,
                'is_major' => false,
                'assessment_number' => 1,
                'title' => "Quarter {$quarterNumber} Assessment",
                'max_score' => 100,
                'sort_order' => 1,
            ]);
            ClassRecordScore::create([
                'class_record_student_id' => $rosterRow->id,
                'class_record_assessment_id' => $assessment->id,
                'score' => 100,
            ]);
            $rosterRowIds[] = $rosterRow->id;
        }

        $this->assertCount(4, array_unique($rosterRowIds));

        $this->actingAs($teacher)
            ->getJson(route('class-records.final-grades', $record))
            ->assertOk()
            ->assertJsonCount(1, 'students')
            ->assertJsonPath('students.0.studentId', $studentId);

        $record->update(['status' => 'checked']);
        app(StudentTranscriptService::class)->computeAndSave($studentId, $schoolYear->id);

        $this->assertDatabaseHas('student_annual_grades', [
            'student_id' => $studentId,
            'class_record_id' => $record->id,
            'subject_id' => $subject->id,
        ]);
    }

    public function test_elective_is_limited_to_its_grade_until_cross_grade_is_enabled(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $g10 = $this->section($schoolYear, 10, 'Newton');
        $g11 = $this->section($schoolYear, 11, 'Electron');
        $g12 = $this->section($schoolYear, 12, 'Graviton');
        $g9 = $this->section($schoolYear, 9, 'Curie');
        $subject = $this->subject($schoolYear, 'EL-AGR-11', 'Agriculture', 'elective', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);

        $own = $this->enrolledStudent($schoolYear, $g11, 11, 'ALPHA', 'ANA');
        $tenth = $this->enrolledStudent($schoolYear, $g10, 10, 'BETA', 'BEN');
        $twelfth = $this->enrolledStudent($schoolYear, $g12, 12, 'GAMMA', 'GIA');
        $this->enrolledStudent($schoolYear, $g9, 9, 'DELTA', 'DAN');

        $url = route('class-records.students.candidates', ['classRecord' => $record->id, 'q' => 1]);

        $this->actingAs($teacher)->getJson($url)
            ->assertOk()->assertJsonPath('grade_levels', [11]);

        $this->actingAs($teacher)
            ->putJson(route('class-records.cross-grade', $record), ['allow_cross_grade' => true])
            ->assertOk();

        $response = $this->actingAs($teacher)->getJson($url)->assertOk()
            ->assertJsonPath('grade_levels', [10, 11, 12]);
        $this->assertEqualsCanonicalizing(
            [$own, $tenth, $twelfth],
            collect($response->json('students'))->pluck('student_id')->all(),
        );

        $this->actingAs($teacher)->postJson(route('class-records.students.upsert', ['classRecord' => $record->id, 'q' => 1]), [
            'students' => [[
                'student_id' => $tenth, 'family_name' => 'X', 'given_name' => 'X', 'sex' => 'M', 'sequence_number' => 1,
            ]],
        ])->assertOk();
    }

    public function test_cross_grade_cannot_be_disabled_while_other_grade_students_are_active(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $g10 = $this->section($schoolYear, 10, 'Newton');
        $subject = $this->subject($schoolYear, 'EL-AGR-11', 'Agriculture', 'elective', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);
        $record->update(['allow_cross_grade' => true]);
        $tenth = $this->enrolledStudent($schoolYear, $g10, 10, 'BETA', 'BEN');

        $this->actingAs($teacher)->postJson(route('class-records.students.upsert', ['classRecord' => $record->id, 'q' => 1]), [
            'students' => [[
                'student_id' => $tenth, 'family_name' => 'X', 'given_name' => 'X', 'sex' => 'M', 'sequence_number' => 1,
            ]],
        ])->assertOk();

        $this->actingAs($teacher)
            ->putJson(route('class-records.cross-grade', $record), ['allow_cross_grade' => false])
            ->assertStatus(422);
        $this->assertTrue($record->fresh()->allow_cross_grade);
    }

    public function test_cross_grade_toggle_is_elective_only(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $subject = $this->subject($schoolYear, 'SCI-CORE-11', 'Science Core 11', 'science_core', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);

        $this->actingAs($teacher)
            ->putJson(route('class-records.cross-grade', $record), ['allow_cross_grade' => true])
            ->assertStatus(422);
    }

    public function test_elective_record_created_without_a_section_is_attached_to_its_elective_section(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $elecSection = $this->section($schoolYear, 12, 'ELEC-EL-BIO4-G12');
        $subject = $this->subject($schoolYear, 'EL-BIO4-G12', 'Elective: Biology 4', 'elective', 12);

        $this->actingAs($teacher)->postJson(route('class-records.store'), [
            'subject_id' => $subject->id,
            'grading_option_id' => $option->id,
        ])->assertCreated();

        $this->assertDatabaseHas('class_records', [
            'subject_id' => $subject->id,
            'section_id' => $elecSection->id,
        ]);
    }

    public function test_repair_migration_attaches_sectionless_elective_records_and_assignments(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $elecSection = $this->section($schoolYear, 12, 'ELEC-EL-BIO4-G12');
        $subject = $this->subject($schoolYear, 'EL-BIO4-G12', 'Elective: Biology 4', 'elective', 12);
        $orphan = $this->subject($schoolYear, 'EL-NONE-G12', 'Elective: No Section', 'elective', 12);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);
        $orphanRecord = $this->classRecord($teacher, $schoolYear, $option, $orphan, null);

        (include database_path('migrations/2026_10_06_170000_attach_sectionless_elective_records_to_their_elective_section.php'))->up();

        $this->assertSame($elecSection->id, $record->fresh()->section_id);
        $this->assertSame("G-12 ELEC-EL-BIO4-G12", $record->fresh()->year_level_section);
        $this->assertNull($orphanRecord->fresh()->section_id);
    }

    public function test_late_added_student_is_slotted_alphabetically_by_the_server(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $section = $this->section($schoolYear, 11, 'Electron');
        $subject = $this->subject($schoolYear, 'SCI-CORE-11', 'Science Core 11', 'science_core', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);
        $ana = $this->enrolledStudent($schoolYear, $section, 11, 'ALPHA', 'ANA');
        $cy = $this->enrolledStudent($schoolYear, $section, 11, 'GAMMA', 'CY');
        $ben = $this->enrolledStudent($schoolYear, $section, 11, 'BETA', 'BEN');
        $quarter = ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => 1, 'is_locked' => false]);
        $rowAna = ClassRecordStudent::create(['class_record_quarter_id' => $quarter->id, 'student_id' => $ana, 'family_name' => 'ALPHA', 'given_name' => 'ANA', 'sex' => 'F', 'sequence_number' => 1, 'is_active' => true]);
        $rowCy = ClassRecordStudent::create(['class_record_quarter_id' => $quarter->id, 'student_id' => $cy, 'family_name' => 'GAMMA', 'given_name' => 'CY', 'sex' => 'M', 'sequence_number' => 2, 'is_active' => true]);

        // A stale client sends the late student last with the next number.
        $this->actingAs($teacher)
            ->postJson(route('class-records.students.upsert', ['classRecord' => $record->id, 'q' => 1]), [
                'students' => [
                    ['id' => $rowAna->id, 'student_id' => $ana, 'family_name' => 'ALPHA', 'given_name' => 'ANA', 'sex' => 'F', 'sequence_number' => 1],
                    ['id' => $rowCy->id, 'student_id' => $cy, 'family_name' => 'GAMMA', 'given_name' => 'CY', 'sex' => 'M', 'sequence_number' => 2],
                    ['id' => null, 'student_id' => $ben, 'family_name' => 'BETA', 'given_name' => 'BEN', 'sex' => 'M', 'sequence_number' => 3],
                ],
            ])
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            ['ALPHA' => 1, 'BETA' => 2, 'GAMMA' => 3],
            ClassRecordStudent::where('class_record_quarter_id', $quarter->id)->pluck('sequence_number', 'family_name')->all(),
        );
    }

    public function test_resequence_orders_ties_and_gaps_alphabetically_and_skips_inactive_rows(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $subject = $this->subject($schoolYear, 'SCI-CORE-11', 'Science Core 11', 'science_core', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);
        $quarter = ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => 1, 'is_locked' => true]);
        foreach ([['ZED', 'A', 5, true], ['ABAD', 'B', 5, true], ['MORA', 'C', 9, true], ['OLD', 'D', 1, false]] as [$family, $given, $seq, $active]) {
            ClassRecordStudent::create(['class_record_quarter_id' => $quarter->id, 'family_name' => $family, 'given_name' => $given, 'sex' => 'M', 'sequence_number' => $seq, 'is_active' => $active]);
        }

        $changed = app(\App\Services\ClassRecord\ClassRecordRosterService::class)->resequence($quarter->id);

        $this->assertSame(3, $changed);
        $this->assertEqualsCanonicalizing(
            ['ABAD' => 1, 'MORA' => 2, 'ZED' => 3, 'OLD' => 1],
            ClassRecordStudent::where('class_record_quarter_id', $quarter->id)->pluck('sequence_number', 'family_name')->all(),
        );
    }

    public function test_resequence_command_is_dry_run_by_default_and_includes_locked_quarters(): void
    {
        [$teacher, $schoolYear, $option] = $this->baseRecords();
        $subject = $this->subject($schoolYear, 'SCI-CORE-11', 'Science Core 11', 'science_core', 11);
        $record = $this->classRecord($teacher, $schoolYear, $option, $subject, null);
        $quarter = ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => 1, 'is_locked' => true]);
        $late = ClassRecordStudent::create(['class_record_quarter_id' => $quarter->id, 'family_name' => 'ZED', 'given_name' => 'A', 'sex' => 'M', 'sequence_number' => 1, 'is_active' => true]);
        $first = ClassRecordStudent::create(['class_record_quarter_id' => $quarter->id, 'family_name' => 'ABAD', 'given_name' => 'B', 'sex' => 'M', 'sequence_number' => 2, 'is_active' => true]);

        $this->artisan('class-record:resequence-students')->assertSuccessful();
        $this->assertSame(1, $late->fresh()->sequence_number);

        \Illuminate\Support\Facades\Storage::fake('s3');
        $this->artisan('class-record:resequence-students', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, $first->fresh()->sequence_number);
        $backups = \Illuminate\Support\Facades\Storage::disk('s3')->files('backups');
        $this->assertCount(1, $backups);
        $this->assertSame([1, 2], collect(json_decode(\Illuminate\Support\Facades\Storage::disk('s3')->get($backups[0]), true))->pluck('sequence_number')->sort()->values()->all());
        $this->assertSame(2, $late->fresh()->sequence_number);
    }

    private function baseRecords(): array
    {
        $teacher = User::factory()->create(['email_verified_at' => now()]);
        $schoolYear = SchoolYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-08-01',
            'end_date' => '2027-05-31',
            'is_current' => true,
            'status' => 'active',
        ]);
        $option = GradingOption::create([
            'name' => 'Standard',
            'is_active' => true,
        ]);

        return [$teacher, $schoolYear, $option];
    }

    private function section(SchoolYear $schoolYear, int $grade, string $name): Section
    {
        return Section::create([
            'levelid' => $grade,
            'sectionname' => $name,
            'syid' => $schoolYear->id,
            'school_year_id' => $schoolYear->id,
            'is_active' => true,
        ]);
    }

    private function subject(
        SchoolYear $schoolYear,
        string $code,
        string $name,
        string $type,
        int $grade,
    ): Subject {
        return Subject::create([
            'school_year_id' => $schoolYear->id,
            'code' => $code,
            'name' => $name,
            'subject_type' => $type,
            'grade_level' => $grade,
            'is_active' => true,
        ]);
    }

    private function classRecord(
        User $teacher,
        SchoolYear $schoolYear,
        GradingOption $option,
        Subject $subject,
        ?Section $section,
    ): ClassRecord {
        return ClassRecord::create([
            'subject_id' => $subject->id,
            'section_id' => $section?->id,
            'teacher_id' => $teacher->id,
            'grading_option_id' => $option->id,
            'school_year_id' => $schoolYear->id,
            'school_year' => $schoolYear->name,
            'subject_name' => $subject->name,
            'year_level_section' => $section
                ? "G-{$section->levelid} {$section->sectionname}"
                : "Grade {$subject->grade_level} — Cross-section",
            'status' => 'draft',
        ]);
    }

    private function enrolledStudent(
        SchoolYear $schoolYear,
        Section $section,
        int $grade,
        string $lastName,
        string $firstName,
    ): int {
        $studentId = DB::table('students')->insertGetId([
            'lastname' => $lastName,
            'firstname' => $firstName,
            'middlename' => null,
            'sex' => $firstName === 'ANA' ? 'Female' : 'Male',
            'status' => 'active',
        ]);

        StudentEnrollment::create([
            'student_id' => $studentId,
            'school_year_id' => $schoolYear->id,
            'section_id' => $section->id,
            'grade_level' => $grade,
            'enrollment_type' => 'returning',
            'status' => 'enrolled',
            'enrollment_date' => '2026-08-01',
        ]);

        return $studentId;
    }
}
