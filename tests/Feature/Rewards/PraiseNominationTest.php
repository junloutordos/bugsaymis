<?php

namespace Tests\Feature\Rewards;

use App\Models\HR\ServiceRecordEntry;
use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseNominationTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission, string $role = 'Faculty'): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $r->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($r->id);

        return $user;
    }

    private function scoredAwardType(): PraiseAwardType
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award', 'min_years_employed' => 2]);
        $type->criteria()->create(['label' => 'Achievement', 'weight' => 60, 'sort_order' => 1]);
        $type->criteria()->create(['label' => 'Impact', 'weight' => 40, 'sort_order' => 2]);

        return $type->fresh(['criteria']);
    }

    public function test_submit_creates_a_nomination_with_qualification_snapshot(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = $this->scoredAwardType();
        $nominee = User::factory()->create();
        ServiceRecordEntry::create([
            'user_id' => $nominee->id, 'service_from' => now()->subYears(3)->toDateString(),
            'position_title' => 'Teacher I', 'credited_as_government_service' => true,
        ]);

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id,
            'nominee_id' => $nominee->id,
            'narrative_fields' => [$type->criteria[0]->id => 'Did great things.', $type->criteria[1]->id => 'Big impact.'],
            'clearance_attested' => true,
            'cash_advance_attested' => true,
        ]);

        $response->assertRedirect();
        $nomination = PraiseNomination::where('nominee_id', $nominee->id)->firstOrFail();
        $this->assertSame(PraiseNomination::STATUS_SUBMITTED, $nomination->status);
        $this->assertSame(3, $nomination->qualification_snapshot['years_employed']);
        $this->assertTrue($nomination->qualification_snapshot['years_employed_ok']);
        $this->assertTrue($nomination->qualification_snapshot['clearance_attested']);
        $this->assertDatabaseHas('recognition_logs', ['nomination_id' => $nomination->id, 'action' => 'submitted']);
    }

    public function test_team_award_accepts_null_nominee_with_team_members(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = PraiseAwardType::create(['code' => 'TEAM', 'name' => 'Best Unit', 'category' => 'team']);
        $criterion = $type->criteria()->create(['label' => 'Contribution', 'weight' => 100, 'sort_order' => 1]);

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id,
            'team_members' => ['Registrar Office'],
            'narrative_fields' => [$criterion->id => 'Great unit.'],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_nominations', ['award_type_id' => $type->id, 'nominee_id' => null]);
    }

    public function test_screening_pass_moves_status_forward(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = $this->scoredAwardType();
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $response = $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), [
            'decision' => 'pass',
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_SCREENED_PASS, $nomination->fresh()->status);
    }

    public function test_screening_fail_is_terminal(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = $this->scoredAwardType();
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), [
            'decision' => 'fail', 'remarks' => 'Missing service record.',
        ]);

        $this->assertSame(PraiseNomination::STATUS_SCREENED_FAIL, $nomination->fresh()->status);
    }

    public function test_screening_pass_on_eligibility_only_award_skips_straight_to_evaluated(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = PraiseAwardType::create([
            'code' => 'LOYALTY-TEST', 'name' => 'Loyalty', 'scoring_mode' => 'eligibility_only',
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), ['decision' => 'pass']);

        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_cannot_screen_a_nomination_twice(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = $this->scoredAwardType();
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);

        $response = $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), ['decision' => 'pass']);

        $response->assertSessionHasErrors('status');
    }

    public function test_my_recognitions_requires_authentication_only_shows_own_nominations(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $type = $this->scoredAwardType();

        PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => $me->id, 'nominee_id' => $me->id, 'narrative_fields' => []]);
        PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => $other->id, 'nominee_id' => $other->id, 'narrative_fields' => []]);

        $response = $this->actingAs($me)->get(route('rewards.my-recognitions'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('nominations', 1));
    }

    public function test_submit_stores_extra_fields_when_provided(): void
    {
        $nominator = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'EXTRA-FIELDS-TEST', 'name' => 'Extra Fields Test']);
        $nominee = User::factory()->create();

        $nomination = app(\App\Services\Rewards\PraiseWorkflowService::class)->submit([
            'award_type_id' => $type->id,
            'nominee_id' => $nominee->id,
            'narrative_fields' => [],
            'extra_fields' => ['h_index' => 4],
        ], $nominator);

        $this->assertSame(4, $nomination->fresh()->extra_fields['h_index']);
    }

    public function test_screening_pass_on_classification_award_computes_tier_and_evaluates(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = PraiseAwardType::create([
            'code' => 'RI-SCREEN-TEST', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => [
                'field' => 'h_index',
                'bands' => [
                    ['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher'],
                    ['min' => 4, 'max' => 9, 'label' => 'Established Researcher'],
                ],
            ],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'extra_fields' => ['h_index' => 6], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), ['decision' => 'pass']);

        $fresh = $nomination->fresh();
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $fresh->status);
        $this->assertSame('Established Researcher', $fresh->qualification_snapshot['classification_tier']);
        $this->assertSame(6, $fresh->qualification_snapshot['classification_value']);
    }
}
