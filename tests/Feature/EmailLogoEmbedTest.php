<?php

namespace Tests\Feature;

use Illuminate\Mail\Mailable;
use Tests\TestCase;

class EmailLogoEmbedTest extends TestCase
{
    public function test_shared_email_layout_embeds_the_logo_instead_of_linking_a_remote_url(): void
    {
        $mailable = new class extends Mailable {
            public function build()
            {
                return $this->view('emails.layouts.base');
            }
        };

        $html = $mailable->render();

        $this->assertStringNotContainsString(
            'https://mis.crc.pshs.edu.ph/images/atlas-logo-full.png',
            $html,
            'Logo must not be a remote URL — clients block remote images by default.'
        );
        $this->assertStringContainsString('logo-img', $html);
    }
}
