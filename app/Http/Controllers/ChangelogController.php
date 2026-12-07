<?php

namespace App\Http\Controllers;

use App\Models\AppVersion;
use App\Services\AppVersionHighlights;
use Inertia\Inertia;
use Inertia\Response;

class ChangelogController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Changelog/Index', [
            'versions' => $this->versions(),
        ]);
    }

    public function print(): Response
    {
        return Inertia::render('Changelog/Print', [
            'versions' => $this->versions(),
        ]);
    }

    private function versions(): array
    {
        $user = request()->user();

        return AppVersion::where('is_visible', true)
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(fn (AppVersion $v) => [
                'version' => $v->version,
                'date' => $v->date->format('Y-m-d'),
                'remarks' => $v->remarks,
                'changes' => $v->changes,
                'highlights' => AppVersionHighlights::forUser($v->highlights, $user),
                'is_current' => $v->is_current,
            ])
            ->values()
            ->toArray();
    }
}
