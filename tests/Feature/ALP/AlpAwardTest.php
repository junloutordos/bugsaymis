<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpAward;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ALP\Concerns\MakesAlpSigners;
use Tests\TestCase;

/** SWR-2026-0085: each club's record of winnings, and the consolidated Awards report. */
class AlpAwardTest extends TestCase
{
    use MakesAlpSigners, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeClub('closed'); // entry stays open after accreditation and year-end
    }

    private function payload(array $override = []): array
    {
        return $override + [
            'title' => 'Regional Chess Meet', 'date_received' => '2026-09-15', 'classification' => 'Competitive Award',
            'placement' => '1st Place', 'level' => 'Regional', 'recipient' => 'Ana Reyes', 'field' => 'Sports and Athletics',
            'awarding_body' => 'DepEd Caraga',
        ];
    }

    private function add(User $user, array $override = [])
    {
        return $this->actingAs($user)->post(route('alp.awards.store', $this->cycle->id), $this->payload($override));
    }

    public function test_the_adviser_records_an_award_and_it_shows_on_the_page_at_once(): void
    {
        $this->add($this->adviser)->assertSessionHasNoErrors();

        $awards = $this->actingAs($this->adviser)->get(route('alp.cycles.show', $this->cycle->id))->viewData('page')['props']['awards'];

        $this->assertSame(['Regional Chess Meet'], collect($awards)->pluck('title')->all());
        $this->assertSame('2026-09-15', collect($awards)->first()['date_received']);
        $this->assertDatabaseHas('alp_activity_logs', ['action' => 'award_created', 'actor_id' => $this->adviser->id]);
    }

    public function test_every_requested_field_is_required_and_dropdowns_are_enforced(): void
    {
        $this->actingAs($this->adviser)->post(route('alp.awards.store', $this->cycle->id), [])
            ->assertSessionHasErrors(['title', 'date_received', 'classification', 'placement', 'level', 'recipient', 'field', 'awarding_body']);
        $this->add($this->adviser, ['level' => 'Galactic', 'placement' => '9th Place'])->assertSessionHasErrors(['level', 'placement']);
        $this->assertSame(0, AlpAward::count());
    }

    public function test_other_must_be_specified_and_the_text_is_dropped_otherwise(): void
    {
        $this->add($this->adviser, ['classification' => 'Other', 'field' => 'Other'])
            ->assertSessionHasErrors(['classification_other', 'field_other']);

        $this->add($this->adviser, ['classification_other' => 'leftover', 'field' => 'Other', 'field_other' => 'Robotics'])->assertSessionHasNoErrors();

        $award = AlpAward::sole();
        $this->assertNull($award->classification_other);
        $this->assertSame('Robotics', $award->field_other);
    }

    public function test_a_viewer_cannot_add_change_or_delete(): void
    {
        $this->add($this->adviser);
        $award = AlpAward::sole();
        $viewer = $this->user(['alp.view', 'alp.audit']);

        $this->add($viewer)->assertForbidden();
        $this->actingAs($viewer)->put(route('alp.awards.update', [$this->cycle->id, $award->id]), $this->payload())->assertForbidden();
        $this->actingAs($viewer)->delete(route('alp.awards.destroy', [$this->cycle->id, $award->id]))->assertForbidden();
    }

    public function test_the_adviser_edits_and_deletes_an_entry(): void
    {
        $this->add($this->adviser);
        $award = AlpAward::sole();

        $this->actingAs($this->adviser)->put(route('alp.awards.update', [$this->cycle->id, $award->id]), $this->payload(['placement' => 'Champion']))->assertSessionHasNoErrors();
        $this->assertSame('Champion', $award->fresh()->placement);

        $this->actingAs($this->adviser)->delete(route('alp.awards.destroy', [$this->cycle->id, $award->id]))->assertSessionHasNoErrors();
        $this->assertSame(0, AlpAward::count());
    }

    public function test_an_award_cannot_be_reached_through_another_club(): void
    {
        $this->add($this->adviser);
        $program = AlpProgram::create(['code' => 'ALP-DEBATE', 'name' => 'Debate Society', 'status' => 'active']);
        $other = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => 'draft', 'adviser_id' => $this->adviser->id]);

        $this->actingAs($this->adviser)->delete(route('alp.awards.destroy', [$other->id, AlpAward::sole()->id]))->assertNotFound();
    }

    public function test_the_consolidated_report_lists_one_row_per_award_with_other_spelled_out(): void
    {
        $this->add($this->adviser);
        $this->add($this->adviser, ['title' => 'Robot Cup', 'date_received' => '2026-10-01', 'field' => 'Other', 'field_other' => 'Robotics']);
        $reports = $this->user(['alp.reports']);

        $report = $this->actingAs($reports)->get(route('alp.reports.consolidated.show', 'awards'))->viewData('page')['props']['report'];

        $this->assertSame(['Regional Chess Meet', 'Robot Cup'], array_column($report['rows'], 'title'));
        $this->assertSame('Chess Club', $report['rows'][0]['club']);
        $this->assertSame('Other: Robotics', $report['rows'][1]['field']);
        $this->actingAs($reports)->get(route('alp.reports.consolidated.pdf', 'awards'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($reports)->get(route('alp.reports.consolidated.xlsx', 'awards'))->assertOk();
    }
}
