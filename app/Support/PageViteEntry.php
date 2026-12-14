<?php

namespace App\Support;

use Illuminate\Support\Facades\Vite;

/**
 * The page file the document asks Vite for, next to app.js. It is only a head start: app.js loads
 * the page anyway, so a page the manifest does not list is left out instead of failing the request.
 */
class PageViteEntry
{
    public static function for(?string $component): ?string
    {
        if (! $component) {
            return null;
        }

        $entry = "resources/js/Pages/{$component}.vue";
        if (Vite::isRunningHot()) {
            return $entry;
        }

        $manifest = public_path('build/manifest.json');

        // No manifest at all is a broken build; let Vite report that itself.
        return ! is_file($manifest) || isset(json_decode(file_get_contents($manifest), true)[$entry]) ? $entry : null;
    }
}
