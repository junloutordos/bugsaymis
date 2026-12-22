<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\User;
use App\Services\IPCRV2\Rating\DefaultRatingChain;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class RatingChainControllerTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function actor(string $role): User
    {
        $user = $this->withRole($this->person("{$role} user", ['email' => strtolower(str_replace(' ', '', $role)) . '@crc.pshs.edu.ph']), $role);
        app(IpcrV2PermissionSeeder::class)->run();

        return $user->fresh();
    }

    public function test_hr_can_open_the_chain_and_a_division_chief_cannot(): void
    {
        $this->term();
        app(DefaultRatingChain::class)->apply();

        $this->actingAs($this->actor('HR'))->get(route('ipcr-v2.rating-chain.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('IPCRV2/RatingChain/Index', false)
                ->has('nodes')->has('health')->has('rules')->has('options')->has('legacyRaters'));

        $this->actingAs($this->actor('DivisionChief'))->get(route('ipcr-v2.rating-chain.index'))->assertForbidden();
    }

    public function test_saving_a_rule_twice_for_one_match_updates_it(): void
    {
        $designation = $this->designation('COORD-ALP', 'Coordinatorship');
        $hr = $this->actor('HR');

        $this->actingAs($hr)->post(route('ipcr-v2.rating-chain.rules.save'), ['match_type' => 'designation', 'match_id' => $designation->id, 'rater_type' => 'campus_director'])->assertSessionHasNoErrors();
        $this->actingAs($hr)->post(route('ipcr-v2.rating-chain.rules.save'), ['match_type' => 'designation', 'match_id' => $designation->id, 'rater_type' => 'role', 'rater_ref' => 'HR'])->assertSessionHasNoErrors();

        $saved = IpcrRaterRule::where('match_type', 'designation')->get();
        $this->assertCount(1, $saved);
        $this->assertSame(['role', 'HR'], [$saved[0]->rater_type, $saved[0]->rater_ref]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ipcr.rater_rule.saved']);

        $this->actingAs($hr)->delete(route('ipcr-v2.rating-chain.rules.destroy', $saved[0]->id))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('ipcr_rater_rules', ['id' => $saved[0]->id]);
    }

    public function test_a_rule_with_a_missing_reference_is_rejected(): void
    {
        $hr = $this->actor('HR');
        // The migration already loads the rules that need no designation.
        $before = IpcrRaterRule::orderBy('id')->get()->toArray();

        foreach ([
            ['match_type' => 'teaching', 'rater_type' => 'designation', 'rater_ref' => '999999'],
            ['match_type' => 'teaching', 'rater_type' => 'role', 'rater_ref' => 'No Such Role'],
            ['match_type' => 'teaching', 'rater_type' => 'user', 'rater_ref' => '999999'],
            ['match_type' => 'designation', 'match_id' => 999999, 'rater_type' => 'campus_director'],
        ] as $payload) {
            $this->actingAs($hr)->post(route('ipcr-v2.rating-chain.rules.save'), $payload)->assertSessionHasErrors();
        }

        $this->assertSame($before, IpcrRaterRule::orderBy('id')->get()->toArray());
    }

    public function test_mapping_old_text_makes_rules_only_for_unmapped_plans(): void
    {
        $mapped = $this->plan('Mapped', ['rated_by' => 'Immediate Head']);
        $unmapped = $this->plan('Unmapped', ['rated_by' => 'Immediate Head']);
        $other = $this->plan('Other', ['rated_by' => 'QMR']);
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $mapped->id, 'rater_type' => 'campus_director']);

        $this->actingAs($this->actor('HR'))->post(route('ipcr-v2.rating-chain.map-legacy'), ['rated_by' => 'Immediate Head', 'rater_type' => 'supervisor'])->assertSessionHasNoErrors();

        $this->assertSame('campus_director', IpcrRaterRule::where('match_id', $mapped->id)->value('rater_type'));
        $this->assertSame('supervisor', IpcrRaterRule::where('match_id', $unmapped->id)->value('rater_type'));
        $this->assertNull(IpcrRaterRule::where('match_id', $other->id)->first());
        $this->assertSame('Immediate Head', $unmapped->fresh()->rated_by);
    }

    public function test_old_text_is_suggested_only_when_it_is_clear(): void
    {
        $this->term();
        $this->plan('A', ['rated_by' => 'Immediste Head']);
        $this->plan('B', ['rated_by' => 'QMR']);

        $this->actingAs($this->actor('HR'))->get(route('ipcr-v2.rating-chain.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('IPCRV2/RatingChain/Index', false)
                ->where('legacyRaters', fn ($rows) => collect($rows)->pluck('suggestion.rater_type', 'text')->all() === ['Immediste Head' => 'supervisor', 'QMR' => null]));
    }

    public function test_check_returns_a_rater_and_reason_per_row(): void
    {
        $director = $this->withRole($this->person('Director'), 'OCD');
        $adviser = $this->person('Adviser');
        $this->holds($adviser, $this->designation('SCO-789', 'Student Conduct Officer'));
        app(DefaultRatingChain::class)->apply();

        $this->actingAs($this->actor('HR'))->getJson(route('ipcr-v2.rating-chain.check', $adviser->id))->assertOk()
            ->assertJsonPath('rows.0.label', 'SCO-789')
            ->assertJsonPath('rows.0.rater_name', $director->name)
            ->assertJsonPath('rows.0.reason', 'Student Conduct Officer rule');
    }

    public function test_the_screen_and_check_still_load_with_no_current_academic_term(): void
    {
        $hr = $this->actor('HR');

        $this->actingAs($hr)->get(route('ipcr-v2.rating-chain.index'))->assertOk();
        $this->actingAs($hr)->getJson(route('ipcr-v2.rating-chain.check', $hr->id))->assertOk()->assertJsonPath('rows', []);
    }
}
