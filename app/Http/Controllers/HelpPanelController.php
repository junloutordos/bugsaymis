<?php

namespace App\Http\Controllers;

use App\Models\HelpFeedback;
use App\Services\HelpCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** JSON endpoints behind the in-page "i" guide panel. */
class HelpPanelController extends Controller
{
    public function __construct(private HelpCenterService $help) {}

    /** Signed-in users: any article, same visibility rules as the Help Center page. */
    public function show(Request $request, string $slug): JsonResponse
    {
        $module = $this->help->find($slug);
        abort_if(! $module, 404);

        return response()->json($this->help->panel($request->user(), $module, $this->routeHint($request)));
    }

    /** Signed-out visitors, student-portal users and kiosks: only articles flagged public. */
    public function showPublic(Request $request, string $slug): JsonResponse
    {
        $module = $this->help->find($slug);
        abort_if(! $module || empty($module['public']), 404);

        return response()->json($this->help->panel(null, $module, $this->routeHint($request)));
    }

    public function feedback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug'       => ['required', 'string', 'max:100'],
            'rating'     => ['required', 'in:helpful,not_helpful'],
            'comment'    => ['nullable', 'string', 'max:500'],
            'route_name' => ['nullable', 'string', 'max:150'],
        ]);

        $module = $this->help->find($data['slug']);
        abort_if(! $module, 422, 'Unknown guide.');

        $user = $request->user();
        // Signed-out callers may only rate articles that are public.
        abort_if(! $user && empty($module['public']), 404);

        HelpFeedback::create([
            'article_slug' => $data['slug'],
            'rating'       => $data['rating'],
            'comment'      => filled($data['comment'] ?? null) ? trim($data['comment']) : null,
            'route_name'   => $data['route_name'] ?? null,
            'user_id'      => $user?->id,
            'context'      => $user ? 'staff' : 'public',
        ]);

        return response()->json(['ok' => true]);
    }

    /** The page the panel was opened from, so tours and the starting task match it. */
    private function routeHint(Request $request): ?string
    {
        $name = $request->query('page');

        return is_string($name) && preg_match('/^[a-z0-9._-]{1,150}$/i', $name) ? $name : null;
    }
}
