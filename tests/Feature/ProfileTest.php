<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk();
    }

    public function test_nickname_can_be_saved_and_cleared(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patch('/profile', [
                'name' => $user->name,
                'nickname' => 'Jun',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('Jun', $user->refresh()->nickname);

        $this->actingAs($user)
            ->patch('/profile', [
                'name' => $user->name,
                'nickname' => '',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($user->refresh()->nickname);
    }

    public function test_nominal_titles_can_be_saved_and_cleared(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patch('/profile', [
                'name' => $user->name,
                'prenominal_title' => 'Dr.',
                'postnominal_title' => 'Ph.D.',
            ])
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame('Dr.', $user->prenominal_title);
        $this->assertSame('Ph.D.', $user->postnominal_title);

        $this->actingAs($user)
            ->patch('/profile', [
                'name' => $user->name,
                'prenominal_title' => '',
                'postnominal_title' => '',
            ])
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertNull($user->prenominal_title);
        $this->assertNull($user->postnominal_title);
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $original = $user->email;
        $user->refresh();

        $this->assertSame('Test User', $user->name);
        // The sign-in email is managed by the account, not by this form.
        $this->assertSame($original, $user->email);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_users_cannot_delete_their_own_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->delete('/profile', ['password' => 'password'])
            ->assertStatus(405);

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh());
    }
}
