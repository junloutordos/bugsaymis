<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionSyncDismissal;
use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\Rating\DefaultRatingChain;
use App\Services\IPCRV2\Rating\RaterResolver;
use App\Services\IPCRV2\Rating\RatingChainOverview;
use App\Services\IPCRV2\Rating\RowSource;
use App\Services\IPCRV2\Rating\RowSourceBuilder;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WorkPlanDeleteAndMinorFixesTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        $this->term();
        $this->director = $this->withRole($this->person('Director'), 'OCD');
    }

    private function admin(): User
    {
        $user = $this->withRole($this->person('Admin', ['email' => 'admin@crc.pshs.edu.ph']), 'Administrator');
        app(IpcrV2PermissionSeeder::class)->run();

        return $user->fresh();
    }

    private function planViewer(): User
    {
        $role = Role::firstOrCreate(['name' => 'Planner']);
        $role->permissions()->syncWithoutDetaching([\App\Models\Permission::firstOrCreate(['name' => 'ipcr.view'], ['module' => 'IPCR'])->id]);
        $user = $this->person('Viewer');
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    // ── Deleting a work plan ────────────────────────────────────────────

    public function test_a_rating_chain_manager_deletes_a_plan_and_its_rater_rule(): void
    {
        $plan = $this->plan('Old');
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $plan->id, 'rater_type' => 'campus_director']);

        $this->actingAs($this->admin())->delete(route('workdistribution.destroy', $plan->id))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('work_distribution_plans', ['id' => $plan->id]);
        $this->assertDatabaseMissing('ipcr_rater_rules', ['match_type' => 'work_plan', 'match_id' => $plan->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ipcr.work_plan.removed']);
    }

    public function test_someone_who_can_only_view_cannot_delete_a_plan(): void
    {
        $plan = $this->plan('Kept');

        $this->actingAs($this->planViewer())->delete(route('workdistribution.destroy', $plan->id))->assertForbidden();

        $this->assertDatabaseHas('work_distribution_plans', ['id' => $plan->id]);
    }

    public function test_a_plan_used_in_an_ipcr_record_is_not_deleted(): void
    {
        $plan = $this->plan('Rated');
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('employee_ipcrs_plan')->insert(['ipcr_id' => 1, 'plan_id' => $plan->id]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->actingAs($this->admin())->delete(route('workdistribution.destroy', $plan->id))->assertSessionHasErrors('delete');

        $this->assertDatabaseHas('work_distribution_plans', ['id' => $plan->id]);
    }

    // ── Minor review items ──────────────────────────────────────────────

    public function test_the_person_check_follows_hand_edited_and_removed_functions(): void
    {
        $member = $this->person('Member');
        $kept = $this->seat($member, $this->committee('Edited'));
        $gone = $this->seat($member, $this->committee('Removed'));
        $generated = $this->plan('Generated');
        $chosen = $this->plan('Chosen by hand');
        $kept->committee->workDistributionPlans()->sync([$generated->id]);
        $function = EmployeeFunction::create([
            'user_id' => $member->id, 'academic_term_id' => $this->term()->id, 'function_type' => 'support', 'source_type' => EmployeeFunction::SOURCE_MANUAL,
            'sync_source_key' => "committee_assignment:{$kept->id}", 'label' => 'My wording', 'weight_mode' => 'auto', 'created_by' => $member->id,
        ]);
        $function->workDistributionPlans()->sync([$chosen->id]);
        EmployeeFunctionSyncDismissal::create(['user_id' => $member->id, 'sync_source_key' => "committee_assignment:{$gone->id}"]);

        $sources = app(RowSourceBuilder::class)->forPerson($member, $this->term());

        $this->assertSame([['My wording', $chosen->id]], $sources->map(fn ($s) => [$s->label, $s->planId])->all());
    }

    public function test_positions_rated_by_the_primary_supervisor_are_not_drawn_under_the_director(): void
    {
        $orphan = $this->designation('NEW-ROLE', 'Coordinatorship');
        $rater = $this->designation('TEAM-LEAD', 'Coordinatorship');
        IpcrRaterRule::create(['match_type' => 'designation', 'match_id' => $orphan->id, 'rater_type' => 'designation', 'rater_ref' => (string) $rater->id]);

        $nodes = collect(app(RatingChainOverview::class)->nodes($this->term()))->keyBy('key');

        $this->assertSame('supervisor', $nodes["designation:{$rater->id}"]['parent_key']);
        $this->assertSame('Primary supervisor', $nodes['supervisor']['title']);
        $this->assertSame('campus_director', $nodes['supervisor']['parent_key']);
        $this->assertFalse($nodes['supervisor']['vacant']);
    }

    public function test_an_inactive_chairperson_does_not_hide_an_active_co_chair(): void
    {
        app(DefaultRatingChain::class)->apply();
        $committee = $this->committee('Sports');
        $this->seat($this->person('Retired', ['status' => 'inactive']), $committee, 'chairperson');
        $this->seat($this->person('CoChair'), $committee, 'co_chair');

        $result = app(RaterResolver::class)->resolve($this->person('Member'), new RowSource(RowSource::COMMITTEE_MEMBER, 'Sports', committeeId: $committee->id), $this->term());

        $this->assertSame('CoChair', $result->rater->name);
    }

    public function test_adding_a_rule_that_already_exists_is_refused(): void
    {
        IpcrRaterRule::create(['match_type' => 'research', 'match_id' => 0, 'rater_type' => 'campus_director']);
        $admin = $this->admin();
        $payload = ['match_type' => 'research', 'rater_type' => 'supervisor'];

        $this->actingAs($admin)->post(route('ipcr-v2.rating-chain.rules.save'), $payload + ['is_new' => true])->assertSessionHasErrors('match_type');
        $this->assertSame('campus_director', IpcrRaterRule::where('match_type', 'research')->value('rater_type'));

        $this->actingAs($admin)->post(route('ipcr-v2.rating-chain.rules.save'), $payload)->assertSessionHasNoErrors();
        $this->assertSame('supervisor', IpcrRaterRule::where('match_type', 'research')->value('rater_type'));
    }

    public function test_the_rating_chain_migration_can_be_run_again(): void
    {
        $migration = require database_path('migrations/2026_12_22_160000_create_ipcr_rater_rules_table.php');

        $migration->up();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('work_distribution_plans', 'timeliness_applies'));
    }

    // ── Coverage the review found missing (behaviour that already exists) ──

    public function test_the_default_chain_resolves_the_remaining_positions(): void
    {
        $positions = [];
        foreach ([
            'COORD-HRG7&8' => 'Coordinatorship', 'HRA-G7-A' => 'Homeroom Advisory', 'COORD-SCALE' => 'Coordinatorship', 'SCALE-1' => 'SCALE Advisory',
            'COORD-LeAP' => 'Coordinatorship', 'LEAP-1' => 'LeAP Advisory', 'ACIDSA' => 'Supervisory', 'ACIDAA' => 'Supervisory',
            'AUH-RES' => 'Academic Unit Head', 'RES-1' => 'Research Advisory', 'COORD-LMS' => 'Coordinatorship', 'SSD-Chief' => 'Supervisory', 'ASSD' => 'Supervisory', 'ASST-FAD' => 'Supervisory',
        ] as $code => $category) {
            $positions[$code] = $this->designation($code, $category);
        }
        app(DefaultRatingChain::class)->apply();
        foreach (['COORD-HRG7&8', 'COORD-SCALE', 'COORD-LeAP', 'ACIDSA', 'ACIDAA', 'AUH-RES', 'SSD-Chief'] as $code) {
            $this->holds($this->person("Holder {$code}"), $positions[$code]);
        }
        $this->withRole($this->person('FadChief'), 'FAD Chief');

        $expected = [
            'HRA-G7-A' => 'Holder COORD-HRG7&8', 'SCALE-1' => 'Holder COORD-SCALE', 'LEAP-1' => 'Holder COORD-LeAP', 'RES-1' => 'Holder AUH-RES',
            'COORD-LMS' => 'Holder ACIDAA', 'ASSD' => 'Holder SSD-Chief', 'ASST-FAD' => 'FadChief',
        ];
        foreach ($expected as $code => $rater) {
            $result = app(RaterResolver::class)->resolve($this->person("Ratee {$code}"), new RowSource(RowSource::DESIGNATION, $code, designationId: $positions[$code]->id), $this->term());
            $this->assertSame($rater, $result->rater?->name, $code);
        }
        $research = app(RaterResolver::class)->resolve($this->person('Researcher'), new RowSource(RowSource::RESEARCH, 'Research Load'), $this->term());
        $this->assertSame('Holder AUH-RES', $research->rater?->name);
    }

    public function test_health_reports_a_position_rated_by_its_own_holder_and_a_missing_director(): void
    {
        $assistant = $this->designation('ACIDSA', 'Supervisory');
        $coordinator = $this->designation('COORD-ALP', 'Coordinatorship');
        $this->designation('ALP-DEBATE', 'ALA Advisory'); // puts the coordinator on the map as a rater
        app(DefaultRatingChain::class)->apply();
        $both = $this->person('Both');
        $this->holds($both, $assistant);
        $this->holds($both, $coordinator);
        $this->director->roles()->detach();

        $health = app(RatingChainOverview::class)->health($this->term());

        $this->assertContains('COORD-ALP', $health['self_escalations']);
        $this->assertSame(['No one holds the Campus Director (OCD) role'], $health['no_rater']);
    }
}
