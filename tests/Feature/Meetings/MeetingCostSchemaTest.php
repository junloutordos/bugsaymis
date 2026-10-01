<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingCostSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_row_is_created_with_the_approved_defaults(): void
    {
        $s = MeetingSetting::current();

        $this->assertSame(3000, $s->campus_monthly_minutes);
        $this->assertSame(600, $s->user_monthly_minutes);
        $this->assertSame(180, $s->per_meeting_max_minutes);
        $this->assertSame(60, $s->auto_transcribe_max_minutes);
        $this->assertSame(14, $s->pending_purge_days);
        $this->assertSame(15, $s->idle_minutes);
        $this->assertSame(1, MeetingSetting::count());
        $this->assertSame(1, MeetingSetting::current()->id);   // second call reuses the row
        $this->assertSame(1, MeetingSetting::count());
    }

    public function test_meeting_has_the_ledger_and_archive_columns(): void
    {
        $this->assertSame('pending', Meeting::STATUS_PENDING);
        $m = new Meeting(['archived_at' => now()]);
        $this->assertTrue($m->isArchived());
        $this->assertFalse((new Meeting())->isArchived());
        $this->assertSame(240, config('meetings.hard_max_minutes'));
    }

    public function test_permissions_and_secretary_role_are_created_with_default_grants(): void
    {
        foreach (['meetings.record', 'meetings.usage.view', 'meetings.settings.manage'] as $p) {
            $this->assertNotNull(Permission::where('name', $p)->first(), $p);
        }
        $secretary = Role::where('name', 'Secretary')->first();
        $this->assertNotNull($secretary);
        $this->assertTrue($secretary->permissions()->where('name', 'meetings.record')->exists());
        $this->assertFalse($secretary->permissions()->where('name', 'meetings.settings.manage')->exists());
    }
}
