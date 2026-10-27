<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecordCharacterRating as Rating;
use App\Models\ClassRecord\ClassRecordCharacterSubmission as Submission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\User;
use App\Services\SCM\ScmCompleteness;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** SWR-2026-0006 — teacher ratings from class records are consolidated into the SCM packet automatically. */
class ScmCharacterRatingSourceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $a;
    private int $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->b = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($this->a);
        $this->enrollScm($this->b);
    }

    /** Create a class record for the section with a fresh teacher; returns [record, quarterId, teacher]. */
    private function recordWithTeacher(string $subject): array
    {
        $record = $this->makeScmClassRecord($subject, [$this->a => 90, $this->b => 85]);
        $quarter = ClassRecordQuarter::where('class_record_id', $record->id)->first();
        $teacher = User::find($record->teacher_id);

        return [$record, $quarter->id, $teacher];
    }

    private function rate(int $quarterId, User $teacher, int $studentId, string $rating, bool $complete = true): void
    {
        $crs = ClassRecordStudent::where('class_record_quarter_id', $quarterId)->where('student_id', $studentId)->first();
        Rating::create(['class_record_quarter_id' => $quarterId, 'class_record_student_id' => $crs->id, 'rater_id' => $teacher->id]
            + array_fill_keys(['trait_a', 'trait_b', 'trait_c', 'trait_d', 'trait_e', 'trait_f', 'trait_g'], $rating));
        Submission::updateOrCreate(
            ['class_record_quarter_id' => $quarterId, 'rater_id' => $teacher->id],
            ['status' => $complete ? 'complete' : 'draft'],
        );
    }

    private function packet(): \App\Models\SCM\ScmPacket
    {
        return \App\Models\SCM\ScmPacket::first() ?? $this->makeScmPacket();
    }

    private function doc(): array
    {
        return app(ScmPacketService::class)->buildLive($this->packet())['documents']['character_rating'];
    }

    public function test_teacher_ratings_become_the_mode_and_need_five_raters_to_be_complete(): void
    {
        $ratings = ['E', 'E', 'VG', 'NI', 'E'];
        foreach ($ratings as $i => $r) {
            [, $qid, $t] = $this->recordWithTeacher("Subject {$i}");
            $this->rate($qid, $t, $this->a, $r);
        }

        $row = collect($this->doc()['males'])->firstWhere('student_id', $this->a);

        $this->assertSame('teachers', $row['source']);
        $this->assertSame(5, $row['raters']);
        $this->assertSame('E', $row['traits']['A']['mode']);
        $this->assertSame(['E' => 3, 'VG' => 1, 'NI' => 1], array_intersect_key($row['traits']['A'], array_flip(['E', 'VG', 'NI'])));
        $this->assertTrue($row['complete']);
        $this->assertStringContainsString('Subject 0', $row['traits']['A']['by'][0]);
        // BRAVO has no teacher ratings and no manual cells
        $this->assertFalse(collect($this->doc()['males'])->firstWhere('student_id', $this->b)['complete']);
    }

    public function test_mode_counts_every_teacher_including_those_beyond_the_seven_shown(): void
    {
        // The first 7 columns alone are VG-heavy (4 VG, 3 E); the 8th and 9th teachers tip the whole to E.
        foreach (['VG', 'VG', 'VG', 'VG', 'E', 'E', 'E', 'E', 'E'] as $i => $r) {
            [, $qid, $t] = $this->recordWithTeacher("Subject {$i}");
            $this->rate($qid, $t, $this->a, $r);
        }

        $trait = collect($this->doc()['males'])->firstWhere('student_id', $this->a)['traits']['A'];

        $this->assertSame('E', $trait['mode']);
        $this->assertSame(9, $trait['raters']);
        $this->assertSame(2, $trait['extra']);
        $this->assertCount(7, $trait['ratings']);
        $this->assertSame(['E' => 5, 'VG' => 4, 'NI' => 0], array_intersect_key($trait, array_flip(['E', 'VG', 'NI'])));
    }

    public function test_fewer_than_five_raters_is_incomplete_and_listed(): void
    {
        foreach (['Math 1', 'Science'] as $s) {
            [, $qid, $t] = $this->recordWithTeacher($s);
            $this->rate($qid, $t, $this->a, 'VG');
        }
        $packet = $this->packet();
        $vm = app(ScmPacketService::class)->buildLive($packet);

        $row = collect($vm['documents']['character_rating']['males'])->firstWhere('student_id', $this->a);
        $this->assertFalse($row['complete']);
        $this->assertSame(2, $row['raters']);
        $items = ScmCompleteness::for($vm)['items'];
        $this->assertContains('Character rating — '.$row['name'].' (2 of 5 teachers)', $items);
    }

    public function test_only_completed_sheets_are_consolidated_and_the_board_lists_the_rest(): void
    {
        [, $q1, $done] = $this->recordWithTeacher('Math 1');
        [, $q2, $draft] = $this->recordWithTeacher('English');
        $this->recordWithTeacher('Filipino');          // never started
        $this->rate($q1, $done, $this->a, 'E');
        $this->rate($q2, $draft, $this->a, 'NI', complete: false);

        $doc = $this->doc();
        $row = collect($doc['males'])->firstWhere('student_id', $this->a);

        $this->assertSame(1, $row['raters']);                       // the draft sheet is not counted
        $this->assertSame('E', $row['traits']['A']['mode']);
        $status = collect($doc['board'])->pluck('status', 'subject')->all();
        $this->assertSame(['Math 1' => 'complete', 'English' => 'in_progress', 'Filipino' => 'not_started'], $status);
    }

    public function test_same_teacher_on_two_records_counts_per_record(): void
    {
        $teacher = User::factory()->create();
        foreach (['Math 1', 'Math 2'] as $s) {
            [$record, $qid] = $this->recordWithTeacher($s);
            $record->update(['teacher_id' => $teacher->id]);
            $this->rate($qid, $teacher, $this->a, 'E');
        }

        $row = collect($this->doc()['males'])->firstWhere('student_id', $this->a);
        $this->assertSame(2, $row['raters']);
        $this->assertSame(2, $row['traits']['A']['raters']);
    }

    public function test_manual_cells_are_kept_for_traits_no_teacher_rated(): void
    {
        $packet = $this->packet();
        foreach (array_fill(0, 7, 'VG') as $i => $r) {
            \App\Models\SCM\ScmCharacterRating::create(['packet_id' => $packet->id, 'student_id' => $this->b, 'trait' => 'A', 'indicator' => $i + 1, 'rating' => $r]);
        }

        $row = collect(app(ScmPacketService::class)->buildLive($packet)['documents']['character_rating']['males'])->firstWhere('student_id', $this->b);

        $this->assertSame('manual', $row['traits']['A']['source']);
        $this->assertSame('VG', $row['traits']['A']['mode']);
    }

    public function test_more_than_seven_raters_all_count_toward_the_mode_but_print_seven(): void
    {
        for ($i = 0; $i < 9; $i++) {
            [, $qid, $t] = $this->recordWithTeacher("Subject {$i}");
            $this->rate($qid, $t, $this->a, $i < 5 ? 'NI' : 'E');   // 5 NI vs 4 E → NI over all nine
        }
        $row = collect($this->doc()['males'])->firstWhere('student_id', $this->a);

        $this->assertSame('NI', $row['traits']['A']['mode']);
        $this->assertCount(7, $row['traits']['A']['ratings']);
        $this->assertSame(2, $row['traits']['A']['extra']);
    }

    /** Shared PEHM-style record that co-teaches the given standalone records' subjects with their teachers. */
    private function sharedCovering(\App\Models\ClassRecord\ClassRecord ...$standalones): array
    {
        [$shared, $qid, $lead] = $this->recordWithTeacher('PEHM 4');
        \App\Models\ClassRecord\ClassRecordTeacher::create(['class_record_id' => $shared->id, 'subject_id' => $shared->subject_id, 'user_id' => $lead->id, 'is_primary' => true]);
        foreach ($standalones as $r) {
            \App\Models\ClassRecord\ClassRecordTeacher::create(['class_record_id' => $shared->id, 'subject_id' => $r->subject_id, 'user_id' => $r->teacher_id, 'is_primary' => false]);
        }

        return [$shared, $qid, $lead];
    }

    private function board(): array
    {
        return app(\App\Services\SCM\ScmCharacterRatingSource::class)
            ->forSection($this->section->id, $this->sy->id, 1, [$this->a, $this->b])['board'];
    }

    public function test_a_standalone_record_the_shared_record_covers_is_not_listed_twice(): void
    {
        [$health] = $this->recordWithTeacher('Health 4');
        [$music] = $this->recordWithTeacher('Music 4');
        [$shared] = $this->sharedCovering($health, $music);

        $this->assertSame([$shared->id], array_values(array_unique(array_column($this->board(), 'record_id'))));
    }

    public function test_a_standalone_record_for_an_uncovered_subject_stays_on_the_board(): void
    {
        [$health] = $this->recordWithTeacher('Health 4');
        [$math] = $this->recordWithTeacher('Mathematics 4');
        [$shared] = $this->sharedCovering($health);

        $ids = array_unique(array_column($this->board(), 'record_id'));
        sort($ids);
        $expected = [$shared->id, $math->id];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    public function test_a_standalone_record_with_a_different_teacher_than_the_shared_one_stays(): void
    {
        [$health] = $this->recordWithTeacher('Health 4');
        [$shared] = $this->sharedCovering($health);
        \App\Models\ClassRecord\ClassRecordTeacher::where('class_record_id', $shared->id)->where('subject_id', $health->subject_id)
            ->update(['user_id' => User::factory()->create()->id]);

        $this->assertContains($health->id, array_column($this->board(), 'record_id'));
    }

    public function test_ratings_from_the_shared_record_still_consolidate(): void
    {
        [$health] = $this->recordWithTeacher('Health 4');
        [$shared, $qid, $lead] = $this->sharedCovering($health);
        $this->rate($qid, $lead, $this->a, 'E');

        $by = app(\App\Services\SCM\ScmCharacterRatingSource::class)
            ->forSection($this->section->id, $this->sy->id, 1, [$this->a, $this->b]);

        $this->assertSame(1, $by['raters'][$this->a]);
        $this->assertSame(['E'], $by['ratings'][$this->a]['A']);
    }
}
