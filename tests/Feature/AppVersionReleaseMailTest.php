<?php

namespace Tests\Feature;

use App\Mail\AppVersionReleaseMail;
use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionReleaseMailTest extends TestCase
{
    use RefreshDatabase;

    private function makeVersion(): AppVersion
    {
        return AppVersion::create([
            'version' => '9.9.999',
            'date' => '2026-09-29',
            'remarks' => 'Redesigned the sign-in experience and shipped Registrar analytics.',
            'changes' => [
                'features' => ['Premium split-screen sign-in page.', 'Registrar map overlay.'],
                'fixes' => ['Fixed city-matching accuracy.'],
                'improvements' => [],
            ],
            'is_current' => true,
            'is_visible' => true,
        ]);
    }

    public function test_it_is_queued_onto_the_bulk_queue(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $this->assertContains(\Illuminate\Contracts\Queue\ShouldQueue::class, class_implements($mail));
        $this->assertEquals('bulk', $mail->queue);
    }

    public function test_subject_includes_the_version_number(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $built = $mail->build();

        $this->assertEquals('What\'s New in Atlas v9.9.999', $built->subject);
    }

    public function test_rendered_body_includes_greeting_remarks_and_every_change_item(): void
    {
        $user = User::factory()->create(['name' => 'Jane Dela Cruz']);
        $mail = new AppVersionReleaseMail($this->makeVersion(), $user);

        $html = $mail->render();

        $this->assertStringContainsString('Jane Dela Cruz', $html);
        $this->assertStringContainsString('Redesigned the sign-in experience', $html);
        $this->assertStringContainsString('Premium split-screen sign-in page.', $html);
        $this->assertStringContainsString('Registrar map overlay.', $html);
        $this->assertStringContainsString('Fixed city-matching accuracy.', $html);
        $this->assertStringContainsString('v9.9.999', $html);
        // Logo regression guard (Task 1) — this real Mailable also exercises the shared layout.
        $this->assertStringNotContainsString('https://mis.crc.pshs.edu.ph/images/atlas-logo-full.png', $html);
    }

    public function test_a_group_with_no_items_is_not_rendered(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $html = $mail->render();

        $this->assertStringNotContainsString('Improvements', $html);
    }
}
