<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecordCharacterRating as Rating;
use App\Models\ClassRecord\ClassRecordCharacterSubmission as Submission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmDocumentTables;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The adviser can set the Mode of a single trait (A–G) in the Character Rating grid. */
class ScmCharacterTraitOverrideTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private int $a;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1');
        $this->a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->a);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function teacher(string $subject, string $rating): void
    {
        $record = $this->makeScmClassRecord($subject, [$this->a => 90]);
        $qid = ClassRecordQuarter::where('class_record_id', $record->id)->first()->id;
        $teacher = User::find($record->teacher_id);
        $crs = ClassRecordStudent::where('class_record_quarter_id', $qid)->where('student_id', $this->a)->first();
        Rating::create(['class_record_quarter_id' => $qid, 'class_record_student_id' => $crs->id, 'rater_id' => $teacher->id]
            + array_fill_keys(['trait_a', 'trait_b', 'trait_c', 'trait_d', 'trait_e', 'trait_f', 'trait_g'], $rating));
        Submission::updateOrCreate(['class_record_quarter_id' => $qid, 'rater_id' => $teacher->id], ['status' => 'complete']);
    }

    private function setMode(?string $rating = 'NI', array $o = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->adviser)->putJson(route('scm.packets.ratings.trait', $this->packet), array_merge([
            'student_id' => $this->a, 'trait' => 'A', 'rating' => $rating, 'reason' => 'Per the guidance counsellor',
        ], $o));
    }

    private function row(): array
    {
        $doc = app(ScmPacketService::class)->buildLive($this->packet)['documents']['character_rating'];

        return collect($doc['males'])->firstWhere('student_id', $this->a);
    }

    public function test_a_tie_resolves_to_one_mode_value(): void
    {
        $this->teacher('Math 1', 'E');
        $this->teacher('English', 'NI');

        $this->assertSame('E', $this->row()['traits']['A']['mode']);
    }

    public function test_the_advisers_mode_replaces_the_computed_one_and_feeds_the_overall(): void
    {
        $this->teacher('Math 1', 'VG');
        $this->teacher('English', 'VG');
        $this->assertSame(7, $this->row()['summary']['VG']);

        $this->setMode('NI')->assertOk()->assertJson(['ok' => true]);

        $row = $this->row();
        $this->assertSame('NI', $row['traits']['A']['mode']);
        $this->assertSame('VG', $row['traits']['A']['computed_mode']);
        $this->assertSame('VG', $row['traits']['B']['mode'], 'only trait A was set');
        $this->assertSame(6, $row['summary']['VG']);
        $this->assertSame(1, $row['summary']['NI']);
        $this->assertSame('NI', $row['trait_adjustments'][0]['rating']);
        $this->assertSame(['VG', 'VG'], array_slice($row['traits']['A']['ratings'], 0, 2), "the teachers' cells are untouched");
        $this->assertDatabaseHas('audit_logs', ['action' => 'scm.adjustments.character_trait', 'auditable_id' => $this->packet->id]);
    }

    public function test_the_overall_override_still_wins(): void
    {
        $this->teacher('Math 1', 'VG');
        $this->setMode('NI')->assertOk();
        $this->actingAs($this->adviser)->putJson(route('scm.packets.ratings.overall', $this->packet), [
            'student_id' => $this->a, 'rating' => 'E', 'memo_ref' => 'DO-1', 'reason' => 'memo',
        ])->assertOk();

        $this->assertSame('E', $this->row()['summary']['mode']);
    }

    public function test_a_mode_set_on_an_unrated_trait_counts_as_complete(): void
    {
        $this->assertFalse($this->row()['complete']);

        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $t) {
            $this->setMode('VG', ['trait' => $t])->assertOk();
        }

        $row = $this->row();
        $this->assertTrue($row['complete']);
        $this->assertSame('VG', $row['traits']['C']['mode']);
        $this->assertSame('VG', $row['summary']['mode']);
    }

    public function test_removing_the_change_restores_the_computed_mode(): void
    {
        $this->teacher('Math 1', 'VG');
        $this->setMode('NI')->assertOk();

        $this->setMode(null, ['reason' => null])->assertOk();

        $this->assertSame('VG', $this->row()['traits']['A']['mode']);
        $this->assertSame([], $this->row()['trait_adjustments']);
    }

    public function test_a_reason_is_required_and_the_rating_must_be_valid(): void
    {
        $this->teacher('Math 1', 'VG');

        $this->setMode('NI', ['reason' => ' '])->assertStatus(422);
        $this->setMode('X')->assertStatus(422);
        $this->setMode('NI', ['trait' => 'Z'])->assertStatus(422);
    }

    public function test_only_someone_who_can_override_may_set_it(): void
    {
        $this->teacher('Math 1', 'VG');
        $other = $this->grant(User::factory()->create(), ['scm.packet.view']);

        $this->actingAs($other)->putJson(route('scm.packets.ratings.trait', $this->packet), [
            'student_id' => $this->a, 'trait' => 'A', 'rating' => 'NI', 'reason' => 'x',
        ])->assertForbidden();
    }

    public function test_the_screen_marks_the_adjusted_mode_but_no_sheet_footnotes_the_student_or_reason(): void
    {
        $this->teacher('Math 1', 'VG');
        $this->setMode('NI')->assertOk();

        $vm = app(ScmPacketService::class)->buildLive($this->packet);
        $doc = $vm['documents']['character_rating'];
        $screen = json_encode(ScmDocumentTables::build('character_rating', $doc, $vm['meta']));
        $print = json_encode(ScmDocumentTables::build('character_rating', $doc, $vm['meta'], true));

        $this->assertStringContainsString('NI*', $screen);                                  // the adviser still sees the marker
        $this->assertStringNotContainsString('NI*', $print);                                // the printed sheet and the Excel export do not
        foreach ([$screen, $print] as $json) {
            $this->assertStringNotContainsString('trait A mode', $json);                    // no per-student note ...
            $this->assertStringNotContainsString('Per the guidance counsellor', $json);     // ... and no reason, on any rendering
            $this->assertStringContainsString('Physical Well-being', $json);                // the A-G legend stays
        }
        $this->assertSame('NI', $vm['adjustments']['character_traits'][0]['rating']);       // the audit record keeps it
        $this->assertSame('VG', $vm['adjustments']['character_traits'][0]['computed']);
    }
}
