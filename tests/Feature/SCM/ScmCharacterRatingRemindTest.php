<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecordCharacterSubmission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** SWR-2026-0006 — the adviser can nudge subject teachers who have not completed their Character Rating. */
class ScmCharacterRatingRemindTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;
    private ScmPacket $packet;
    private User $pendingTeacher;
    private User $doneTeacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($a);
        $done = $this->makeScmClassRecord('Math 1', [$a => 90]);
        $pending = $this->makeScmClassRecord('English', [$a => 88]);
        $this->doneTeacher = User::find($done->teacher_id);
        $this->pendingTeacher = User::find($pending->teacher_id);
        ClassRecordCharacterSubmission::create([
            'class_record_quarter_id' => ClassRecordQuarter::where('class_record_id', $done->id)->value('id'),
            'rater_id' => $this->doneTeacher->id, 'status' => 'complete',
        ]);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.character.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    public function test_only_pending_teachers_are_notified_and_only_once_a_day(): void
    {
        $url = route('scm.packets.ratings.remind', $this->packet);

        $this->actingAs($this->adviser)->postJson($url)->assertOk()->assertJsonPath('sent', 1)->assertJsonPath('pending', 1);
        $this->assertTrue(Cache::has("scm.character.remind.{$this->packet->id}.{$this->pendingTeacher->id}"));
        $this->assertFalse(Cache::has("scm.character.remind.{$this->packet->id}.{$this->doneTeacher->id}"));

        $this->actingAs($this->adviser)->postJson($url)->assertOk()->assertJsonPath('sent', 0);
    }

    public function test_someone_who_is_not_the_adviser_cannot_send_reminders(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.character.edit']);

        $this->actingAs($other)->postJson(route('scm.packets.ratings.remind', $this->packet))->assertForbidden();
    }
}
