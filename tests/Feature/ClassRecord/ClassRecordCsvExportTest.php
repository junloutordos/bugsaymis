<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterRating;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\SCM\BuildsScmWorld;
use Tests\TestCase;

/**
 * Per-quarter CSV for the PSHS system: student_no, name, grade, a–g character ratings, remarks.
 * Only an approved quarter exports; ratings are consolidated across the record's teachers.
 */
class ClassRecordCsvExportTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private ClassRecord $record;

    private int $alpha;

    private int $bravo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->alpha = $this->makeScmStudent('ALPHA', 'Al', 'M', ['pisaysystemID' => '26-0001']);
        $this->bravo = $this->makeScmStudent('BRAVO', 'Bo', 'F', ['pisaysystemID' => '26-0002']);
        // Alpha 86 → GE/Final 1.50; Bravo has no score row at all.
        $this->record = $this->makeScmClassRecord('English 2', [$this->alpha => 86, $this->bravo => null]);
        $this->approve(1);
    }

    private function teacher(): User
    {
        return User::findOrFail($this->record->teacher_id);
    }

    private function quarter(int $q = 1): ClassRecordQuarter
    {
        return ClassRecordQuarter::where('class_record_id', $this->record->id)->where('quarter', $q)->firstOrFail();
    }

    private function approve(int $q): void
    {
        $quarter = $this->quarter($q);
        $quarter->update(['is_locked' => true]);
        ClassRecordQuarterApproval::create([
            'class_record_id' => $this->record->id, 'class_record_quarter_id' => $quarter->id, 'quarter' => $q,
            'type' => ClassRecordQuarterApproval::TYPE_SUBMISSION, 'cycle' => 1,
            'status' => ClassRecordQuarterApproval::STATUS_APPROVED,
            'requested_by_id' => $this->record->teacher_id, 'requested_at' => now(),
        ]);
    }

    private function crs(int $studentId, int $q = 1): ClassRecordStudent
    {
        return ClassRecordStudent::where('class_record_quarter_id', $this->quarter($q)->id)->where('student_id', $studentId)->firstOrFail();
    }

    /** @param array<string,string> $traits e.g. ['A' => 'E', 'B' => 'VG'] */
    private function rate(ClassRecordStudent $student, User $rater, array $traits): void
    {
        $cols = [];
        foreach ($traits as $code => $rating) {
            $cols[ClassRecordCharacterRating::TRAIT_COLUMNS[$code]] = $rating;
        }
        ClassRecordCharacterRating::create([
            'class_record_quarter_id' => $student->class_record_quarter_id, 'class_record_student_id' => $student->id,
            'rater_id' => $rater->id,
        ] + $cols);
    }

    private function url(int $q = 1): string
    {
        return route('class-records.quarters.export-csv', [$this->record->id, $q]);
    }

    /** @return list<list<string>> parsed rows, header first, BOM stripped */
    private function rows($response): array
    {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $response->getContent());
        $lines = array_values(array_filter(preg_split('/\r\n|\n/', $body), fn ($l) => $l !== ''));

        return array_map('str_getcsv', $lines);
    }

    public function test_exports_the_template_columns_with_grade_and_ratings(): void
    {
        $this->rate($this->crs($this->alpha), $this->teacher(), ['A' => 'E', 'B' => 'VG', 'C' => 'NI', 'D' => 'E', 'E' => 'E', 'F' => 'VG', 'G' => 'VG']);

        $res = $this->actingAs($this->teacher())->get($this->url())->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('.csv', $res->headers->get('Content-Disposition'));

        $rows = $this->rows($res);
        $this->assertSame(['student_no', 'name', 'grade', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'remarks'], $rows[0]);
        $this->assertCount(3, $rows);
        $this->assertSame(['26-0001', 'F, G', '1.50', 'E', 'VG', 'NI', 'E', 'E', 'VG', 'VG', ''], $rows[1]);
    }

    public function test_a_student_without_scores_has_a_blank_grade_and_unrated_traits_are_blank(): void
    {
        $this->rate($this->crs($this->alpha), $this->teacher(), ['A' => 'E']);

        $rows = $this->rows($this->actingAs($this->teacher())->get($this->url())->assertOk());

        $this->assertSame(['26-0002', 'F, G', '', '', '', '', '', '', '', '', ''], $rows[2]);
        $this->assertSame(['E', '', '', '', '', '', ''], array_slice($rows[1], 3, 7));
    }

    public function test_a_student_without_a_linked_master_record_has_a_blank_student_no(): void
    {
        $quarter = $this->quarter();
        ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => null, 'family_name' => 'CHARLIE', 'given_name' => 'Cy',
            'sequence_number' => 3, 'is_active' => true,
        ]);

        $rows = $this->rows($this->actingAs($this->teacher())->get($this->url())->assertOk());

        $this->assertSame('', $rows[3][0]);
        $this->assertSame('F, G', $rows[1][1]);
    }

    public function test_quarter_two_exports_the_cumulative_final_grade(): void
    {
        $this->makeScmClassRecord('English 2', [$this->alpha => 78], false, 100, 2, $this->record);
        $this->approve(2);

        $rows = $this->rows($this->actingAs($this->teacher())->get($this->url(2))->assertOk());

        // Q2 GE 1.75 with Q1 final 1.50 → average 1.666 → Final Grade 1.75 (see ClassRecordGradingV2Test).
        $this->assertSame('1.75', $rows[1][2]);
    }

    public function test_a_quarter_that_is_not_approved_cannot_be_exported(): void
    {
        ClassRecordQuarterApproval::query()->delete();
        $this->quarter()->update(['is_locked' => false]);

        $this->actingAs($this->teacher())->get($this->url())->assertStatus(422);
    }

    public function test_only_a_teacher_on_the_record_or_an_admin_can_export(): void
    {
        $this->actingAs(User::factory()->create())->get($this->url())->assertForbidden();
    }

    public function test_a_compliance_mode_record_has_no_numeric_grade_to_export(): void
    {
        $record = $this->makeScmClassRecord('Values Education 2', [$this->alpha => 100], true);
        $quarter = ClassRecordQuarter::where('class_record_id', $record->id)->firstOrFail();
        $quarter->update(['is_locked' => true]);
        ClassRecordQuarterApproval::create([
            'class_record_id' => $record->id, 'class_record_quarter_id' => $quarter->id, 'quarter' => 1,
            'type' => 'submission', 'cycle' => 1, 'status' => 'approved',
            'requested_by_id' => $record->teacher_id, 'requested_at' => now(),
        ]);

        $this->actingAs(User::findOrFail($record->teacher_id))
            ->get(route('class-records.quarters.export-csv', [$record->id, 1]))->assertStatus(422);
    }

    public function test_shared_record_ratings_are_consolidated_across_all_teachers_with_the_scm_tie_rule(): void
    {
        $t1 = $this->teacher();
        $t2 = User::factory()->create();
        $t3 = User::factory()->create();
        // One co-teacher per subject, as on a PEHM record (unique per record + subject).
        foreach ([$t1, $t2, $t3] as $i => $t) {
            $subject = Subject::create([
                'school_year_id' => $this->sy->id, 'code' => "PEHM-{$i}", 'name' => "PEHM {$i}", 'credit_units' => 1,
                'lecture_hours' => 1, 'load_units' => 1, 'subject_type' => 'lecture', 'grade_level' => 7,
                'sessions_per_week' => 2, 'minutes_per_session' => 60, 'is_active' => true,
            ]);
            ClassRecordTeacher::create(['class_record_id' => $this->record->id, 'subject_id' => $subject->id, 'user_id' => $t->id, 'is_primary' => $t->is($t1)]);
        }
        $alpha = $this->crs($this->alpha);
        // A: E,E,VG → E.  B: VG,VG,E → VG.  C: E,VG,NI → three-way tie → E.  D: VG,NI,NI → NI.  E: only t1 rated → E.  F,G unrated.
        $this->rate($alpha, $t1, ['A' => 'E', 'B' => 'VG', 'C' => 'E', 'D' => 'VG', 'E' => 'E']);
        $this->rate($alpha, $t2, ['A' => 'E', 'B' => 'VG', 'C' => 'VG', 'D' => 'NI']);
        $this->rate($alpha, $t3, ['A' => 'VG', 'B' => 'E', 'C' => 'NI', 'D' => 'NI']);

        // Any teacher on the shared record can export, not just the primary.
        $rows = $this->rows($this->actingAs($t2)->get($this->url())->assertOk());

        $this->assertSame(['E', 'VG', 'E', 'NI', 'E', '', ''], array_slice($rows[1], 3, 7));
    }

    public function test_cells_that_spreadsheets_would_run_as_formulas_are_neutralised(): void
    {
        $this->crs($this->alpha)->update(['family_name' => '=CMD()', 'given_name' => 'Al']);

        $rows = $this->rows($this->actingAs($this->teacher())->get($this->url())->assertOk());

        $this->assertSame("'=CMD(), Al", $rows[1][1]);
    }

    public function test_inactive_students_are_left_out(): void
    {
        $this->crs($this->bravo)->update(['is_active' => false]);

        $rows = $this->rows($this->actingAs($this->teacher())->get($this->url())->assertOk());

        $this->assertCount(2, $rows);
    }
}
