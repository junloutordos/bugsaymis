<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2GenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WorkPlanRaterTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    /** A work plan editor; only an Administrator may also set the rating chain rater. */
    private function editor(bool $setsRaters = true): User
    {
        $name = $setsRaters ? 'Administrator' : 'Planner';
        $user = $this->withRole($this->person($name, ['email' => strtolower($name) . '@crc.pshs.edu.ph']), $name);
        $view = Permission::firstOrCreate(['name' => 'ipcr.view'], ['module' => 'IPCR', 'description' => 'x']);
        Role::where('name', $name)->first()->permissions()->syncWithoutDetaching([$view->id]);

        return $user->fresh();
    }

    private function payload(array $extra = []): array
    {
        $plan = $this->plan('Existing');

        return array_merge(['performance_indicator_id' => $plan->performance_indicator_id, 'success_indicator' => 'Keep records'], $extra);
    }

    public function test_a_plan_saves_its_ticks_and_rater(): void
    {
        $this->actingAs($this->editor())->post(route('workdistribution.store'), $this->payload([
            'quality_applies' => true, 'efficiency_applies' => false, 'timeliness_applies' => true,
            'rating_rater' => ['rater_type' => 'campus_director'],
        ]))->assertSessionHasNoErrors();

        $plan = \App\Models\WorkDistributionPlan::where('success_indicator', 'Keep records')->firstOrFail();
        $this->assertSame([true, false, true], [$plan->quality_applies, $plan->efficiency_applies, $plan->timeliness_applies]);
        $this->assertSame('campus_director', IpcrRaterRule::where('match_type', 'work_plan')->where('match_id', $plan->id)->value('rater_type'));

        $this->put(route('workdistribution.update', $plan->id), $this->payload(['rating_rater' => null]))->assertSessionHasNoErrors();
        $this->assertNull(IpcrRaterRule::where('match_type', 'work_plan')->where('match_id', $plan->id)->first());
    }

    public function test_a_plan_with_no_column_ticked_is_rejected(): void
    {
        $this->actingAs($this->editor())->post(route('workdistribution.store'), $this->payload([
            'quality_applies' => false, 'efficiency_applies' => false, 'timeliness_applies' => false,
        ]))->assertSessionHasErrors('quality_applies');
    }

    public function test_editing_a_plan_without_the_permission_leaves_its_rater_rule_alone(): void
    {
        $plan = $this->plan('Mine');
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $plan->id, 'rater_type' => 'campus_director']);

        $this->actingAs($this->editor(false))
            ->put(route('workdistribution.update', $plan->id), $this->payload(['rating_rater' => null]));

        $this->assertSame('Keep records', $plan->fresh()->success_indicator);
        $this->assertSame('campus_director', IpcrRaterRule::where('match_id', $plan->id)->value('rater_type'));
    }

    public function test_the_campus_director_cannot_generate_an_ipcr(): void
    {
        $director = $this->withRole($this->person('Director'), 'OCD');
        $period = IPCRRatingPeriod::create(['label' => 'P', 'year' => 2026, 'semester' => 1, 'start_date' => '2026-06-01', 'end_date' => '2026-12-31', 'status' => 'open', 'is_current' => true, 'is_active' => true]);
        $service = app(IpcrV2GenerationService::class);

        $this->assertStringContainsString('Campus Director', $service->readiness($director, $period)['blocker']);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('OPCR');
        $service->generateTargets($director, $period);
    }

    public function test_only_rating_chain_managers_can_untick_a_rating_column(): void
    {
        $plan = $this->plan('Mine');

        $this->actingAs($this->editor(false))->put(route('workdistribution.update', $plan->id), $this->payload([
            'quality_applies' => false, 'efficiency_applies' => false, 'timeliness_applies' => true,
        ]))->assertSessionHasNoErrors();

        $this->assertSame([true, true], [$plan->fresh()->quality_applies, $plan->fresh()->efficiency_applies]);
    }

    public function test_the_work_plan_page_sends_rater_data_only_to_rating_chain_managers(): void
    {
        $this->withoutVite();
        $plan = $this->plan('Mine');
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $plan->id, 'rater_type' => 'campus_director']);

        $this->actingAs($this->editor(false))->get(route('workdistribution.index', ['fiscal_year' => 'all']))
            ->assertInertia(fn ($page) => $page->where('canSetRater', false)->where('raterRules', [])
                ->where('raterOptions.users', [])->where('raterOptions.roles', [])->where('raterOptions.designations', []));

        $this->actingAs($this->editor())->get(route('workdistribution.index', ['fiscal_year' => 'all']))
            ->assertInertia(fn ($page) => $page->where('canSetRater', true)->where("raterRules.{$plan->id}.rater_type", 'campus_director'));
    }

    public function test_changing_a_rater_from_the_work_plan_form_is_logged(): void
    {
        $plan = $this->plan('Mine');
        $this->actingAs($this->editor());

        $this->put(route('workdistribution.update', $plan->id), $this->payload(['rating_rater' => ['rater_type' => 'campus_director']]));
        $this->assertDatabaseHas('audit_logs', ['action' => 'ipcr.rater_rule.saved']);

        $this->put(route('workdistribution.update', $plan->id), $this->payload(['rating_rater' => null]));
        $this->assertDatabaseHas('audit_logs', ['action' => 'ipcr.rater_rule.removed']);
    }

    public function test_saving_a_plan_without_changing_its_rater_logs_nothing(): void
    {
        $plan = $this->plan('Mine');
        $this->actingAs($this->editor());

        $this->put(route('workdistribution.update', $plan->id), $this->payload(['rating_rater' => null]));

        $this->assertDatabaseMissing('audit_logs', ['action' => 'ipcr.rater_rule.removed']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ipcr.rater_rule.saved']);
    }
}
