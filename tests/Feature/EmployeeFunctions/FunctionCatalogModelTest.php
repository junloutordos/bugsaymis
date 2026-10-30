<?php

namespace Tests\Feature\EmployeeFunctions;

use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionCatalog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FunctionCatalogModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_targeting_casts_to_arrays_and_active_scope_filters(): void
    {
        EmployeeFunctionCatalog::create([
            'function_type' => 'core', 'label' => 'Records Management', 'default_weight_percent' => 60,
            'positions' => ['Administrative Aide'], 'office_ids' => [3], 'division_ids' => [],
            'emp_categories' => ['Plantilla Non-Teaching'], 'is_active' => true,
        ]);
        EmployeeFunctionCatalog::create([
            'function_type' => 'support', 'label' => 'Retired', 'is_active' => false,
        ]);

        $active = EmployeeFunctionCatalog::active()->get();

        $this->assertCount(1, $active);
        $this->assertSame(['Administrative Aide'], $active->first()->positions);
        $this->assertSame([3], $active->first()->office_ids);
        $this->assertSame(['Plantilla Non-Teaching'], $active->first()->emp_categories);
    }

    public function test_employee_function_links_to_its_catalogue_entry(): void
    {
        $user = User::factory()->create();
        $catalog = EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Filing']);
        $function = EmployeeFunction::create([
            'user_id' => $user->id, 'function_type' => 'support', 'source_type' => 'manual',
            'label' => 'Filing', 'catalog_id' => $catalog->id,
        ]);

        $this->assertTrue($function->catalog->is($catalog));
        $this->assertSame('From catalogue', $function->source_label);
    }
}
