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

/** The adviser can change a subject teacher's cell in the Character Rating grid, or fill a blank on their behalf. */
class ScmCharacterCellOverrideTest extends TestCase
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
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit', 'scm.character.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    /** A class record with its own teacher; the teacher rated ALPHA on every trait when $rating is given. @return array{0:int,1:User} */
    private function teacher(string $subject, ?string $rating, bool $complete = true): array
    {
        $record = $this->makeScmClassRecord($subject, [$this->a => 90]);
        $qid = ClassRecordQuarter::where('class_record_id', $record->id)->first()->id;
        $teacher = User::find($record->teacher_id);
        if ($rating !== null) {
            $crs = ClassRecordStudent::where('class_record_quarter_id', $qid)->where('student_id', $this->a)->first();
            Rating::create(['class_record_quarter_id' => $qid, 'class_record_student_id' => $crs->id, 'rater_id' => $teacher->id]
                + array_fill_keys(['trait_a', 'trait_b', 'trait_c', 'trait_d', 'trait_e', 'trait_f', 'trait_g'], $rating));
            Submission::updateOrCreate(['class_record_quarter_id' => $qid, 'rater_id' => $teacher->id], ['status' => $complete ? 'complete' : 'draft']);
        }

        return ["{$qid}:{$teacher->id}", $teacher];
    }

    private function setCell(string $slot, ?string $rating = 'NI', array $o = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->adviser)->putJson(route('scm.packets.ratings.cell', $this->packet), array_merge([
            'student_id' => $this->a, 'trait' => 'A', 'slot' => $slot, 'rating' => $rating, 'reason' => 'Verified against the anecdotal record',
        ], $o));
    }

    private function row(): array
    {
        $doc = app(ScmPacketService::class)->buildLive($this->packet)['documents']['character_rating'];

        return collect($doc['males'])->firstWhere('student_id', $this->a);
    }

    public function test_changing_a_teacher_cell_moves_the_mode_and_leaves_the_teachers_rating_alone(): void
    {
        [$s1] = $this->teacher('Math 1', 'VG');
        [$s2] = $this->teacher('English', 'VG');
        [$s3] = $this->teacher('Filipino', 'E');
        $this->assertSame('VG', $this->row()['traits']['A']['mode']);

        $this->setCell($s1, 'E')->assertOk()->assertJson(['ok' => true]);
        $this->setCell($s2, 'E')->assertOk();

        $row = $this->row();
        $this->assertSame('E', $row['traits']['A']['mode']);
        $this->assertSame('VG', $row['traits']['B']['mode'], 'only trait A was adjusted');
        $this->assertSame(['E', 'E', 'E'], array_slice($row['traits']['A']['ratings'], 0, 3));
        $this->assertSame('VG', $row['traits']['A']['cells'][0]['teacher']);
        $this->assertSame(2, count($row['cell_adjustments']));
        $this->assertSame(['VG', 'VG', 'E'], Rating::orderBy('id')->pluck('trait_a')->all(), "the teachers' own sheets are untouched");
        $this->assertDatabaseHas('audit_logs', ['action' => 'scm.adjustments.character_cell', 'auditable_id' => $this->packet->id]);
    }

    public function test_the_overall_and_counts_follow_the_adjusted_trait_modes(): void
    {
        [$s1] = $this->teacher('Math 1', 'VG');
        $this->assertSame(7, $this->row()['summary']['VG']);

        $this->setCell($s1, 'NI')->assertOk();   // trait A has one rater: its mode becomes NI

        $summary = $this->row()['summary'];
        $this->assertSame(6, $summary['VG']);
        $this->assertSame(1, $summary['NI']);
        $this->assertSame('VG', $summary['mode']);
    }

    public function test_filling_blanks_on_behalf_of_teachers_who_have_not_rated_counts_as_raters(): void
    {
        $slots = [];
        foreach (['Math 1', 'English', 'Filipino'] as $subject) {
            [$slots[]] = $this->teacher($subject, 'VG');
        }
        [$draft] = $this->teacher('Science', 'NI', complete: false);   // sheet not completed: no cell consolidated
        [$none] = $this->teacher('MAPEH', null);                        // never started
        $this->assertFalse($this->row()['complete']);
        $this->assertSame(3, $this->row()['raters']);

        $this->setCell($draft, 'VG')->assertOk();
        $this->setCell($none, 'VG')->assertOk();
        foreach (['B', 'C', 'D', 'E', 'F', 'G'] as $t) {
            $this->setCell($draft, 'VG', ['trait' => $t])->assertOk();
            $this->setCell($none, 'VG', ['trait' => $t])->assertOk();
        }

        $row = $this->row();
        $this->assertSame(5, $row['raters']);
        $this->assertTrue($row['complete'], 'five raters per trait, two of them filled by the adviser');
        $filled = collect($row['traits']['A']['cells'])->firstWhere('slot', $draft);
        $this->assertNull($filled['teacher'], 'a filled cell has no teacher rating');
        $this->assertSame('VG', $filled['override']['rating']);
        $this->assertStringContainsString('Science', $filled['by']);
    }

    public function test_removing_the_change_restores_the_teachers_rating(): void
    {
        [$s1] = $this->teacher('Math 1', 'VG');
        $this->setCell($s1, 'NI')->assertOk();
        $this->assertSame('NI', $this->row()['traits']['A']['mode']);

        $this->setCell($s1, null, ['reason' => null])->assertOk();

        $this->assertSame('VG', $this->row()['traits']['A']['mode']);
        $this->assertSame([], $this->row()['cell_adjustments']);
    }

    public function test_it_validates_reason_slot_and_that_a_teacher_rated_the_trait(): void
    {
        [$s1] = $this->teacher('Math 1', 'VG');
        [$unrated] = $this->teacher('English', null);

        $this->setCell($s1, 'E', ['reason' => ' '])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->setCell('999:999', 'E')->assertStatus(422)->assertJsonValidationErrors('slot');
        $this->setCell($s1, 'XX')->assertStatus(422);
        $this->setCell($s1, 'E', ['trait' => 'Z'])->assertStatus(422)->assertJsonValidationErrors('trait');

        // a trait no teacher has rated is edited in the manual grid, not through teacher cells
        \App\Models\ClassRecord\ClassRecordCharacterRating::query()->delete();
        $this->setCell($unrated, 'E')->assertStatus(422)->assertJsonValidationErrors('trait');
    }

    public function test_only_the_adviser_or_a_section_owner_can_adjust_and_never_a_frozen_packet(): void
    {
        [$s1] = $this->teacher('Math 1', 'VG');
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->actingAs($other)->putJson(route('scm.packets.ratings.cell', $this->packet), [
            'student_id' => $this->a, 'trait' => 'A', 'slot' => $s1, 'rating' => 'E', 'reason' => 'x',
        ])->assertForbidden();

        $this->setCell($s1, 'E')->assertOk();
        app(ScmPacketService::class)->submit($this->packet, $this->adviser->id);
        $this->setCell($s1, 'NI')->assertStatus(422);
        $this->assertSame('E', $this->packet->fresh()->snapshot['documents']['character_rating']['males'][0]['traits']['A']['mode']);
    }

    public function test_the_screen_marks_the_cell_but_no_sheet_footnotes_the_student_or_reason(): void
    {
        [$s1] = $this->teacher('Math 1', 'VG');
        $this->setCell($s1, 'NI')->assertOk();

        $vm = app(ScmPacketService::class)->buildLive($this->packet);
        $doc = $vm['documents']['character_rating'];
        $screen = json_encode(ScmDocumentTables::build('character_rating', $doc, $vm['meta']));
        $print = json_encode(ScmDocumentTables::build('character_rating', $doc, $vm['meta'], true));

        $this->assertStringContainsString('NI*', $screen);                                  // the adviser still sees the marker
        $this->assertStringNotContainsString('NI*', $print);                                // the printed sheet and the Excel export do not
        foreach ([$screen, $print] as $json) {
            $this->assertStringNotContainsString('Verified against the anecdotal record', $json);
            $this->assertStringNotContainsString('the teacher rated VG', $json);
        }
        foreach ([false, true] as $print) {
            $notes = implode(' ', ScmDocumentTables::build('character_rating', $doc, $vm['meta'], $print)[0]['notes']);
            $this->assertStringNotContainsString('ALPHA', $notes);                           // no student name in the notes
        }
        $this->assertSame('NI', $vm['adjustments']['character_cells'][0]['rating']);        // the audit record keeps it
        $this->assertSame('VG', $vm['adjustments']['character_cells'][0]['teacher']);
        $this->assertSame('ALPHA', explode(',', $vm['adjustments']['character_cells'][0]['name'])[0]);
    }

    private function fillBlank(array $o = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->adviser)->postJson(route('scm.packets.ratings.fill', $this->packet), array_merge([
            'rating' => 'VG', 'student_ids' => [$this->a], 'only_blank' => true,
        ], $o));
    }

    /** ERR-2026-0210 (supersedes the ERR-0180 "skip unfinished teachers" rule): their blanks are filled, provisionally. */
    public function test_fill_empty_cells_fills_a_teacher_who_is_still_rating_provisionally_without_touching_their_sheet(): void
    {
        [$s1] = $this->teacher('Math 1', 'E');
        [$draft] = $this->teacher('Science', 'E', complete: false);   // draft sheet with real ratings
        [$none] = $this->teacher('English', null);                     // never started
        $this->setCell($s1, 'NI')->assertOk();

        $this->fillBlank()->assertOk()->assertJson(['ok' => true, 'count' => 14, 'waiting' => 2, 'provisional' => 14]);

        $this->assertSame(15, \App\Models\SCM\ScmCharacterCellOverride::count(), "the adviser's earlier override + 7 traits x 2 unfinished teachers");
        $this->assertSame('NI', \App\Models\SCM\ScmCharacterCellOverride::where('trait', 'A')->where('rater_id', explode(':', $s1)[1])->value('rating'), "the adviser's earlier override is kept");
        $this->assertSame(0, \App\Models\SCM\ScmCharacterCellOverride::where('rater_id', explode(':', $s1)[1])->where('is_provisional', true)->count());
        $this->assertSame(14, \App\Models\SCM\ScmCharacterCellOverride::whereIn('rater_id', [explode(':', $draft)[1], explode(':', $none)[1]])->where('is_provisional', true)->where('rating', 'VG')->count());
        $this->assertSame(['E', 'E'], Rating::orderBy('id')->pluck('trait_a')->all(), "the teachers' own sheets are untouched");
        $this->assertContains('VG', $this->effective('A'), 'the provisional VG counts as a rater until the teacher submits');
    }

    public function test_a_provisional_fill_yields_to_the_teachers_own_rating_once_they_submit(): void
    {
        [$s1] = $this->teacher('Math 1', 'E');
        [$draft, $draftTeacher] = $this->teacher('Science', 'NI', complete: false);
        $this->fillBlank()->assertOk();
        $this->assertSame(['E', 'VG'], $this->effective('A'));

        Submission::where('class_record_quarter_id', (int) explode(':', $draft)[0])->where('rater_id', $draftTeacher->id)->update(['status' => 'complete']);

        $this->assertSame(['E', 'NI'], $this->effective('A'), "the teacher's NI replaces the provisional VG");
        $this->assertSame(1, \App\Models\SCM\ScmCharacterCellOverride::where('rater_id', $draftTeacher->id)->where('trait', 'A')->count(), 'the provisional row is kept but ignored');
    }

    public function test_an_explicit_adviser_override_beats_the_teacher_and_is_never_provisional(): void
    {
        [$s1] = $this->teacher('Math 1', 'E');
        [$draft, $draftTeacher] = $this->teacher('Science', 'NI', complete: false);
        $this->fillBlank()->assertOk();

        $this->setCell($draft, 'E')->assertOk();   // adviser edits the provisional cell on purpose
        Submission::where('class_record_quarter_id', (int) explode(':', $draft)[0])->where('rater_id', $draftTeacher->id)->update(['status' => 'complete']);

        $this->assertFalse((bool) \App\Models\SCM\ScmCharacterCellOverride::where('rater_id', $draftTeacher->id)->where('trait', 'A')->value('is_provisional'));
        $this->assertSame(['E', 'E'], $this->effective('A'), "an explicit override still beats the teacher's NI");
    }

    /** @return list<string> every effective teacher rating of trait $code for ALPHA, in column order */
    private function effective(string $code): array
    {
        $out = app(\App\Services\SCM\ScmCharacterRatingSource::class)->forSection($this->packet->section_id, $this->packet->school_year_id, $this->packet->quarter, [$this->a]);

        return array_values($out['ratings'][$this->a][$code] ?? []);
    }

    public function test_fill_empty_cells_fills_a_completed_teachers_blank_cell_and_keeps_what_is_set(): void
    {
        [$s1] = $this->teacher('Math 1', 'E');
        [$s2] = $this->teacher('English', 'E');
        // Student B joins after both teachers completed: B's cells in both columns are blank.
        $b = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($b);
        foreach ([$s1, $s2] as $slot) {
            ClassRecordStudent::create(['class_record_quarter_id' => (int) explode(':', $slot)[0], 'student_id' => $b, 'family_name' => 'B', 'given_name' => 'Bo', 'sequence_number' => 2, 'is_active' => true]);
        }
        $crsB = ClassRecordStudent::where('class_record_quarter_id', (int) explode(':', $s1)[0])->where('student_id', $b)->first();
        Rating::create(['class_record_quarter_id' => $crsB->class_record_quarter_id, 'class_record_student_id' => $crsB->id, 'rater_id' => (int) explode(':', $s1)[1]]
            + array_fill_keys(['trait_a', 'trait_b', 'trait_c', 'trait_d', 'trait_e', 'trait_f', 'trait_g'], 'E'));   // only Math rated B; English's cell is blank
        $this->setCell($s1, 'NI')->assertOk();   // ALPHA's cell, adviser override

        $this->fillBlank(['student_ids' => [$b]])->assertOk();
        $this->assertSame('VG', \App\Models\SCM\ScmCharacterCellOverride::where('student_id', $b)->where('trait', 'A')->where('rater_id', explode(':', $s2)[1])->value('rating'));
        $this->assertSame('NI', \App\Models\SCM\ScmCharacterCellOverride::where('student_id', $this->a)->where('trait', 'A')->value('rating'));
        $this->assertSame('E', Rating::orderBy('id')->value('trait_a'));
        $this->assertSame(0, \App\Models\SCM\ScmCharacterCellOverride::where('student_id', $b)->where('rater_id', explode(':', $s1)[1])->count(), 'rated cells are not overridden');
        $this->fillBlank(['student_ids' => [$b]])->assertOk()->assertJson(['count' => 0]);
    }

    public function test_fill_empty_cells_skips_teachers_whose_record_does_not_include_the_student(): void
    {
        [$s1] = $this->teacher('Math 1', 'E');
        // a second class record (e.g. another level's pooled subject) that this student is not on
        [$other, $otherTeacher] = $this->teacher('English', 'E');
        $c = $this->makeScmStudent('CHARLIE', 'Ch', 'M');
        $this->enrollScm($c);
        $crq = (int) explode(':', $s1)[0];
        $crs = ClassRecordStudent::create(['class_record_quarter_id' => $crq, 'student_id' => $c, 'family_name' => 'C', 'given_name' => 'Ch', 'sequence_number' => 3, 'is_active' => true]);
        Rating::create(['class_record_quarter_id' => $crq, 'class_record_student_id' => $crs->id, 'rater_id' => (int) explode(':', $s1)[1]]
            + array_fill_keys(['trait_a', 'trait_b', 'trait_c', 'trait_d', 'trait_e', 'trait_f', 'trait_g'], 'E'));

        $this->fillBlank(['student_ids' => [$c]])->assertOk()->assertJson(['count' => 0]);
        $this->assertSame(0, \App\Models\SCM\ScmCharacterCellOverride::where('student_id', $c)->count(), 'CHARLIE is not in the English record, so no VG is written under that teacher');
    }

    /** ERR-2026-0207: the dialog offered every board column, so a column that does not apply to the scholar came back 422 "slot". */
    public function test_each_scholar_row_lists_only_the_teacher_columns_that_apply_to_them(): void
    {
        [$s1] = $this->teacher('Math 1', 'E');
        [$s2] = $this->teacher('English', 'E');   // ALPHA is on both records
        $c = $this->makeScmStudent('CHARLIE', 'Ch', 'M');
        $this->enrollScm($c);
        $crq = (int) explode(':', $s1)[0];
        ClassRecordStudent::create(['class_record_quarter_id' => $crq, 'student_id' => $c, 'family_name' => 'C', 'given_name' => 'Ch', 'sequence_number' => 3, 'is_active' => true]);   // CHARLIE only on Math

        $rows = collect(app(ScmPacketService::class)->buildLive($this->packet)['documents']['character_rating']['males'])->keyBy('student_id');

        $this->assertEqualsCanonicalizing([$s1, $s2], $rows[$this->a]['slots']);
        $this->assertSame([$s1], array_values($rows[$c]['slots']));
        $this->setCell($s2, 'VG', ['student_id' => $c])->assertStatus(422)->assertJsonValidationErrors('slot');   // the server rule stays
    }

    public function test_fill_empty_cells_with_an_empty_student_list_is_not_an_error(): void
    {
        $this->fillBlank(['student_ids' => []])->assertOk()->assertJson(['count' => 0]);
    }
}
