<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmCharacterRating;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmCharacterRatingTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private int $a;

    private int $b;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);                          // a packet needs a subject group to build
        $this->a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->b = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($this->a);
        $this->enrollScm($this->b);
        $this->makeScmClassRecord('Math 1', [$this->a => 90, $this->b => 85]);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.character.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function grid(string $rating = 'VG'): array
    {
        return array_fill_keys(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_fill(0, 7, $rating));
    }

    private function putRatings(array $body)
    {
        return $this->actingAs($this->adviser)->putJson(route('scm.packets.ratings.upsert', $this->packet), $body);
    }

    public function test_upsert_stores_up_to_49_cells_and_returns_the_server_summary(): void
    {
        $ratings = $this->grid();
        $ratings['A'] = ['VG', 'VG', 'VG', 'E', 'E', 'VG', 'VG'];

        $res = $this->putRatings(['student_id' => $this->a, 'ratings' => $ratings])->assertOk();

        $this->assertSame(49, ScmCharacterRating::where('student_id', $this->a)->count());
        $this->assertSame(['E' => 2, 'VG' => 5, 'NI' => 0, 'mode' => 'VG'], array_intersect_key($res->json('traits.A'), array_flip(['E', 'VG', 'NI', 'mode'])));
        $this->assertSame('VG', $res->json('summary.mode'));
        $this->assertTrue($res->json('complete'));
    }

    public function test_null_deletes_a_cell_and_untouched_traits_are_kept(): void
    {
        $this->putRatings(['student_id' => $this->a, 'ratings' => $this->grid()])->assertOk();

        $this->putRatings(['student_id' => $this->a, 'ratings' => ['A' => ['VG', null, 'VG', 'VG', 'VG', 'VG', 'VG']]])->assertOk();

        $this->assertSame(48, ScmCharacterRating::where('student_id', $this->a)->count());
        $this->assertSame(0, ScmCharacterRating::where(['student_id' => $this->a, 'trait' => 'A', 'indicator' => 2])->count());
        $this->assertSame(7, ScmCharacterRating::where(['student_id' => $this->a, 'trait' => 'B'])->count());
    }

    public function test_invalid_rating_trait_or_roster_student_is_rejected(): void
    {
        $this->putRatings(['student_id' => $this->a, 'ratings' => ['A' => ['GOOD', null, null, null, null, null, null]]])->assertStatus(422);
        $this->putRatings(['student_id' => $this->a, 'ratings' => ['Z' => array_fill(0, 7, 'VG')]])->assertStatus(422);
        $this->putRatings(['student_id' => $this->makeScmStudent('OTHER', 'Ola', 'M'), 'ratings' => $this->grid()])->assertStatus(422);
        $this->assertSame(0, ScmCharacterRating::count());
    }

    public function test_frozen_packet_and_other_advisers_are_blocked(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.character.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));
        $this->actingAs($other)->putJson(route('scm.packets.ratings.upsert', $this->packet), ['student_id' => $this->a, 'ratings' => $this->grid()])->assertForbidden();

        $this->packet->update(['status' => 'submitted']);
        $this->putRatings(['student_id' => $this->a, 'ratings' => $this->grid()])->assertStatus(422);
        $this->assertSame(0, ScmCharacterRating::count());
    }

    public function test_fill_sets_only_the_requested_students(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.ratings.fill', $this->packet), ['rating' => 'VG', 'student_ids' => [$this->a]])
            ->assertOk()->assertJson(['ok' => true, 'count' => 49]);

        $this->assertSame(49, ScmCharacterRating::where('student_id', $this->a)->count());
        $this->assertSame(0, ScmCharacterRating::where('student_id', $this->b)->count());

        $this->actingAs($this->adviser)->postJson(route('scm.packets.ratings.fill', $this->packet), ['rating' => 'NI', 'student_ids' => [$this->a]])->assertOk();
        $this->assertSame(49, ScmCharacterRating::where('student_id', $this->a)->where('rating', 'NI')->count());    // upsert, no duplicates
    }

    public function test_fill_only_blank_keeps_ratings_that_are_already_set(): void
    {
        $this->putRatings(['student_id' => $this->a, 'ratings' => ['A' => ['E', null, null, null, null, null, null]]])->assertOk();

        $this->actingAs($this->adviser)->postJson(route('scm.packets.ratings.fill', $this->packet), [
            'rating' => 'VG', 'student_ids' => [$this->a], 'only_blank' => true,
        ])->assertOk();

        $this->assertSame('E', ScmCharacterRating::where(['student_id' => $this->a, 'trait' => 'A', 'indicator' => 1])->value('rating'));
        $this->assertSame(49, ScmCharacterRating::where('student_id', $this->a)->count());
        $this->assertSame(48, ScmCharacterRating::where('student_id', $this->a)->where('rating', 'VG')->count());
    }

    public function test_the_ratings_flow_into_the_view_model(): void
    {
        $this->putRatings(['student_id' => $this->a, 'ratings' => $this->grid('E')])->assertOk();

        $vm = app(\App\Services\SCM\ScmPacketService::class)->buildLive($this->packet->fresh());
        $row = collect($vm['documents']['character_rating']['males'])->firstWhere('student_id', $this->a);

        $this->assertSame('E', $row['summary']['mode']);
        $this->assertTrue($row['complete']);
        $this->assertNull(collect($vm['documents']['character_rating']['males'])->firstWhere('student_id', $this->b)['summary']['mode']);
    }
}
