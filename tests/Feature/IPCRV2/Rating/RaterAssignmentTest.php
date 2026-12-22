<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\EmployeeFunction;
use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\IPCRV2\Rating\DefaultRatingChain;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RaterAssignmentTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;
    use \Tests\Support\AssumesSignerPin;

    private User $director;
    private User $alp;
    private User $adviser;
    private IpcrV2Record $record;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app(IpcrV2PermissionSeeder::class)->run();
        $this->term();
        $this->director = $this->withRole($this->person('Director'), 'OCD');
        $coordinator = $this->designation('COORD-ALP', 'Coordinatorship');
        $debate = $this->designation('ALP-DEBATE', 'ALA Advisory');
        app(DefaultRatingChain::class)->apply();
        $this->alp = $this->person('AlpCoordinator');
        $this->holds($this->alp, $coordinator);
        $this->adviser = $this->withRole($this->person('Adviser', ['email' => 'adviser@crc.pshs.edu.ph']), 'Employee');
        $this->adviser->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::whereIn('name', ['ipcr.v2.view', 'ipcr.v2.submit', 'ipcr.v2.update'])->pluck('id'));
        $load = $this->holds($this->adviser, $debate);

        $this->record = $this->record($this->adviser->fresh(), 'Targets Approved', 1);
        $club = $this->function($this->adviser, "load_assignment:{$load->id}", 'Debate Club');
        $committee = $this->committee('Sports');
        $seat = $this->seat($this->adviser, $committee, 'chairperson');
        $chair = $this->function($this->adviser, "committee_assignment:{$seat->id}", 'Sports');
        $this->core($this->record, ['employee_function_id' => $club->id, 'self_quality_rating' => 4, 'self_efficiency_rating' => 4, 'self_timeliness_rating' => 4, 'self_row_average' => 4]);
        $this->support($this->record, ['employee_function_id' => $chair->id, 'self_quality_rating' => 4, 'self_efficiency_rating' => 4, 'self_timeliness_rating' => 4, 'self_row_average' => 4]);
    }

    private function function(User $user, string $key, string $label): EmployeeFunction
    {
        return EmployeeFunction::create([
            'user_id' => $user->id, 'academic_term_id' => $this->term()->id, 'function_type' => 'support', 'source_type' => EmployeeFunction::SOURCE_LOAD_ASSIGNMENT,
            'sync_source_key' => $key, 'label' => $label, 'weight_mode' => 'auto', 'created_by' => $user->id,
        ]);
    }

    private function submit()
    {
        return $this->actingAs($this->adviser->fresh())->post(route('employee-ipcr-v2.submitRating', $this->record->id));
    }

    public function test_submitting_fixes_each_rows_rater_from_the_chain(): void
    {
        $this->enableRowRaters();

        $this->submit()->assertSessionHasNoErrors();

        $this->assertSame(2, $this->record->fresh()->rating_rules_version);
        $this->assertSame($this->alp->id, $this->record->coreItems()->first()->rater_id);
        $this->assertSame($this->director->id, $this->record->supportItems()->first()->rater_id);
        $this->assertNotEmpty($this->record->coreItems()->first()->rater_reason);
    }

    public function test_with_the_switch_off_nothing_changes(): void
    {
        $this->submit()->assertSessionHasNoErrors();

        $this->assertSame(1, $this->record->fresh()->rating_rules_version);
        $this->assertNull($this->record->coreItems()->first()->rater_id);
    }

    public function test_a_later_rule_change_does_not_move_a_fixed_rater(): void
    {
        $this->enableRowRaters();
        $this->submit();
        IpcrRaterRule::query()->update(['rater_type' => 'campus_director', 'rater_ref' => null]);
        $this->record->fresh()->update(['status' => 'Targets Approved']);

        $this->submit()->assertSessionHasNoErrors();

        $this->assertSame($this->alp->id, $this->record->coreItems()->first()->rater_id);
    }

    public function test_columns_the_work_plan_switches_off_do_not_need_a_self_rating_and_are_frozen(): void
    {
        $this->enableRowRaters();
        $plan = $this->plan('Do it', ['timeliness_applies' => false]);
        $this->record->coreItems()->first()->update(['work_distribution_plan_id' => $plan->id, 'self_timeliness_rating' => null, 'self_row_average' => null]);

        $this->submit()->assertSessionHasNoErrors();

        $this->assertSame(['timeliness'], $this->record->coreItems()->first()->plan_na_columns);
    }

    public function test_after_submission_the_employee_can_no_longer_change_their_entries(): void
    {
        $this->enableRowRaters();
        $this->submit();
        $item = $this->record->coreItems()->first();

        $this->actingAs($this->adviser->fresh())
            ->put(route('employee-ipcr-v2.updateCoreItem', [$this->record->id, $item->id]), ['actual_accomplishment' => 'changed', 'self_quality_rating' => 5])
            ->assertForbidden();

        $this->assertNull($item->fresh()->actual_accomplishment);
    }

    public function test_after_submission_no_rows_can_be_synced_in(): void
    {
        $this->adviser->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.create')->pluck('id'));
        $this->enableRowRaters();
        $this->submit();

        $this->actingAs($this->adviser->fresh())->post(route('employee-ipcr-v2.syncFunctions', $this->record->id))->assertForbidden();
    }

    public function test_after_submission_diary_entries_cannot_be_pulled_in(): void
    {
        $this->adviser->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));
        $this->enableRowRaters();
        $this->submit();
        $item = $this->record->coreItems()->first();
        $entry = \App\Models\Accomplishment::create(['user_id' => $this->adviser->id, 'accomplishment_date' => now()->toDateString(), 'description' => 'late entry']);

        $this->actingAs($this->adviser->fresh())
            ->post(route('my-accomplishments.pull-into-ipcr'), ['item_type' => 'core', 'item_id' => $item->id, 'accomplishment_ids' => [$entry->id]])
            ->assertForbidden();

        $this->assertNull($item->fresh()->actual_accomplishment);
    }

    public function test_after_submission_linked_diary_entries_cannot_be_added_or_removed(): void
    {
        $this->adviser->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));
        $this->enableRowRaters();
        $item = $this->record->coreItems()->first();
        $entry = \App\Models\Accomplishment::create(['user_id' => $this->adviser->id, 'accomplishment_date' => now()->toDateString(), 'description' => 'evidence', 'ipcr_v2_core_item_id' => $item->id]);
        $this->submit();

        $this->actingAs($this->adviser->fresh())->delete(route('my-accomplishments.destroy', $entry->id))->assertForbidden();
        $this->actingAs($this->adviser->fresh())
            ->post(route('my-accomplishments.store'), ['accomplishment_date' => now()->toDateString(), 'description' => 'late', 'ipcr_v2_core_item_id' => $item->id])
            ->assertForbidden();

        $this->assertSame(1, \App\Models\Accomplishment::where('ipcr_v2_core_item_id', $item->id)->count());
    }

    public function test_a_row_the_employee_changes_after_it_was_returned_has_to_be_rated_again(): void
    {
        $this->enableRowRaters();
        $this->submit();
        $changed = $this->record->coreItems()->first();
        $untouched = $this->record->supportItems()->first();
        $scores = ['quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5, 'rated_by_id' => $this->alp->id, 'rated_at' => now()];
        $changed->update($scores);
        $untouched->update($scores);
        $this->record->fresh()->update(['status' => 'Targets Approved']);

        $this->actingAs($this->adviser->fresh())
            ->put(route('employee-ipcr-v2.updateCoreItem', [$this->record->id, $changed->id]), ['actual_accomplishment' => 'revised'])
            ->assertSessionHasNoErrors();

        $this->assertNull($changed->fresh()->row_average);
        $this->assertNull($changed->fresh()->rated_at);
        $this->assertSame($this->alp->id, $changed->fresh()->rater_id);
        $this->assertSame(5.0, (float) $untouched->fresh()->row_average);
    }

    public function test_a_refused_submission_changes_nothing(): void
    {
        $this->enableRowRaters();
        $item = $this->record->coreItems()->first();
        $item->update(['self_row_average' => 2]);
        $this->record->supportItems()->first()->update(['self_quality_rating' => null]);

        $this->submit()->assertSessionHasErrors('self_rating');

        $this->assertSame(2.0, (float) $item->fresh()->self_row_average);
    }

    public function test_without_row_raters_the_employee_can_still_edit_after_submission(): void
    {
        $this->submit();
        $item = $this->record->coreItems()->first();

        $this->actingAs($this->adviser->fresh())
            ->put(route('employee-ipcr-v2.updateCoreItem', [$this->record->id, $item->id]), ['actual_accomplishment' => 'changed'])
            ->assertSessionHasNoErrors();

        $this->assertSame('changed', $item->fresh()->actual_accomplishment);
    }
}
