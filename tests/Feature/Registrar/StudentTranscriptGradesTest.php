<?php

namespace Tests\Feature\Registrar;

use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\Registrar\StudentAnnualGrade;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordQuarterGradesService;
use App\Services\Registrar\StudentTranscriptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\SCM\BuildsScmWorld;
use Tests\TestCase;

/**
 * The transcript must grade each quarter exactly as the class record page does:
 * the quarter's own grading option, and compliance subjects kept out of the numeric standing.
 */
class StudentTranscriptGradesTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $sid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($this->sid);
    }

    public function test_quarter_with_its_own_grading_option_is_graded_with_that_option(): void
    {
        $record = $this->makeScmClassRecord('STEM Research 3', [$this->sid => 90]);

        // Q1 switches to a different option; the record's default option no longer owns the assessment's category.
        $override = GradingOption::create(['name' => 'Override', 'is_active' => true, 'grading_mode' => 'numeric']);
        $category = GradingCategory::create([
            'grading_option_id' => $override->id, 'name' => 'Written Work', 'code' => 'WW',
            'weight' => 1.0, 'max_assessments' => 5, 'sort_order' => 1,
        ]);
        $quarter = $record->quarters()->where('quarter', 1)->first();
        $quarter->update(['grading_option_id' => $override->id]);
        $quarter->assessments()->update(['grading_category_id' => $category->id]);

        $row = $this->transcriptRow($record->fresh());
        $page = app(ClassRecordQuarterGradesService::class)->computeAll($record->fresh())[1]['students'][0]['runningGrade'];

        $this->assertEquals(1.25, $page);
        $this->assertEquals($page, $row['q1_ge'], 'Transcript Q1 must match the class record page, not collapse to 5.00.');
        $this->assertEquals(1.25, $row['final_ge']);
    }

    public function test_compliance_subject_stores_a_remark_and_stays_out_of_the_standing(): void
    {
        $numeric = $this->makeScmClassRecord('Math 1', [$this->sid => 90]);
        $compliance = $this->makeScmClassRecord('Values Education 1', [$this->sid => 1], compliance: true, max: 1);
        $numeric->update(['status' => 'checked']);
        $compliance->update(['status' => 'checked']);

        app(StudentTranscriptService::class)->computeAndSave($this->sid, $this->sy->id);

        $this->assertDatabaseHas('student_annual_grades', ['class_record_id' => $numeric->id, 'final_ge' => 1.25]);
        $ve = StudentAnnualGrade::where('class_record_id', $compliance->id)->first();
        $this->assertNotNull($ve);
        $this->assertNull($ve->final_ge, 'A compliance subject has no GE.');
        $this->assertNotNull($ve->remarks);

        $standing = app(StudentTranscriptService::class)->computeStanding($this->sid, $this->sy->id, 7, User::factory()->create()->id);
        $this->assertSame(1, $standing->subject_count);
        $this->assertSame(0, $standing->failed_subject_count);
    }

    private function transcriptRow($record): ?array
    {
        $m = new \ReflectionMethod(StudentTranscriptService::class, 'computeGradeForRecord');
        $m->setAccessible(true);

        return $m->invoke(app(StudentTranscriptService::class), $record, $this->sid, []);
    }
}
