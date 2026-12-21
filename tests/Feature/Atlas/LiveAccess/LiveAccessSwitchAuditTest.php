<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\AuditLog;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiveAccessSwitchAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_turning_collection_on_and_off_leaves_an_audit_trail(): void
    {
        $this->artisan('atlas:live-access', ['feature' => 'collect', 'state' => 'on'])->assertSuccessful();
        $this->artisan('atlas:live-access', ['feature' => 'collect', 'state' => 'off'])->assertSuccessful();

        $rows = AuditLog::where('action', 'watchtower.live_access.switched')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertEquals(['key' => 'watchtower.live_access_collect', 'on' => false], $rows[0]->old_values);
        $this->assertEquals(['key' => 'watchtower.live_access_collect', 'on' => true], $rows[0]->new_values);
        $this->assertEquals(['key' => 'watchtower.live_access_collect', 'on' => false], $rows[1]->new_values);
        $this->assertFalse((bool) SystemSetting::find('watchtower.live_access_collect')->value);
    }
}
