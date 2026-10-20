<?php

namespace Tests\Feature\ClassRecord;

use App\Models\FacultyLoading\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class ClassRecordListFiltersTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function ids($user, array $query = []): array
    {
        return collect($this->actingAs($user)->get(route('class-records.page.index', $query))
            ->assertOk()->viewData('page')['props']['classRecords']['data'])->pluck('id')->sort()->values()->all();
    }

    private function gradeSection(int $level): Section
    {
        $section = $this->makeSection();
        $section->update(['levelid' => $level]);

        return $section;
    }

    public function test_list_is_paginated_at_15(): void
    {
        $admin = $this->adminUser();
        $teacher = User::factory()->create();
        for ($i = 0; $i < 17; $i++) {
            $this->makeRecord($teacher);
        }

        $page = $this->actingAs($admin)->get(route('class-records.page.index'))->viewData('page')['props']['classRecords'];
        $this->assertSame(15, count($page['data']));
        $this->assertSame(17, $page['total']);
        $this->assertSame(2, $page['last_page']);
        $this->assertCount(2, $this->actingAs($admin)->get(route('class-records.page.index', ['page' => 2]))->viewData('page')['props']['classRecords']['data']);
    }

    public function test_filters_by_grade_section_and_unit(): void
    {
        $admin = $this->adminUser();
        $t1 = User::factory()->create();
        $t2 = User::factory()->create();
        $this->unitHeadFor($t1);
        $office2 = $this->unitHeadFor($t2);

        $s8 = $this->gradeSection(8);
        $s9 = $this->gradeSection(9);
        $a = $this->makeRecord($t1, $s8);
        $b = $this->makeRecord($t2, $s9);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids($admin));
        $this->assertSame([$a->id], $this->ids($admin, ['grade' => 8]));
        $this->assertSame([$b->id], $this->ids($admin, ['section_id' => $s9->id]));
        $this->assertSame([$b->id], $this->ids($admin, ['unit' => $t2->fresh()->office_id]));
        $this->assertSame([], $this->ids($admin, ['grade' => 8, 'unit' => $t2->fresh()->office_id]));
    }

    public function test_search_runs_server_side_across_pages(): void
    {
        $admin = $this->adminUser();
        $teacher = User::factory()->create(['name' => 'Zebulon Quux']);
        $other = User::factory()->create();
        $target = $this->makeRecord($teacher);
        $this->makeRecord($other);

        $this->assertSame([$target->id], $this->ids($admin, ['search' => 'Zebulon']));
    }

    public function test_teacher_filters_never_widen_scope_and_unit_filter_is_ignored(): void
    {
        $teacher = User::factory()->create();
        $other = User::factory()->create();
        $mine = $this->makeRecord($teacher);
        $theirs = $this->makeRecord($other);

        $this->assertSame([$mine->id], $this->ids($teacher, ['grade' => 8]));
        $this->assertSame([$mine->id], $this->ids($teacher, ['unit' => 99999]));
        $this->actingAs($teacher)->get(route('class-records.page.index'))
            ->assertInertia(fn ($p) => $p->where('canFilterByUnit', false)->where('filterOptions.units', []));
    }
}
