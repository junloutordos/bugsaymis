<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\ModuleLookups\ModuleLookupCatalog;
use App\Services\Atlas\Dyna\Tools\GetModuleRecordsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ModuleRecordsToolTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Schema::dropIfExists('dyna_probe');
        parent::tearDown();
    }

    private function probe(array $adapter = []): void
    {
        Schema::dropIfExists('dyna_probe');
        Schema::create('dyna_probe', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $this->app->instance(ModuleLookupCatalog::class, new ModuleLookupCatalog([
            'probe' => $adapter + ['label' => 'Probe', 'table' => 'dyna_probe', 'owner' => 'user_id', 'route' => 'dashboard', 'modes' => ['mine']],
        ]));
    }

    private function row(?User $u, string $title, string $status = 'open'): void
    {
        DB::table('dyna_probe')->insert(['user_id' => $u?->id, 'title' => $title, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function table(array $out): array
    {
        return collect($out['ui'] ?? [])->firstWhere('type', 'table') ?? [];
    }

    public function test_mine_returns_only_the_signed_in_persons_rows_with_status_counts(): void
    {
        $this->probe();
        $me = User::factory()->create();
        $other = User::factory()->create();
        $this->row($me, 'Mine open');
        $this->row($me, 'Mine done', 'done');
        $this->row($other, 'Not mine');

        $out = app(GetModuleRecordsTool::class)->execute($me, ['module' => 'probe']);

        $this->assertSame(2, $out['total']);
        $this->assertSame(['open' => 1, 'done' => 1], $out['count_by_status']);
        $this->assertStringNotContainsString('Not mine', json_encode($out));
        $this->assertCount(2, $this->table($out)['rows']);
    }

    public function test_status_and_search_narrow_the_rows(): void
    {
        $this->probe();
        $me = User::factory()->create();
        $this->row($me, 'Alpha report');
        $this->row($me, 'Beta report', 'done');

        $this->assertSame(1, app(GetModuleRecordsTool::class)->execute($me, ['module' => 'probe', 'status' => 'done'])['total']);
        $this->assertSame(1, app(GetModuleRecordsTool::class)->execute($me, ['module' => 'probe', 'search' => 'alpha'])['total']);
    }

    public function test_shared_mode_lists_everyones_rows_only_for_modules_marked_shared(): void
    {
        $this->probe(['modes' => ['mine', 'shared']]);
        $me = User::factory()->create();
        $this->row(User::factory()->create(), 'Campus wide');

        $this->assertSame(1, app(GetModuleRecordsTool::class)->execute($me, ['module' => 'probe', 'scope' => 'shared'])['total']);

        $this->probe(); // mine only
        $this->assertSame(['error' => 'That module can only be looked up for your own records.'], app(GetModuleRecordsTool::class)->execute($me, ['module' => 'probe', 'scope' => 'shared']));
    }

    public function test_a_person_who_cannot_open_the_module_page_gets_nothing(): void
    {
        $this->probe(['route' => 'dyna-access.index']); // Administrator only
        $staff = User::factory()->create();
        $staff->roles()->attach(Role::firstOrCreate(['name' => 'Staff']));
        $this->row($staff, 'Mine');

        $this->assertSame(['error' => "That module isn't available for your role."], app(GetModuleRecordsTool::class)->execute($staff->fresh(), ['module' => 'probe']));
    }

    public function test_unknown_modules_and_empty_results_are_handled(): void
    {
        $this->probe();
        $me = User::factory()->create();

        $this->assertArrayHasKey('error', app(GetModuleRecordsTool::class)->execute($me, ['module' => 'nope']));
        $this->assertSame(0, app(GetModuleRecordsTool::class)->execute($me, ['module' => 'probe'])['total']);
    }

    public function test_every_real_adapter_points_at_a_table_and_owner_column_that_exist(): void
    {
        foreach ((new ModuleLookupCatalog())->all() as $key => $a) {
            $this->assertTrue(Schema::hasTable($a['table']), "{$key}: table {$a['table']} is missing");
            if (in_array('mine', $a['modes'], true)) {
                $this->assertTrue(Schema::hasColumn($a['table'], $a['owner']), "{$key}: owner column {$a['owner']} is missing on {$a['table']}");
            }
            $this->assertNotNull(\Illuminate\Support\Facades\Route::getRoutes()->getByName($a['route']), "{$key}: route {$a['route']} is missing");
            $this->assertArrayHasKey($key, config('dyna.module_coverage'), "{$key} must be in dyna.module_coverage");
        }
    }
}
