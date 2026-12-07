<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use App\Models\Role;
use App\Models\User;
use App\Services\AppVersionHighlights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionHighlightsTest extends TestCase
{
    use RefreshDatabase;

    private function slides(): array
    {
        return [
            ['type' => 'image', 'title' => 'Open slide', 'body' => 'For everyone', 'image' => 'whats-new/9.9.999/a.webp'],
            ['type' => 'image', 'title' => 'Approver slide', 'image' => 'whats-new/9.9.999/b.webp', 'permission' => 'hr.leave.approve', 'route' => 'dashboard', 'anchor' => 'x'],
        ];
    }

    public function test_null_or_empty_highlights_return_empty_array(): void
    {
        $user = User::factory()->create();

        $this->assertSame([], AppVersionHighlights::forUser(null, $user));
        $this->assertSame([], AppVersionHighlights::forUser([], $user));
    }

    public function test_slide_with_permission_the_user_lacks_is_removed(): void
    {
        $plain = User::factory()->create();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->assertCount(1, AppVersionHighlights::forUser($this->slides(), $plain));
        $this->assertSame('Open slide', AppVersionHighlights::forUser($this->slides(), $plain)[0]['title']);
        $this->assertCount(2, AppVersionHighlights::forUser($this->slides(), $admin));
    }

    public function test_unknown_type_and_missing_image_are_skipped(): void
    {
        $user = User::factory()->create();
        $out = AppVersionHighlights::forUser([
            ['type' => 'video', 'title' => 'Video', 'image' => 'whats-new/x.webp'],
            ['type' => 'image', 'title' => 'No image'],
            ['type' => 'image', 'image' => 'whats-new/y.webp'],
            ['type' => 'image', 'title' => 'Good', 'image' => 'whats-new/z.webp'],
        ], $user);

        $this->assertCount(1, $out);
        $this->assertSame('Good', $out[0]['title']);
    }

    public function test_image_path_becomes_absolute_url_and_alt_defaults_to_title(): void
    {
        $out = AppVersionHighlights::forUser([
            ['type' => 'image', 'title' => 'T', 'image' => 'whats-new/1.0.0/a.webp'],
            ['type' => 'image', 'title' => 'U', 'image' => 'https://cdn.example/a.webp', 'alt' => 'Custom'],
        ], User::factory()->create());

        $this->assertSame(asset('whats-new/1.0.0/a.webp'), $out[0]['image']);
        $this->assertSame('T', $out[0]['alt']);
        $this->assertSame('https://cdn.example/a.webp', $out[1]['image']);
        $this->assertSame('Custom', $out[1]['alt']);
        $this->assertArrayHasKey('route', $out[0]);
        $this->assertNull($out[0]['route']);
    }

    public function test_model_casts_highlights_to_array(): void
    {
        $v = AppVersion::create([
            'version' => '9.9.998', 'date' => now()->toDateString(), 'remarks' => 'R',
            'changes' => ['features' => [], 'fixes' => [], 'improvements' => []],
            'highlights' => $this->slides(), 'is_current' => false, 'is_visible' => true,
        ]);

        $this->assertSame('Open slide', $v->fresh()->highlights[0]['title']);
    }
}
