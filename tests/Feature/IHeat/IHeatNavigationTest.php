<?php

namespace Tests\Feature\IHeat;

use App\Services\HelpCenterService;
use Tests\TestCase;

class IHeatNavigationTest extends TestCase
{
    public function test_the_sidebar_entry_points_at_a_real_route_and_has_a_help_article(): void
    {
        $nav = file_get_contents(resource_path('js/Layouts/navigation.js'));
        $this->assertStringContainsString('routeName: "iheat.*"', $nav);
        $this->assertStringContainsString("route('iheat.index')", $nav);
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('iheat.index'));

        $article = app(HelpCenterService::class)->all()['iheat'] ?? null;
        $this->assertNotNull($article);
        $this->assertContains('iheat.*', $article['routes']);
        $this->assertSame('iheat.index', $article['route']);
    }
}
