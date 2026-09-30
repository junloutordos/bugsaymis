<?php

namespace App\Http\Controllers;

use App\Models\AppVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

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
        ]);

        // The edit form only knows the three bullet lists. A release's Preview notice is curated at release time
        // and is not editable here, so carry the stored one over instead of silently erasing it.
        $changes = $validated['changes'] ?? null;
        if ($changes !== null && isset($appVersion->changes['preview'])) {
            $changes['preview'] = $appVersion->changes['preview'];
        }

        $appVersion->update([
            'remarks' => $validated['remarks'],
            'changes' => $changes,
        ]);

        Cache::forget('app.version');

        return back()->with('success', 'Version ' . $appVersion->version . ' updated.');
    }
}
