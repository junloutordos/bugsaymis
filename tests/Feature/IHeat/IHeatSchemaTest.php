<?php

namespace Tests\Feature\IHeat;

use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\IHeat\Rubric;
use App\Models\User;
use App\Services\IHeat\DefaultRubric;
use App\Services\IHeat\Scorer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IHeatSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_exist(): void
    {
        foreach (['iheat_cycles', 'iheat_rubrics', 'iheat_assessments', 'iheat_events', 'iheat_signoffs'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function test_v1_rubric_is_seeded_and_valid(): void
    {
        $rubric = Rubric::latestVersion();

        $this->assertSame(1, $rubric->version);
        (new Scorer)->validateWeights($rubric->data['weights']);
        // MySQL's JSON type does not keep object key order, so compare content, not order.
        $this->assertEquals(DefaultRubric::get(), $rubric->data);
    }

    public function test_one_assessment_per_employee_per_cycle(): void
    {
        $cycle = Cycle::create(['name' => '2026', 'opens_on' => '2026-12-01', 'closes_on' => '2026-12-31', 'status' => Cycle::OPEN, 'rubric_id' => Rubric::latestVersion()->id]);
        $user  = User::factory()->create();

        Assessment::create(['cycle_id' => $cycle->id, 'user_id' => $user->id, 'status' => Assessment::DRAFT]);

        $this->assertSame($cycle->id, Cycle::current()->id);
        $this->expectException(\Illuminate\Database\QueryException::class);
        Assessment::create(['cycle_id' => $cycle->id, 'user_id' => $user->id, 'status' => Assessment::DRAFT]);
    }
}
