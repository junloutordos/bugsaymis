<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmCharacterOverride;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmDocumentTables;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ERR-2026-0158 — the adviser can set a scholar's OVERALL character rating for the quarter (e.g. per a DO memo). */
class ScmCharacterOverallOverrideTest extends TestCase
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
        $this->addSubjectItem('MATH 1', 'math 1');
        $this->a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->b = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($this->a);
        $this->enrollScm($this->b);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function body(array $o = []): array
    {
        return array_merge(['student_id' => $this->a, 'rating' => 'NI', 'memo_ref' => 'DO Memo No. 2026-014', 'reason' => 'Behavioral case'], $o);
    }

    private function url(): string
    {
        return route('scm.packets.ratings.overall', $this->packet);
    }

    private function rows(): array
    {
        $doc = app(ScmPacketService::class)->buildLive($this->packet)['documents']['character_rating'];

        return collect($doc['males'])->keyBy('student_id')->all();
    }

    public function test_the_override_replaces_the_overall_but_not_the_counts(): void
    {
        // Every manual cell VG → computed overall VG.
        \App\Models\SCM\ScmCharacterRating::insert(collect(range(1, 7))->flatMap(fn ($i) => collect(['A', 'B', 'C', 'D', 'E', 'F', 'G'])->map(fn ($t) => [
            'packet_id' => $this->packet->id, 'student_id' => $this->a, 'trait' => $t, 'indicator' => $i, 'rating' => 'VG', 'created_at' => now(), 'updated_at' => now(),
        ]))->all());
        $this->assertSame('VG', $this->rows()[$this->a]['summary']['mode']);

        $this->actingAs($this->adviser)->putJson($this->url(), $this->body())->assertOk()->assertJson(['ok' => true]);

        $row = $this->rows()[$this->a];
        $this->assertSame('NI', $row['summary']['mode']);
        $this->assertSame(7, $row['summary']['VG']);
        $this->assertSame(0, $row['summary']['NI']);
        $this->assertSame('DO Memo No. 2026-014', $row['override']['memo_ref']);
        $this->assertNull($this->rows()[$this->b]['override']);
        $this->assertNotSame('NI', $this->rows()[$this->b]['summary']['mode']);
    }

    public function test_resetting_removes_the_override(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->body())->assertOk();
        $this->actingAs($this->adviser)->putJson($this->url(), ['student_id' => $this->a, 'rating' => null])->assertOk();

        $this->assertSame(0, ScmCharacterOverride::count());
        $this->assertNull($this->rows()[$this->a]['override']);
    }

    public function test_changing_an_override_updates_it_in_place(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->body())->assertOk();
        $this->actingAs($this->adviser)->putJson($this->url(), $this->body(['rating' => 'VG', 'reason' => 'Memo lifted']))->assertOk();

        $this->assertSame(1, ScmCharacterOverride::count());
        $this->assertSame('VG', ScmCharacterOverride::first()->rating);
    }

    public function test_memo_reason_rating_and_roster_are_validated(): void
    {
        foreach ([['memo_ref' => ''], ['reason' => ''], ['rating' => 'XX'], ['student_id' => 999999]] as $bad) {
            $this->actingAs($this->adviser)->putJson($this->url(), $this->body($bad))->assertStatus(422);
        }
        $this->assertSame(0, ScmCharacterOverride::count());
    }

    public function test_only_the_section_adviser_or_an_ssd_chief_may_override(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));
        $reader = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check']);
        $ssd = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.lock']);

        $this->actingAs($other)->putJson($this->url(), $this->body())->assertForbidden();
        $this->actingAs($reader)->putJson($this->url(), $this->body())->assertForbidden();
        $this->actingAs($ssd)->putJson($this->url(), $this->body())->assertOk();
    }

    public function test_a_frozen_packet_cannot_be_overridden_and_keeps_its_snapshot(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->body())->assertOk();
        app(ScmPacketService::class)->submit($this->packet, $this->adviser->id);

        $this->actingAs($this->adviser)->putJson($this->url(), $this->body(['rating' => 'E']))->assertStatus(422);
        $snapshot = $this->packet->fresh()->snapshot['documents']['character_rating']['males'][0];
        $this->assertSame('NI', $snapshot['summary']['mode']);
    }

    public function test_the_override_is_audited_listed_as_an_adjustment_and_footnoted_in_the_table(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->body())->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'scm.adjustments.character_overall', 'auditable_id' => $this->packet->id]);

        $view = app(ScmPacketService::class)->buildLive($this->packet);
        $this->assertSame('NI', $view['adjustments']['character'][0]['rating']);
        $this->assertSame('ALPHA', explode(',', $view['adjustments']['character'][0]['name'])[0]);

        $tables = ScmDocumentTables::build('character_rating', $view['documents']['character_rating'], $view['meta']);
        $this->assertStringContainsString('NI*', json_encode($tables));
        $this->assertStringContainsString('DO Memo No. 2026-014', json_encode($tables));
    }
}
