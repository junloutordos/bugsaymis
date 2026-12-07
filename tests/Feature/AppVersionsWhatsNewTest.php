<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionsWhatsNewTest extends TestCase
{
    use RefreshDatabase;

    private function makeCurrentVersion(array $overrides = []): AppVersion
    {
        AppVersion::query()->update(['is_current' => false]);

        return AppVersion::create(array_merge([
            'version'    => '2.99.999',
            'date'       => now()->addYear()->toDateString(), // newest, so it sorts above any seeded release
            'remarks'    => 'Test release',
            'changes'    => ['features' => ['A new thing'], 'fixes' => [], 'improvements' => []],
            'is_current' => true,
            'is_visible' => true,
        ], $overrides));
    }

    public function test_dashboard_shares_the_current_version_as_unseen_for_a_user_who_has_not_acknowledged_it(): void
    {
        $version = $this->makeCurrentVersion();
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertInertia(fn ($page) => $page
            ->where('appVersion.unseen.version', $version->version)
        );
    }

    public function test_dashboard_shares_no_unseen_version_once_the_user_has_acknowledged_it(): void
    {
        $version = $this->makeCurrentVersion();
        $user = User::factory()->create();
        $version->acknowledgeFor($user);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertInertia(fn ($page) => $page
            ->where('appVersion.unseen', null)
        );
    }

    public function test_posting_to_the_notices_acknowledge_endpoint_with_app_version_type_marks_it_seen(): void
    {
        $version = $this->makeCurrentVersion();
        $user = User::factory()->create();

        $this->assertFalse($version->isAcknowledgedBy($user));

        $response = $this->actingAs($user)
            ->postJson(route('notices.acknowledge', ['type' => 'app-version', 'id' => $version->id]));

        $response->assertOk();
        $this->assertTrue($version->fresh()->isAcknowledgedBy($user));
    }

    public function test_acknowledging_a_non_visible_app_version_returns_not_found(): void
    {
        $version = $this->makeCurrentVersion(['is_visible' => false]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson(route('notices.acknowledge', ['type' => 'app-version', 'id' => $version->id]));

        $response->assertNotFound();
    }

    public function test_the_preview_block_is_shared_with_the_whats_new_modal(): void
    {
        $this->makeCurrentVersion(['changes' => [
            'features' => ['A new thing'], 'fixes' => [], 'improvements' => [],
            'preview' => ['label' => 'Preview', 'title' => 'Meeting Recorder', 'note' => 'Pilot.', 'details' => ['One']],
        ]]);

        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->where('appVersion.unseen.changes.preview.title', 'Meeting Recorder')
            ->where('appVersion.unseen.changes.preview.details.0', 'One')
        );
    }

    private function twoSlides(): array
    {
        return [
            ['type' => 'image', 'title' => 'Open slide', 'image' => 'whats-new/9.9.999/a.webp'],
            ['type' => 'image', 'title' => 'Approver slide', 'image' => 'whats-new/9.9.999/b.webp', 'permission' => 'hr.leave.approve'],
        ];
    }

    public function test_unseen_shares_only_highlights_the_user_may_see(): void
    {
        $this->makeCurrentVersion(['highlights' => $this->twoSlides()]);

        $response = $this->actingAs(User::factory()->create())->get(route('dashboard'));

        $response->assertInertia(fn ($page) => $page
            ->has('appVersion.unseen.highlights', 1)
            ->where('appVersion.unseen.highlights.0.title', 'Open slide')
        );
        $this->assertStringNotContainsString('Approver slide', $response->getContent());
    }

    public function test_unseen_highlights_is_empty_array_when_release_has_none(): void
    {
        $this->makeCurrentVersion();

        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->has('appVersion.unseen.highlights', 0)
        );
    }

    public function test_history_entries_do_not_include_highlights(): void
    {
        $this->makeCurrentVersion(['highlights' => $this->twoSlides()]);

        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->missing('appVersion.history.0.highlights')
        );
    }

    public function test_a_super_admin_receives_raw_highlights_in_history_for_the_editor(): void
    {
        $this->makeCurrentVersion(['highlights' => $this->twoSlides()]);
        $admin = User::factory()->create();
        $admin->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->actingAs($admin)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->has('appVersion.history.0.highlights', 2)
            ->where('appVersion.history.0.highlights.1.permission', 'hr.leave.approve')
        );
    }
}
