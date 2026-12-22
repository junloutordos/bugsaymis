<?php

namespace Tests\Feature\IPCRV2\Rating;

use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RowRatingWorkspaceTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    public function test_the_workspace_holds_only_the_viewers_open_rows(): void
    {
        app(IpcrV2PermissionSeeder::class)->run();
        $this->enableRowRaters();
        $rater = $this->withRole($this->person('Rater', ['email' => 'rater@crc.pshs.edu.ph']), 'Employee');
        $rater->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));
        $record = $this->record($this->person('Ana'));
        $plan = $this->plan('Do it', ['efficiency_applies' => false]);
        $mine = $this->support($record, ['rater_id' => $rater->id, 'rater_reason' => 'ALP Coordinator', 'work_distribution_plan_id' => $plan->id, 'self_quality_rating' => 4, 'mov_link' => 'javascript:alert(1)']);
        $this->support($record, ['rater_id' => $record->user_id]);
        $this->support($this->record($this->person('Ben'), 'Rated & For PMT Review'), ['rater_id' => $rater->id]);
        $this->support($this->record($this->person('Cat'), 'Submitted for Rating', 1), ['rater_id' => $rater->id]);
        \App\Models\Accomplishment::create(['user_id' => $record->user_id, 'ipcr_v2_support_item_id' => $mine->id, 'accomplishment_date' => '2026-03-01', 'description' => 'proof']);

        $this->actingAs($rater->fresh())->get(route('ipcr-v2.rating.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('IPCRV2/Rating/Index')
            ->has('rows', 1)
            ->where('rows.0.id', $mine->id)
            ->where('rows.0.person.name', 'Ana')
            ->where('rows.0.reason', 'ALP Coordinator')
            ->where('rows.0.state', 'open')
            ->where('rows.0.plan_off', ['efficiency'])
            ->has('rows.0.columns', 3)
            ->where('rows.0.columns.0.self', 4)
            ->where('rows.0.mov_link', null)
            ->has('rows.0.evidence', 1)
            ->where('allowNa', true));
    }
}
