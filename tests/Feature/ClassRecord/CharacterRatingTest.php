<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterRating;
use App\Models\ClassRecord\ClassRecordCharacterSubmission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\Feature\ClassRecord\Concerns\ReadiesSigner;
use Tests\TestCase;

/** SWR-2026-0006 — CIM 4.6 Character Rating entered by subject teachers in the class record. */
class CharacterRatingTest extends TestCase
{
    use BuildsClassRecordWorld;
    use ReadiesSigner;
    use RefreshDatabase;

    private User $teacher;
    private ClassRecord $record;
    private ClassRecordQuarter $quarter;
    /** @var list<ClassRecordStudent> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->teacher = User::factory()->create();
        $this->readyToSign($this->teacher);
        $this->record = $this->makeRecord($this->teacher);
        $this->quarter = $this->makeQuarter($this->record, 1);
        foreach ([['ALPHA', 'Al'], ['BRAVO', 'Bo']] as $i => [$f, $g]) {
            $this->students[] = ClassRecordStudent::create([
                'class_record_quarter_id' => $this->quarter->id, 'family_name' => $f, 'given_name' => $g,
                'sex' => 'M', 'sequence_number' => $i + 1, 'is_active' => true,
            ]);
        }
    }

    private function url(string $name, int $q = 1): string
    {
        return route("class-records.character-rating.{$name}", [$this->record->id, $q]);
    }

    private function rateAll(User $user, string $rating = 'VG'): void
    {
        $this->actingAs($user)->postJson($this->url('fill'), ['rating' => $rating, 'only_blank' => true])->assertOk();
    }

    public function test_teacher_saves_a_row_and_reads_it_back(): void
    {
        $s = $this->students[0];
        $res = $this->actingAs($this->teacher)->postJson($this->url('store'), [
            'class_record_student_id' => $s->id, 'ratings' => ['A' => 'E', 'B' => 'VG', 'G' => 'NI'],
        ])->assertOk();
        $this->assertSame('E', $res->json('ratings.A'));

        $idx = $this->actingAs($this->teacher)->getJson($this->url('index'))->assertOk();
        $this->assertTrue($idx->json('is_rater'));
        $this->assertSame('NI', $idx->json("mine.{$s->id}.G"));
        $this->assertSame('draft', $idx->json('status'));
        $this->assertCount(2, $idx->json('students'));
    }

    public function test_only_a_teacher_on_the_record_can_write_and_others_never_see_ratings(): void
    {
        $this->rateAll($this->teacher, 'E');
        $other = User::factory()->create();

        $this->actingAs($other)->postJson($this->url('store'), ['class_record_student_id' => $this->students[0]->id, 'ratings' => ['A' => 'NI']])->assertForbidden();
        $this->actingAs($other)->getJson($this->url('index'))->assertForbidden();

        // an Administrator may look at the board but is not a rater and sees no individual ratings
        $admin = $this->adminUser();
        $this->actingAs($admin)->postJson($this->url('store'), ['class_record_student_id' => $this->students[0]->id, 'ratings' => ['A' => 'NI']])->assertForbidden();
        $view = $this->actingAs($admin)->getJson($this->url('index'))->assertOk();
        $this->assertFalse($view->json('is_rater'));
        $this->assertEmpty($view->json('mine'));
        $this->assertSame('in_progress', $view->json('board.0.status'));
    }

    public function test_invalid_values_and_foreign_students_are_rejected(): void
    {
        $this->actingAs($this->teacher)->postJson($this->url('store'), ['class_record_student_id' => $this->students[0]->id, 'ratings' => ['A' => 'GOOD']])->assertStatus(422);
        $this->actingAs($this->teacher)->postJson($this->url('store'), ['class_record_student_id' => $this->students[0]->id, 'ratings' => ['Z' => 'E']])->assertStatus(422);
        $this->actingAs($this->teacher)->postJson($this->url('store'), ['class_record_student_id' => 999999, 'ratings' => ['A' => 'E']])->assertStatus(422);
        $this->assertSame(0, ClassRecordCharacterRating::count());
    }

    public function test_complete_requires_every_trait_of_every_student(): void
    {
        $this->actingAs($this->teacher)->postJson($this->url('store'), ['class_record_student_id' => $this->students[0]->id, 'ratings' => ['A' => 'E']])->assertOk();
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => '123456'])->assertStatus(422);

        $this->rateAll($this->teacher);
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => '123456'])->assertOk()->assertJsonPath('status', 'complete');
        $this->assertTrue(ClassRecordCharacterSubmission::where('rater_id', $this->teacher->id)->first()->isComplete());
    }

    public function test_editing_a_completed_sheet_sends_it_back_to_draft(): void
    {
        $this->rateAll($this->teacher);
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => '123456'])->assertOk();

        $this->actingAs($this->teacher)->postJson($this->url('store'), ['class_record_student_id' => $this->students[1]->id, 'ratings' => ['C' => 'NI']])->assertOk();

        $this->assertSame('draft', ClassRecordCharacterSubmission::where('rater_id', $this->teacher->id)->first()->status);
    }

    public function test_locked_quarter_is_read_only(): void
    {
        $this->rateAll($this->teacher);
        ClassRecordQuarter::whereKey($this->quarter->id)->update(['is_locked' => true]);

        $this->actingAs($this->teacher)->postJson($this->url('store'), ['class_record_student_id' => $this->students[0]->id, 'ratings' => ['A' => 'NI']])->assertStatus(422);
        $this->actingAs($this->teacher)->getJson($this->url('index'))->assertOk()->assertJsonPath('locked', true);
    }

    public function test_each_co_teacher_is_a_separate_rater(): void
    {
        $co = User::factory()->create();
        \App\Models\ClassRecord\ClassRecordTeacher::create(['class_record_id' => $this->record->id, 'subject_id' => $this->makeSubject()->id, 'user_id' => $co->id, 'is_primary' => false]);
        \App\Models\ClassRecord\ClassRecordTeacher::create(['class_record_id' => $this->record->id, 'subject_id' => $this->record->subject_id, 'user_id' => $this->teacher->id, 'is_primary' => true]);

        $this->rateAll($this->teacher, 'E');
        $this->rateAll($co, 'NI');

        $this->assertSame(2, ClassRecordCharacterRating::where('class_record_student_id', $this->students[0]->id)->count());
        $this->assertSame('NI', $this->actingAs($co)->getJson($this->url('index'))->json("mine.{$this->students[0]->id}.A"));
        $this->assertSame('E', $this->actingAs($this->teacher)->getJson($this->url('index'))->json("mine.{$this->students[0]->id}.A"));
    }

    public function test_quarter_submission_is_refused_until_every_teacher_completes(): void
    {
        $svc = app(QuarterApprovalService::class);
        $this->unitHeadFor($this->teacher);

        try {
            $svc->submit($this->record, 1, $this->teacher->fresh(), '123456');
            $this->fail('expected the Character Rating gate to refuse');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString('Character Rating', $e->getMessage());
            $this->assertStringContainsString($this->teacher->name, $e->getMessage());
        }
        $this->assertFalse((bool) $this->quarter->fresh()->is_locked);
        $this->assertSame([$this->teacher->name], $svc->quarterStats($this->record, 1)['character_pending']);

        $this->rateAll($this->teacher);
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => '123456'])->assertOk();

        $svc->submit($this->record, 1, $this->teacher->fresh(), '123456');
        $this->assertTrue((bool) $this->quarter->fresh()->is_locked);
    }

    public function test_a_quarter_with_no_students_is_not_gated(): void
    {
        $empty = $this->makeRecord($this->teacher);
        $this->makeQuarter($empty, 1);

        $this->assertSame([], app(\App\Services\ClassRecord\CharacterRatingService::class)->missingRaters($empty, 1));
    }
}
