<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingRecordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_meeting_schema_and_relations_exist(): void
    {
        $organizer = User::factory()->create();
        $guest = User::factory()->create();

        $meeting = Meeting::create([
            'organizer_id' => $organizer->id,
            'title' => 'Faculty Assembly',
            'status' => Meeting::STATUS_RECORDING,
            'started_at' => now(),
            'speaker_names' => ['spk_0' => 'Dir. Reyes'],
        ]);
        $meeting->participants()->create(['user_id' => $guest->id]);

        $this->assertSame([$guest->id], $meeting->attendees()->pluck('users.id')->all());
        $this->assertSame('Dir. Reyes', $meeting->speakerLabel('spk_0'));
        $this->assertSame('Speaker 2', $meeting->speakerLabel('spk_1'));
        $this->assertTrue(Meeting::visibleTo($guest)->whereKey($meeting->id)->exists());
        $this->assertFalse(Meeting::visibleTo(User::factory()->create())->whereKey($meeting->id)->exists());
    }
}
