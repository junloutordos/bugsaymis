<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionUpdatePreviewTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $u;
    }

    private function previewRelease(): AppVersion
    {
        return AppVersion::create([
            'version' => '9.9.999', 'date' => now()->toDateString(), 'remarks' => 'Original',
            'changes' => [
                'features' => ['A feature'], 'fixes' => [], 'improvements' => [],
                'preview' => ['label' => 'Preview', 'title' => 'Meeting Recorder', 'note' => 'Pilot.', 'details' => ['One']],
            ],
            'is_current' => false, 'is_visible' => true,
        ]);
    }

    public function test_editing_the_bullets_of_a_release_keeps_its_preview_block(): void
    {
        $v = $this->previewRelease();

        $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), [
            'remarks' => 'Polished remarks',
            'changes' => ['features' => ['A better worded feature'], 'fixes' => [], 'improvements' => []],
        ])->assertRedirect();

        $v->refresh();
        $this->assertSame('Polished remarks', $v->remarks);
        $this->assertSame(['A better worded feature'], $v->changes['features']);
        $this->assertSame('Meeting Recorder', $v->changes['preview']['title']);   // not silently erased
    }

    public function test_a_client_cannot_inject_or_overwrite_the_preview_block_through_the_edit_form(): void
    {
        $v = $this->previewRelease();

        $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), [
            'remarks' => 'R',
            'changes' => ['features' => ['F'], 'fixes' => [], 'improvements' => [],
                'preview' => ['label' => 'Preview', 'title' => 'Injected', 'note' => 'x', 'details' => []]],
        ])->assertRedirect();

        $this->assertSame('Meeting Recorder', $v->fresh()->changes['preview']['title']);
    }

    public function test_only_a_super_admin_can_edit(): void
    {
        $v = $this->previewRelease();

        $this->actingAs(User::factory()->create())->patch(route('app-versions.update', $v->id), [
            'remarks' => 'Hacked', 'changes' => ['features' => []],
        ])->assertForbidden();

        $this->assertSame('Original', $v->fresh()->remarks);
    }
}
