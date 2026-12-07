<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChangelogControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_signed_in_user_can_view_the_changelog_index(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('changelog.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Changelog/Index')
            ->has('versions')
        );
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('changelog.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_the_print_page_renders_for_a_signed_in_user(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('changelog.print'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('Changelog/Print'));
    }

    public function test_the_changelog_page_receives_the_preview_block_of_a_release(): void
    {
        \App\Models\AppVersion::create([
            'version' => '9.9.999', 'date' => now()->addYear()->toDateString(), 'remarks' => 'R',
            'changes' => ['features' => ['F'], 'fixes' => [], 'improvements' => [],
                'preview' => ['label' => 'Preview', 'title' => 'Meeting Recorder', 'note' => 'Pilot.', 'details' => []]],
            'is_current' => false, 'is_visible' => true,
        ]);

        $props = $this->actingAs(User::factory()->create())->get(route('changelog.index'))->viewData('page')['props'];
        $release = collect($props['versions'])->firstWhere('version', '9.9.999');

        $this->assertSame('Meeting Recorder', $release['changes']['preview']['title']);
    }

    public function test_changelog_versions_include_filtered_highlights(): void
    {
        \App\Models\AppVersion::create([
            'version' => '9.9.998', 'date' => now()->addYear()->toDateString(), 'remarks' => 'R',
            'changes' => ['features' => ['F'], 'fixes' => [], 'improvements' => []],
            'highlights' => [
                ['type' => 'image', 'title' => 'Open slide', 'image' => 'whats-new/9.9.998/a.webp'],
                ['type' => 'image', 'title' => 'Approver slide', 'image' => 'whats-new/9.9.998/b.webp', 'permission' => 'hr.leave.approve'],
            ],
            'is_current' => false, 'is_visible' => true,
        ]);

        $this->actingAs(User::factory()->create())->get(route('changelog.index'))->assertInertia(fn ($page) => $page
            ->has('versions.0.highlights', 1)
            ->where('versions.0.highlights.0.title', 'Open slide')
        );
    }
}
