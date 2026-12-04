<?php

namespace Tests\Unit;

use App\Mail\Support\EmailArt;
use Tests\TestCase;

class EmailArtTest extends TestCase
{
    public function test_heading_picks_the_illustration(): void
    {
        $cases = [
            'Gate Pass — Approval Needed' => 'approval',
            'Gate Pass Cancellation — Approval Needed' => 'approval',
            'Your request was declined' => 'declined',
            'Vehicle Request Approved' => 'approved',
            'Your verification code' => 'security',
            'SOS Alert' => 'alert',
            'Reminder: forms due soon' => 'reminder',
            'Campus Announcement' => 'announcement',
            'Hazard Statement' => 'document',
        ];

        foreach ($cases as $heading => $art) {
            $this->assertSame($art, EmailArt::for($heading), $heading);
        }
    }

    public function test_template_override_wins_and_unknown_names_are_ignored(): void
    {
        $this->assertSame('reminder', EmailArt::for('Vehicle Request Approved', 'reminder'));
        $this->assertSame('approved', EmailArt::for('Vehicle Request Approved', '../../secret'));
    }

    public function test_every_illustration_exists(): void
    {
        foreach (['logo', 'approval', 'approved', 'declined', 'reminder', 'security', 'alert', 'announcement', 'document'] as $name) {
            $this->assertFileExists(public_path("images/email/{$name}.png"));
        }
    }
}
