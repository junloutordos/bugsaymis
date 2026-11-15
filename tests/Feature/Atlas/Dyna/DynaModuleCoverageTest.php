<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Services\Atlas\Dyna\DynaToolRegistry;
use Tests\TestCase;

/** Keeps Dyna honest about which Atlas modules it can read: a new module must be given tools or marked as a known gap. */
class DynaModuleCoverageTest extends TestCase
{
    public function test_every_atlas_module_has_a_coverage_decision(): void
    {
        $modules = collect(config('atlas-modules.modules'))->pluck('key');
        $decided = array_keys(config('dyna.module_coverage'));

        $this->assertSame([], $modules->diff($decided)->values()->all(), 'Add these modules to config/dyna.php module_coverage (tools, or [\'gap\' => true]).');
        $this->assertSame([], collect($decided)->diff($modules)->values()->all(), 'These module_coverage keys are not Atlas modules.');
    }

    public function test_every_tool_named_in_the_coverage_map_is_registered(): void
    {
        $registered = app(DynaToolRegistry::class)->toolNames();

        foreach (config('dyna.module_coverage') as $module => $entry) {
            foreach ($entry['tools'] ?? [] as $tool) {
                $this->assertContains($tool, $registered, "Module {$module} names a tool that does not exist: {$tool}");
            }
            $this->assertTrue(isset($entry['tools']) xor isset($entry['gap']), "Module {$module} must have either tools or gap.");
        }
    }
}
