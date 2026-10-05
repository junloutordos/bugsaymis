<?php

namespace App\Http\Controllers;

use App\Services\HelpCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HelpCenterController extends Controller
{
    public function __construct(private HelpCenterService $help) {}

    public function index(Request $request): Response
    {
        $showAll = $request->boolean('all');

        return Inertia::render('Docs/Index', [
            'tree'    => $this->help->tree($request->user(), $showAll),
            'showAll' => $showAll,
            'total'   => count($this->help->all()),
        ]);
    }

    public function show(Request $request, string $slug): Response
    {
        $module = $this->help->find($slug);
        abort_if(! $module, 404);

        $showAll = $request->boolean('all');
        $user = $request->user();

        return Inertia::render('Docs/Show', [
            'article' => $this->help->article($user, $module),
            // A restricted article opened by link still needs its own rail entry.
            'tree'    => $this->help->tree($user, $showAll || ! $this->help->canAccess($user, $module)),
            'showAll' => $showAll,
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $q = (string) $request->query('q', '');

        return response()->json([
            'results' => mb_strlen(trim($q)) >= 2
                ? $this->help->search($request->user(), $q, $request->boolean('all'))
                : [],
        ]);
    }
}
