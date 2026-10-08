<?php

namespace Tests\Feature\SCM;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\SCM\ScmStandingRule;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmSettingsTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->admin = $this->grant(User::factory()->create(), ['scm.config.manage']);
    }

    private function groupPayload(array $over = []): array
    {
        return array_merge([
            'school_year_id' => $this->sy->id, 'level_id' => 8, 'strand' => null, 'label' => 'Grade 8',
            'items' => [
                ['label' => 'MATH 2', 'patterns' => 'math 2', 'weight' => 1.0, 'in_smct' => true],
                ['label' => 'ENGLISH 2', 'patterns' => 'english 2', 'weight' => 1.0, 'in_smct' => false],
            ],
        ], $over);
    }

    public function test_requires_permission(): void
    {
        $this->actingAs(User::factory()->create())->get(route('scm.settings.index'))->assertForbidden();
    }

    public function test_index_renders_for_manager(): void
    {
        $this->actingAs($this->admin)->get(route('scm.settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('SCM/Settings')->has('groups')->has('rules')->where('rules.directors_list_gwa', 1.5));
    }

    public function test_store_group_persists_items_in_order(): void
    {
        $this->actingAs($this->admin)->post(route('scm.settings.groups.store'), $this->groupPayload())->assertRedirect();

        $group = ScmSubjectGroup::where('level_id', 8)->firstOrFail();
        $this->assertSame(['MATH 2', 'ENGLISH 2'], $group->items->pluck('label')->all());
        $this->assertSame([0, 1], $group->items->pluck('sort')->map(fn ($s) => (int) $s)->all());
        $this->assertTrue((bool) $group->items->first()->in_smct);
    }

    public function test_update_group_replaces_items(): void
    {
        $group = ScmSubjectGroup::create(['school_year_id' => $this->sy->id, 'level_id' => 8, 'strand' => null, 'label' => 'G8']);
        $group->items()->create(['label' => 'OLD', 'patterns' => 'old', 'weight' => 1, 'in_smct' => false, 'sort' => 0]);

        $this->actingAs($this->admin)->put(route('scm.settings.groups.update', $group), $this->groupPayload())->assertRedirect();

        $this->assertSame(['MATH 2', 'ENGLISH 2'], $group->fresh()->items->pluck('label')->all());
    }

    public function test_non_positive_weight_is_rejected(): void
    {
        $payload = $this->groupPayload();
        $payload['items'][0]['weight'] = 0;

        $this->actingAs($this->admin)->post(route('scm.settings.groups.store'), $payload)->assertSessionHasErrors('items.0.weight');
        $this->assertSame(0, ScmSubjectGroup::where('level_id', 8)->count());
    }

    public function test_rules_upsert_per_school_year(): void
    {
        $body = ['school_year_id' => $this->sy->id, 'directors_list_gwa' => 1.45, 'standard_gwa' => 2.25, 'max_unexcused' => 7,
            'low_grade_threshold' => 2.75, 'probation_at' => 8, 'termination_at' => 13];

        $this->actingAs($this->admin)->put(route('scm.settings.rules.update'), $body)->assertRedirect();
        $this->actingAs($this->admin)->put(route('scm.settings.rules.update'), ['directors_list_gwa' => 1.4] + $body)->assertRedirect();

        $this->assertSame(1, ScmStandingRule::where('school_year_id', $this->sy->id)->where('key', 'directors_list_gwa')->count());
        $this->assertSame(1.4, (float) ScmStandingRule::where('school_year_id', $this->sy->id)->where('key', 'directors_list_gwa')->value('value'));
    }

    public function test_copy_forward_copies_previous_year_groups_once(): void
    {
        $prev = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-06-01', 'end_date' => '2026-03-31', 'is_current' => false, 'status' => 'active']);
        $group = ScmSubjectGroup::create(['school_year_id' => $prev->id, 'level_id' => 9, 'strand' => null, 'label' => 'G9']);
        $group->items()->create(['label' => 'MATH 3', 'patterns' => 'math 3', 'weight' => 1, 'in_smct' => true, 'sort' => 0]);

        $url = route('scm.settings.groups.copy-forward');
        $this->actingAs($this->admin)->post($url, ['school_year_id' => $this->sy->id])->assertRedirect();
        $this->actingAs($this->admin)->post($url, ['school_year_id' => $this->sy->id])->assertRedirect();   // idempotent

        $copied = ScmSubjectGroup::where('school_year_id', $this->sy->id)->where('level_id', 9)->get();
        $this->assertCount(1, $copied);
        $this->assertSame(['MATH 3'], $copied->first()->items->pluck('label')->all());
    }

    public function test_signatories_are_replaced_as_a_list(): void
    {
        ScmSignatory::create(['role_key' => 'old', 'display_name' => 'OLD', 'title' => 'Old', 'sort' => 0]);

        $this->actingAs($this->admin)->put(route('scm.settings.signatories.update'), ['signatories' => [
            ['role_key' => 'registrar', 'display_name' => 'MARIFE D. MALLONGA', 'title' => 'Registrar', 'mode' => 'auto'],
            ['role_key' => 'cid_chief', 'display_name' => 'MICHELLE B. FERNANDO, PhD', 'title' => 'CID Chief', 'mode' => 'manual'],
        ]])->assertRedirect();

        $this->assertSame(['registrar', 'cid_chief'], ScmSignatory::orderBy('sort')->pluck('role_key')->all());
        $this->assertSame(['auto', 'manual'], ScmSignatory::orderBy('sort')->pluck('mode')->all());
    }

    public function test_an_unknown_signatory_mode_is_rejected(): void
    {
        $this->actingAs($this->admin)->put(route('scm.settings.signatories.update'), ['signatories' => [
            ['role_key' => 'registrar', 'display_name' => 'X', 'title' => 'Registrar', 'mode' => 'whatever'],
        ]])->assertSessionHasErrors('signatories.0.mode');
    }

    public function test_index_previews_who_each_signatory_resolves_to_today(): void
    {
        $aa = User::factory()->create(['name' => 'Alma Academic']);
        $this->assignDesignation($aa, 'ACIDAA');
        ScmSignatory::create(['role_key' => 'acid_aa', 'display_name' => 'OLD NAME', 'title' => 'ACID', 'mode' => 'auto', 'sort' => 0]);
        ScmSignatory::create(['role_key' => 'homeroom_coordinator', 'display_name' => 'TYPED', 'title' => 'Coordinator', 'mode' => 'auto', 'sort' => 1]);

        $this->actingAs($this->admin)->get(route('scm.settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('signatories.0.mode', 'auto')
                ->where('signatories.0.preview', app(\App\Services\PersonNameFormatter::class)->formal($aa))
                ->where('signatories.1.preview', 'Resolved per section from its grade-range coordinator'));
    }
}
