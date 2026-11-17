<?php

namespace Tests\Feature\Mfa;

use App\Mail\MfaReminderMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The two-step sign-in tutorial video is offered on the setup guide and in the reminder email. */
class VideoGuideLinkTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    public function test_the_tutorial_video_link_defaults_to_the_published_unlisted_video(): void
    {
        $this->assertSame('https://youtu.be/gvLjbx1CBjc', config('mfa.video_url'));
    }

    public function test_the_setup_guide_receives_the_video_link(): void
    {
        $this->actingAs($this->employee())->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->component('Mfa/Guide')->where('videoUrl', 'https://youtu.be/gvLjbx1CBjc'));
    }

    public function test_the_guide_hides_the_video_card_when_no_link_is_configured(): void
    {
        config(['mfa.video_url' => null]);

        $this->actingAs($this->employee())->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('videoUrl', null));
    }

    public function test_the_reminder_email_links_to_the_video(): void
    {
        $html = (new MfaReminderMail($this->employee()))->render();

        $this->assertStringContainsString('href="https://youtu.be/gvLjbx1CBjc"', $html);
        $this->assertStringContainsString('video', strtolower($html));
    }

    public function test_the_reminder_email_has_no_video_link_when_none_is_configured(): void
    {
        config(['mfa.video_url' => null]);

        $html = (new MfaReminderMail($this->employee()))->render();

        $this->assertStringNotContainsString('youtu', $html);
        $this->assertStringNotContainsString('video guide', strtolower($html));
    }
}
