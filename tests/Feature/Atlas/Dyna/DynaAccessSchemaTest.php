<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaSetting;
use App\Models\Atlas\DynaUserSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DynaAccessSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_exist_with_defaults(): void
    {
        $this->assertTrue(Schema::hasTable('dyna_access_overrides'));
        $this->assertTrue(Schema::hasColumns('dyna_access_overrides', ['user_id', 'mode', 'expires_at', 'note', 'granted_by']));
        $this->assertTrue(Schema::hasTable('dyna_user_settings'));
        $this->assertTrue(Schema::hasTable('dyna_settings'));

        $this->assertSame(30, DynaSetting::get('default_daily_cap'));
        $this->assertTrue(DynaSetting::get('enabled'));
        $this->assertFalse(DynaSetting::get('default_voice_enabled'));

        $user = User::factory()->create();
        $setting = DynaUserSetting::create(['user_id' => $user->id])->refresh();
        $this->assertSame('tap', $setting->confirm_mode);
    }

    public function test_setting_put_overwrites_and_get_falls_back_to_default(): void
    {
        DynaSetting::put('default_daily_cap', 5);
        $this->assertSame(5, DynaSetting::get('default_daily_cap'));
        $this->assertSame('x', DynaSetting::get('missing_key', 'x'));
    }
}
