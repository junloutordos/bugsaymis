<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\Division;
use App\Models\User;
use App\Services\IPCRV2\Rating\RatingProgress;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RatingProgressTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private Division $cid;
    private Division $other;
    private User $rater;

    protected function setUp(): void
    {
        parent::setUp();
        app(IpcrV2PermissionSeeder::class)->run();
        $this->cid = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->other = Division::create(['division_name' => 'FAD', 'status' => 'active']);
        $this->rater = $this->person('Rater');
        $this->ipcr($this->cid, 'Cee');
        $this->ipcr($this->other, 'Eff');
    }

    private function ipcr(Division $division, string $name): void
    {
        $record = $this->record($this->person($name, ['division_id' => $division->id]));
        $this->support($record, ['label' => 'Done', 'rater_id' => $this->rater->id, 'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'row_average' => 4]);
        $this->support($record, ['label' => 'Waiting', 'rater_id' => $this->rater->id]);
        $this->support($record, ['label' => 'Nobody', 'rater_id' => null]);
        $this->core($record, ['rater_id' => $this->person("Gone {$name}", ['status' => 'inactive'])->id]);
    }

    private function actor(string $role, array $attributes = []): User
    {
        $user = $this->withRole($this->person($role . uniqid(), $attributes + ['email' => uniqid() . '@crc.pshs.edu.ph']), $role);
        \App\Models\Role::where('name', $role)->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));

        return $user->fresh();
    }

    public function test_it_counts_by_division_and_by_waiting_rater_and_lists_stranded_rows(): void
    {
        $summary = app(RatingProgress::class)->summary(null, $this->period()->id);

        $this->assertSame(['CID', 'FAD'], array_column($summary['divisions'], 'name'));
        $this->assertSame([1, 4, 1], [$summary['divisions'][0]['records'], $summary['divisions'][0]['rows'], $summary['divisions'][0]['done']]);
        $mine = collect($summary['raters'])->firstWhere('id', $this->rater->id);
        $this->assertSame(2, $mine['waiting']);
        $this->assertCount(4, $summary['unassigned']);
    }

    public function test_hr_sees_everything_a_division_chief_their_division_and_others_nothing(): void
    {
        $chief = $this->actor('DivisionChief');
        $this->cid->update(['division_chief_id' => $chief->id]);
        $chief->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.monitor')->pluck('id'));
        $chief = $chief->fresh();

        $this->actingAs($this->actor('HR'))->get(route('ipcr-v2.rating.progress'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('summary.divisions', 2));
        $this->actingAs($chief)->get(route('ipcr-v2.rating.progress'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('summary.divisions', 1)->where('summary.divisions.0.name', 'CID'));
        $this->actingAs($this->actor('Employee'))->get(route('ipcr-v2.rating.progress'))->assertForbidden();
    }

    public function test_queries_do_not_grow_with_the_number_of_ipcrs(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(RatingProgress::class)->summary(null, $this->period()->id);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count();
        $before = $count();
        foreach (['G', 'H', 'I'] as $name) {
            $this->ipcr($this->cid, $name);
        }

        $this->assertSame($before, $count());
    }

    public function test_an_empty_list_of_divisions_shows_nothing_rather_than_everything(): void
    {
        $this->assertSame([], app(RatingProgress::class)->summary([], $this->period()->id)['divisions']);
    }
}
