<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\ReportFavorite;
use App\Models\ReportRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportExportService;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportRunner;
use App\Services\Reports\ReportScope;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ReportCenterController extends Controller
{
    public function __construct(
        private ReportRegistry $registry,
        private ReportRunner $runner,
        private ReportExportService $exports,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();

        $recent = ReportRun::where('user_id', $user->id)->where('format', 'view')
            ->latest('id')->limit(30)->pluck('report_key')->unique()->take(6)->values()->all();

        return Inertia::render('Reports/Index', [
            'categories' => collect(ReportCategory::all())->map(fn ($c, $key) => ['key' => $key, 'label' => $c['label']])->values(),
            'reports'    => collect($this->registry->visibleTo($user))->map(fn ($d) => $this->card($d))->values(),
            'favorites'  => ReportFavorite::where('user_id', $user->id)->pluck('report_key')->all(),
            'recent'     => $recent,
        ]);
    }

    public function show(Request $request, string $key)
    {
        $user = $request->user();
        $definition = $this->resolve($user, $key);

        $filterErrors = (object) [];
        try {
            $filters = $this->runner->filtersFor($definition, $request->query());
        } catch (ValidationException $e) {
            $filters = $this->runner->filtersFor($definition, []);
            $filterErrors = $e->errors();
        }

        $result = $this->runner->run($definition, $filters, $user);
        $this->recordRun($user, $definition, $filters, 'view', $result->rows->count());

        $allowed = ReportScope::divisionIds($user);

        return Inertia::render('Reports/Show', [
            'report'       => $this->card($definition) + [
                'usesDateRange' => $definition->usesDateRange(),
                'filters'       => $definition->filters(),
            ],
            'filters'      => $filters,
            'filterErrors' => $filterErrors,
            'result'       => $result->toArray(),
            'divisions'    => Division::query()->where('status', 'active')
                ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
                ->orderBy('division_name')->get(['id', 'division_name', 'acronym']),
            'isFavorite'   => ReportFavorite::where('user_id', $user->id)->where('report_key', $key)->exists(),
            'canExport'    => $user->hasPermission('reports.export'),
        ]);
    }

    public function export(Request $request, string $key, string $format)
    {
        $user = $request->user();
        $definition = $this->resolve($user, $key);
        abort_unless($user->hasPermission('reports.export'), 403);

        $filters = $this->runner->filtersFor($definition, $request->query());
        $result = $this->runner->run($definition, $filters, $user);

        AuditLogger::log([
            'action'         => 'report.exported',
            'auditable_type' => 'Report',
            'new_values'     => ['report' => $key, 'format' => $format, 'filters' => $filters, 'row_count' => $result->rows->count()],
        ]);
        $this->recordRun($user, $definition, $filters, $format, $result->rows->count());

        return $this->exports->{$format}($definition, $result, $filters, $user);
    }

    public function favorite(Request $request, string $key)
    {
        $user = $request->user();
        $this->resolve($user, $key);

        $existing = ReportFavorite::where('user_id', $user->id)->where('report_key', $key);
        if ($existing->exists()) {
            $existing->delete();
        } else {
            ReportFavorite::create(['user_id' => $user->id, 'report_key' => $key]);
        }

        return back();
    }

    private function resolve(User $user, string $key): ReportDefinition
    {
        $definition = $this->registry->find($key);
        abort_if($definition === null, 404);
        abort_unless($user->hasPermission($definition->permission()), 403);

        return $definition;
    }

    private function card(ReportDefinition $definition): array
    {
        return [
            'key'            => $definition->key(),
            'title'          => $definition->title(),
            'description'    => $definition->description(),
            'category'       => $definition->category(),
            'category_label' => ReportCategory::all()[$definition->category()]['label'],
        ];
    }

    private function recordRun(User $user, ReportDefinition $definition, array $filters, string $format, int $rows): void
    {
        ReportRun::create([
            'user_id'    => $user->id,
            'report_key' => $definition->key(),
            'filters'    => $filters,
            'format'     => $format,
            'row_count'  => $rows,
        ]);
    }
}
