<?php

namespace Tests\Feature\Status;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatusRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_redirects_to_the_independent_page_without_signing_in(): void
    {
        config(['services.status.public_url' => 'https://status.example.test']);

        $this->get('/status')->assertRedirect('https://status.example.test');
        $this->assertSame('/status', route('status.public', [], false));
    }

    public function test_the_redirect_is_temporary_so_the_address_can_change_later(): void
    {
        config(['services.status.public_url' => 'https://status.example.test']);

        $this->get('/status')->assertStatus(302);
    }

    public function test_the_login_page_gets_the_status_page_address(): void
    {
        config(['services.status.public_url' => 'https://status.example.test']);

        $this->get('/login')->assertInertia(fn ($page) => $page->component('Auth/Login')->where('statusPageUrl', 'https://status.example.test'));
    }
}
