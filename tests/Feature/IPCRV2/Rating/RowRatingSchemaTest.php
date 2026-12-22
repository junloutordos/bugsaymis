<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Services\IPCRV2\IpcrV2GenerationService;
use App\Services\IPCRV2\Rating\RowRatingSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RowRatingSchemaTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    private function period(): IPCRRatingPeriod
    {
        return IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
    }

    public function test_new_records_are_version_1(): void
    {
        $record = IpcrV2Record::create(['user_id' => $this->person('A')->id, 'rating_period_id' => $this->period()->id]);

        $this->assertSame(1, $record->fresh()->rating_rules_version);
    }

    public function test_generation_stores_the_work_plan_on_each_item(): void
    {
        $user = $this->person('A');
        $plan = $this->plan('Do the thing');
        foreach (['core' => 100, 'support' => null] as $type => $weight) {
            $function = EmployeeFunction::create([
                'user_id' => $user->id, 'academic_term_id' => $this->term()->id, 'function_type' => $type, 'source_type' => EmployeeFunction::SOURCE_MANUAL,
                'label' => ucfirst($type), 'weight_percent' => $weight, 'weight_mode' => 'auto', 'created_by' => $user->id,
            ]);
            $function->workDistributionPlans()->sync([$plan->id]);
        }

        $record = app(IpcrV2GenerationService::class)->generateTargets($user, $this->period());

        $this->assertSame($plan->id, $record->coreItems()->first()->work_distribution_plan_id);
        $this->assertSame($plan->id, $record->supportItems()->first()->work_distribution_plan_id);
    }

    public function test_the_switch_is_off_by_default(): void
    {
        $settings = app(RowRatingSettings::class);

        $this->assertFalse($settings->enabled());
        $this->assertTrue($settings->requireAllRows());
        $this->assertTrue($settings->allowNa());
        $this->assertSame(3, $settings->reminderDays());
    }

    public function test_the_migration_can_be_run_again(): void
    {
        $migration = require database_path('migrations/2026_12_23_100000_add_row_rating_columns_to_ipcr_v2.php');

        $migration->up();

        $this->assertTrue(Schema::hasColumn('ipcr_v2_core_items', 'rater_id'));
        $this->assertTrue(Schema::hasColumn('ipcr_v2_support_items', 'na_confirmed_at'));
    }
}
