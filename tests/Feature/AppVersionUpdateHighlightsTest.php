<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionUpdateHighlightsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $u;
    }

    private function release(array $extra = []): AppVersion
    {
        return AppVersion::create(array_merge([
            'version' => '9.9.999', 'date' => now()->toDateString(), 'remarks' => 'Original',
            'changes' => ['features' => ['F'], 'fixes' => [], 'improvements' => []],
            'is_current' => false, 'is_visible' => true,
        ], $extra));
    }

    private function payload(array $highlights): array
    {
        return ['remarks' => 'R', 'changes' => ['features' => ['F'], 'fixes' => [], 'improvements' => []], 'highlights' => $highlights];
    }

    private function slide(array $o = []): array
    {
        return array_merge(['type' => 'image', 'title' => 'New thing', 'body' => 'Body', 'image' => 'whats-new/9.9.999/a.webp'], $o);
    }

    public function test_admin_can_save_highlights(): void
    {
        $v = $this->release();

        $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), $this->payload([
            $this->slide(['route' => 'dashboard', 'anchor' => 'new-thing', 'permission' => 'hr.leave.view', 'cta' => 'Try it']),
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('New thing', $v->fresh()->highlights[0]['title']);
        $this->assertSame('dashboard', $v->fresh()->highlights[0]['route']);
    }

    public function test_omitting_highlights_keeps_existing_ones(): void
    {
        $v = $this->release(['highlights' => [$this->slide()]]);

        $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), [
            'remarks' => 'Polished', 'changes' => ['features' => ['F'], 'fixes' => [], 'improvements' => []],
        ])->assertRedirect();

        $this->assertSame('New thing', $v->fresh()->highlights[0]['title']);
    }

    public function test_sending_an_empty_list_clears_highlights(): void
    {
        $v = $this->release(['highlights' => [$this->slide()]]);

        $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), $this->payload([]))->assertRedirect();

        $this->assertSame([], $v->fresh()->highlights);
    }

    public function test_image_path_with_traversal_or_external_url_is_rejected(): void
    {
        $v = $this->release();

        foreach (['../x.webp', 'whats-new/../../.env.webp', 'https://evil.example/x.webp', 'whats-new/a.php'] as $bad) {
            $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), $this->payload([$this->slide(['image' => $bad])]))
                ->assertSessionHasErrors('highlights.0.image');
        }
        $this->assertNull($v->fresh()->highlights);
    }

    public function test_unknown_route_name_is_rejected(): void
    {
        $v = $this->release();

        $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), $this->payload([$this->slide(['route' => 'no.such.route'])]))
            ->assertSessionHasErrors('highlights.0.route');
    }

    public function test_route_that_needs_parameters_is_rejected(): void
    {
        $v = $this->release();

        // app-versions.update requires {appVersion}: "Show me" could never build a URL for it.
        $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), $this->payload([$this->slide(['route' => 'app-versions.update'])]))
            ->assertSessionHasErrors('highlights.0.route');
    }

    public function test_non_admin_gets_403(): void
    {
        $v = $this->release();

        $this->actingAs(User::factory()->create())->patch(route('app-versions.update', $v->id), $this->payload([$this->slide()]))
            ->assertForbidden();
    }

    public function test_more_than_eight_slides_rejected(): void
    {
        $v = $this->release();

        $this->actingAs($this->admin())->patch(route('app-versions.update', $v->id), $this->payload(array_fill(0, 9, $this->slide())))
            ->assertSessionHasErrors('highlights');
    }
}
