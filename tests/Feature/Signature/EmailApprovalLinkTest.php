<?php

namespace Tests\Feature\Signature;

use App\Models\DigitalSignature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailApprovalLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_an_email_approve_link_approves_and_signs_nothing(): void
    {
        $chief = User::factory()->create();
        $links = [
            URL::signedRoute('gatepass.approve', ['id' => 1, 'chief' => $chief->id]),
            URL::signedRoute('gatepass.ocd.approve', ['id' => 1, 'ocd' => $chief->id]),
        ];

        // Signed out: the link asks for a login first.
        foreach ($links as $link) {
            $this->get($link)->assertRedirect(route('login'));
        }

        // Signed in: it only opens the inbox, where the PIN or passkey is asked.
        foreach ($links as $link) {
            $this->actingAs($chief)->get($link)->assertRedirect(route('approvals.inbox'));
        }
        $this->assertSame(0, DigitalSignature::count());
    }
}
