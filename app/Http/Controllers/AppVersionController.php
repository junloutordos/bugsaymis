<?php

namespace App\Http\Controllers;

use App\Models\AppVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

class AppVersionController extends Controller
{
    /**
     * Versions are created automatically by CI (app:version-sync reading the
     * baked-in version.json) — admins can only polish the generated text.
     */
    public function update(Request $request, AppVersion $appVersion)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $validated = $request->validate([
            'remarks'                => 'required|string|max:500',
            'changes'                => 'nullable|array',
            'changes.features'       => 'nullable|array',
            'changes.features.*'     => 'string|max:300',
            'changes.fixes'          => 'nullable|array',
            'changes.fixes.*'        => 'string|max:300',
            'changes.improvements'   => 'nullable|array',
            'changes.improvements.*' => 'string|max:300',
            'highlights'             => 'nullable|array|max:8',
            'highlights.*.type'      => ['nullable', Rule::in(['image'])],
            'highlights.*.title'     => 'required|string|max:80',
            'highlights.*.body'      => 'nullable|string|max:300',
            // Static files committed under public/whats-new/<version>/ — no traversal, no external URLs.
            'highlights.*.image'     => ['required', 'string', 'max:200', 'regex:#^(/?whats-new/)[A-Za-z0-9._/-]+\.(webp|png|jpe?g)$#i', 'not_regex:#\.\.#'],
            'highlights.*.alt'       => 'nullable|string|max:160',
            'highlights.*.permission' => 'nullable|string|max:100',
            'highlights.*.route'     => ['nullable', 'string', 'max:100', function ($attr, $value, $fail) {
                $route = Route::getRoutes()->getByName($value);
                if (! $route) {
                    $fail('Unknown route name.');
                } elseif (array_diff($route->parameterNames(), array_keys($route->getOptionalParameterNames()))) {
                    $fail('That route needs parameters, so "Show me" cannot link to it.');
                }
            }],
            'highlights.*.anchor'    => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9-]+$/'],
            'highlights.*.cta'       => 'nullable|string|max:30',
        ]);

        // The edit form only knows the three bullet lists. A release's Preview notice is curated at release time
        // and is not editable here, so carry the stored one over instead of silently erasing it.
        $changes = $validated['changes'] ?? null;
        if ($changes !== null && isset($appVersion->changes['preview'])) {
            $changes['preview'] = $appVersion->changes['preview'];
        }

        $update = ['remarks' => $validated['remarks'], 'changes' => $changes];
        // Only touch the slides when the form actually sent them.
        if ($request->has('highlights')) {
            $update['highlights'] = collect($validated['highlights'] ?? [])
                ->map(fn ($h) => array_merge($h, ['type' => 'image']))->values()->all();
        }
        $appVersion->update($update);

        Cache::forget('app.version');

        return back()->with('success', 'Version ' . $appVersion->version . ' updated.');
    }
}
