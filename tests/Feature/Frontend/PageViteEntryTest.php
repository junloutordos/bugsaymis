<?php

namespace Tests\Feature\Frontend;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A full page load asks Vite for the page's own file. The bundler can fold a page into a shared
 * chunk, leaving it out of the manifest; that must not turn every refresh of the page into a 500.
 */
class PageViteEntryTest extends TestCase
{
    private string $public;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withVite();

        $this->public = sys_get_temp_dir().'/vite-entry-'.uniqid();
        File::ensureDirectoryExists($this->public.'/build');
        File::put($this->public.'/build/manifest.json', json_encode([
            'resources/js/app.js' => ['file' => 'assets/app-test.js', 'src' => 'resources/js/app.js', 'isEntry' => true],
            'resources/js/Pages/Listed.vue' => ['file' => 'assets/Listed-test.js', 'src' => 'resources/js/Pages/Listed.vue', 'isDynamicEntry' => true],
        ]));
        $this->app->usePublicPath($this->public);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->public);
        parent::tearDown();
    }

    private function html(string $component): string
    {
        return view('app', ['page' => ['component' => $component, 'props' => [], 'url' => '/', 'version' => '']])->render();
    }

    public function test_a_page_listed_in_the_manifest_is_loaded_with_the_document(): void
    {
        $this->assertStringContainsString('assets/Listed-test.js', $this->html('Listed'));
    }

    public function test_a_page_missing_from_the_manifest_still_renders(): void
    {
        $this->assertStringContainsString('assets/app-test.js', $this->html('Atlas/WatchTower'));
    }
}
