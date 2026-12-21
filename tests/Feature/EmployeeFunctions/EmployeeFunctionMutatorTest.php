<?php

namespace Tests\Feature\EmployeeFunctions;

use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionSyncDismissal;
use App\Models\User;
use App\Services\EmployeeFunctionMutator;
use App\Services\FunctionWeightBalancer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeFunctionMutatorTest extends TestCase
{
    use RefreshDatabase;

    private function attrs(string $label, string $type = 'support', string $mode = 'auto', $weight = null): array
    {
        return ['function_type' => $type, 'label' => $label, 'output_outcome' => null, 'weight_percent' => $weight, 'weight_mode' => $mode];
    }

    public function test_create_rebalances_the_pool_and_marks_manual_without_plans(): void
    {
        $user = User::factory()->create();
        $mutator = app(EmployeeFunctionMutator::class);

        $a = $mutator->create($user, $user->id, $this->attrs('A'), []);
        $b = $mutator->create($user, $user->id, $this->attrs('B'), []);

        $this->assertSame(EmployeeFunction::SOURCE_MANUAL, $a->source_type);
        $this->assertEquals([50.0, 50.0], [(float) $a->fresh()->weight_percent, (float) $b->fresh()->weight_percent]);
        $this->assertSame($user->id, $a->created_by);
    }

    public function test_delete_records_a_dismissal_for_synced_rows_and_rebalances_nothing_else(): void
    {
        $user = User::factory()->create();
        $row = EmployeeFunction::create([
            'user_id' => $user->id, 'function_type' => 'support', 'source_type' => EmployeeFunction::SOURCE_LOAD_ASSIGNMENT,
            'sync_source_key' => 'committee_assignment:45', 'label' => 'Committee', 'weight_mode' => 'auto',
        ]);

        app(EmployeeFunctionMutator::class)->delete($row);

        $this->assertDatabaseMissing('employee_functions', ['id' => $row->id]);
        $this->assertTrue(EmployeeFunctionSyncDismissal::where(['user_id' => $user->id, 'sync_source_key' => 'committee_assignment:45'])->exists());
    }

    public function test_preview_add_shows_the_new_row_and_shrinks_the_others(): void
    {
        $user = User::factory()->create();
        $mutator = app(EmployeeFunctionMutator::class);
        $mutator->create($user, $user->id, $this->attrs('A'), []);
        $mutator->create($user, $user->id, $this->attrs('B'), []);

        $p = FunctionWeightBalancer::preview($user->id, 'support', null, 'New one');

        $this->assertCount(3, $p['rows']);
        $new = collect($p['rows'])->firstWhere('is_target', true);
        $this->assertSame('New one', $new['label']);
        $this->assertNull($new['before']);
        $this->assertEqualsWithDelta(33.33, (float) $new['after'], 0.011);
        $this->assertEquals(100.0, $p['total']);
    }

    public function test_preview_remove_redistributes(): void
    {
        $user = User::factory()->create();
        $mutator = app(EmployeeFunctionMutator::class);
        $a = $mutator->create($user, $user->id, $this->attrs('A'), []);
        $mutator->create($user, $user->id, $this->attrs('B'), []);

        $p = FunctionWeightBalancer::preview($user->id, 'support', $a->id, null);

        $this->assertCount(2, $p['rows']);
        $gone = collect($p['rows'])->firstWhere('id', $a->id);
        $this->assertTrue($gone['is_target']);
        $this->assertNull($gone['after']);
        $this->assertEquals(100.0, collect($p['rows'])->sum(fn ($r) => (float) $r['after']));
    }

    public function test_preview_handles_empty_and_locked_pools(): void
    {
        $user = User::factory()->create();

        $empty = FunctionWeightBalancer::preview($user->id, 'core', null, 'First');
        $this->assertSame(100.0, (float) $empty['total']);

        EmployeeFunction::create(['user_id' => $user->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'Fixed', 'weight_mode' => 'locked', 'weight_percent' => 100]);
        $locked = FunctionWeightBalancer::preview($user->id, 'core', null, 'Squeezed');
        $this->assertCount(2, $locked['rows']);
        $this->assertSame(0.0, (float) collect($locked['rows'])->firstWhere('is_target', true)['after']);
    }
}
