<?php

namespace App\Http\Controllers\IHeat;

use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\IHeat\Rubric;
use App\Services\IHeat\IHeatWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** HR: assessment cycles and the (versioned) rubric. */
class AdminController extends IHeatController
{
    public function __construct(private IHeatWorkflowService $flow) {}

    public function index()
    {
        $counts = Assessment::selectRaw('cycle_id, status, count(*) as n')->groupBy('cycle_id', 'status')->get()->groupBy('cycle_id');
        $rubric = Rubric::latestVersion();

        return Inertia::render('IHeat/Admin', [
            'abilities' => $this->abilities(),
            'cycles'    => Cycle::with('rubric:id,version')->orderByDesc('opens_on')->orderByDesc('id')->get()->map(fn (Cycle $c) => [
                'id' => $c->id, 'name' => $c->name, 'open' => $c->isOpen(),
                'opens_on' => $c->opens_on->toDateString(), 'closes_on' => $c->closes_on->toDateString(),
                'rubric_version' => $c->rubric->version,
                'counts' => ($counts[$c->id] ?? collect())->pluck('n', 'status')->all(),
                'total' => ($counts[$c->id] ?? collect())->sum('n'),
            ])->values(),
            'rubric'    => [
                'version' => $rubric->version, 'weights' => $rubric->data['weights'],
                'a' => $rubric->data['a'], 'c' => $rubric->data['c'], 'd' => $rubric->data['d'],
            ],
            'versions'  => Rubric::orderByDesc('version')->get(['version', 'created_at'])->map(fn ($r) => ['version' => $r->version, 'at' => $r->created_at?->toIso8601String()]),
            'has_open'  => Cycle::where('status', Cycle::OPEN)->exists(),
        ]);
    }

    public function storeCycle(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'opens_on' => 'required|date', 'closes_on' => 'required|date']);

        return $this->respond($request, fn () => $this->flow->openCycle(Auth::user(), $data['name'], $data['opens_on'], $data['closes_on']), 'The cycle is open. Employees can start now.');
    }

    public function closeCycle(Request $request, Cycle $cycle)
    {
        return $this->respond($request, fn () => $this->flow->closeCycle($cycle, Auth::user()), 'The cycle is closed.');
    }

    public function updateRubric(Request $request)
    {
        $data = $request->validate([
            'weights'                => 'required|array',
            'weights.*'              => 'required|numeric',
            'texts'                  => 'nullable|array',
            'texts.*'                => 'array',
            'texts.*.*.score'        => 'required|integer|between:1,5',
            'texts.*.*.label'        => 'nullable|string|max:150',
            'texts.*.*.description'  => 'nullable|string|max:1500',
            'texts.*.*.examples'     => 'nullable|string|max:1000',
            'texts.*.*.interpretation' => 'nullable|string|max:500',
        ]);

        return $this->respond($request, fn () => $this->flow->saveRubric(Auth::user(), $data['weights'], $data['texts'] ?? []), 'Saved as a new rubric version. It applies to cycles opened from now on.');
    }
}
