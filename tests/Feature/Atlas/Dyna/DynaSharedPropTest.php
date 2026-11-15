<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DynaSharedPropTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_tell_the_layout_whether_dyna_is_available(): void
    {
        $staff = User::factory()->create();
        $props = $this->actingAs($staff)->get(route('dashboard'))->viewData('page')['props'];
        $this->assertSame(['allowed' => false], $props['dyna']);

        DynaAccessOverride::create(['user_id' => $staff->id, 'mode' => 'allow']);
        $props = $this->actingAs($staff->fresh())->get(route('dashboard'))->viewData('page')['props'];
        $this->assertTrue($props['dyna']['allowed']);
        $this->assertFalse($props['dyna']['voice_enabled']);
        $this->assertSame('tap', $props['dyna']['confirm_mode']);
        $this->assertTrue($props['dyna']['streaming']);
        $this->assertContains('How do I file a leave application?', $props['dyna']['suggested']);
    }

    public function test_guests_get_nothing(): void
    {
        $props = $this->get(route('login'))->viewData('page')['props'];

        $this->assertSame(['allowed' => false], $props['dyna']);
    }
}
