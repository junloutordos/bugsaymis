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
}
