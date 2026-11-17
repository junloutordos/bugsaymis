<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterSubmission as Submission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\ClassRecord\CharacterRatingPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\Feature\ClassRecord\Concerns\ReadiesSigner;
use Tests\TestCase;

/** PIN + digital signature on a subject teacher's Character Rating sheet, plus its print / Excel export. */
class CharacterRatingSigningTest extends TestCase
{
    use BuildsClassRecordWorld;
    use ReadiesSigner;
    use RefreshDatabase;

    private User $teacher;
    private ClassRecord $record;
    private ClassRecordQuarter $quarter;
    private array $students = [];
    private string $pin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->teacher = User::factory()->create();
        $this->pin = $this->readyToSign($this->teacher);
        $this->record = $this->makeRecord($this->teacher);
        $this->quarter = $this->makeQuarter($this->record, 1);
        foreach ([['ALPHA', 'Al'], ['BRAVO', 'Bo']] as $i => [$f, $g]) {
            $this->students[] = ClassRecordStudent::create([
                'class_record_quarter_id' => $this->quarter->id, 'family_name' => $f, 'given_name' => $g,
                'sex' => 'M', 'sequence_number' => $i + 1, 'is_active' => true,
            ]);
        }
    }

    private function url(string $name): string
    {
        return route("class-records.character-rating.{$name}", [$this->record->id, 1]);
    }

    private function rateAll(string $rating = 'VG'): void
    {
        $this->actingAs($this->teacher)->postJson($this->url('fill'), ['rating' => $rating, 'only_blank' => true])->assertOk();
    }

    private function sigs()
    {
        return DigitalSignature::where('signable_type', Submission::class)->get();
    }

    public function test_marking_complete_signs_the_sheet_with_the_pin(): void
    {
        $this->rateAll();
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => $this->pin])
            ->assertOk()->assertJsonPath('status', 'complete');

        $this->assertCount(1, $this->sigs());
        $sig = $this->sigs()->first();
        $this->assertSame($this->teacher->id, $sig->signer_id);
        $this->assertSame(1, $sig->metadata['cycle']);
        $this->assertNotNull($this->actingAs($this->teacher)->getJson($this->url('index'))->json('signing.signed_at'));
    }

    public function test_wrong_or_missing_pin_changes_nothing(): void
    {
        $this->rateAll();
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => '000000'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->actingAs($this->teacher)->postJson($this->url('complete'))->assertStatus(422);

        $this->assertCount(0, $this->sigs());
        $this->assertNotSame('complete', Submission::where('rater_id', $this->teacher->id)->value('status'));
    }

    public function test_a_teacher_without_a_signature_image_cannot_sign(): void
    {
        $this->rateAll();
        $this->teacher->forceFill(['electronic_signature' => null])->save();

        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => $this->pin])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertCount(0, $this->sigs());
    }

    public function test_incomplete_sheet_is_still_refused_even_with_a_valid_pin(): void
    {
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => $this->pin])->assertStatus(422);
        $this->assertCount(0, $this->sigs());
    }

    public function test_reopening_voids_the_signature_and_resigning_starts_a_new_round(): void
    {
        $this->rateAll();
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => $this->pin])->assertOk();
        $this->actingAs($this->teacher)->postJson($this->url('reopen'))->assertOk();

        $sub = Submission::where('rater_id', $this->teacher->id)->first();
        $this->assertSame(2, (int) $sub->signature_cycle);
        $this->assertNull(app(\App\Services\ClassRecord\CharacterSheetSigningService::class)->current($sub));

        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => $this->pin])->assertOk();
        $this->assertCount(2, $this->sigs());
        $this->assertSame(2, $this->sigs()->max(fn ($s) => $s->metadata['cycle']));
    }

    public function test_editing_a_signed_sheet_voids_the_signature(): void
    {
        $this->rateAll();
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => $this->pin])->assertOk();
        $this->actingAs($this->teacher)->postJson($this->url('store'), ['class_record_student_id' => $this->students[0]->id, 'ratings' => ['A' => 'NI']])->assertOk();

        $sub = Submission::where('rater_id', $this->teacher->id)->first();
        $this->assertSame('draft', $sub->status);
        $this->assertNull(app(\App\Services\ClassRecord\CharacterSheetSigningService::class)->current($sub));
    }

    public function test_draft_and_signed_sheets_both_print_and_export(): void
    {
        $this->rateAll();

        // draft
        $pdf = $this->actingAs($this->teacher)->get($this->url('pdf'))->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());
        $xlsx = $this->actingAs($this->teacher)->get($this->url('export'))->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());
        $data = app(CharacterRatingPdfService::class)->data($this->record, $this->quarter, $this->teacher->id);
        $this->assertNull($data['signed']);
        $this->assertCount(2, $data['rows']);

        // signed
        $this->actingAs($this->teacher)->postJson($this->url('complete'), ['pin' => $this->pin])->assertOk();
        $this->assertStringStartsWith('%PDF', $this->actingAs($this->teacher)->get($this->url('pdf'))->streamedContent());
        $data = app(CharacterRatingPdfService::class)->data($this->record, $this->quarter, $this->teacher->id);
        $this->assertNotNull($data['signed']);
        $this->assertNotNull($data['signed']['image']);
    }

    public function test_only_a_teacher_on_the_record_prints_the_sheet(): void
    {
        $this->rateAll();
        $this->actingAs(User::factory()->create())->get($this->url('pdf'))->assertForbidden();
        $this->actingAs($this->adminUser())->get($this->url('export'))->assertForbidden();
    }
}
