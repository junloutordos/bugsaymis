<?php

namespace App\Http\Controllers\Policy;

use App\Http\Controllers\Controller;
use App\Models\Policy\PolicyDocument;
use App\Models\User;
use App\Services\Policy\PolicyContent;
use App\Services\Policy\PolicyPublisher;
use App\Services\Policy\PolicyReport;
use App\Services\Policy\PolicyService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;

class PolicyAdminController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(
        private PolicyService $policies,
        private PolicyContent $content,
        private PolicyReport $report,
    ) {}

    public function index()
    {
        $documents = PolicyDocument::with('versions')->get()->keyBy('key');

        $cards = collect(config('policies.documents'))->map(function (array $meta, string $key) use ($documents) {
            $document = $documents[$key];
            $latest = $document->versions->whereNull('withdrawn_at')->first();

            return [
                'key' => $key,
                'title' => $document->title,
                'summary' => $meta['summary'],
                'action' => $meta['action'],
                'version' => $latest?->version,
                'withdrawn' => ! $latest && $document->versions->isNotEmpty(),
                'published_at' => $latest?->published_at->toIso8601String(),
                'required_from' => $this->policies->published()[$key]['required_from'] ?? null,
                'blanks' => count($this->content->blanks($document->draft_body)),
                'unpublished_changes' => ! $latest || trim($latest->body) !== trim($document->draft_body),
            ];
        })->values();

        $progress = $this->policies->published()
            ? collect(['employee', 'student'])->map(function (string $audience) {
                $rows = $this->report->rows($audience);

                return ['audience' => $audience, 'total' => $rows->count(), 'done' => $rows->where('done', true)->count()];
            })
            : collect();

        return Inertia::render('Admin/Policies/Index', ['documents' => $cards, 'progress' => $progress]);
    }

    public function edit(PolicyDocument $document)
    {
        $versions = $document->versions;
        $names = User::whereIn('id', $versions->pluck('published_by')->merge($versions->pluck('withdrawn_by'))->filter())->pluck('name', 'id');
        $meta = $this->policies->published()[$document->key] ?? null;

        return Inertia::render('Admin/Policies/Edit', [
            'document' => [
                'key' => $document->key,
                'title' => $document->title,
                'summary' => config("policies.documents.{$document->key}.summary"),
                'action' => config("policies.documents.{$document->key}.action"),
                'draft_body' => $document->draft_body,
            ],
            'preview' => $this->content->html($document->draft_body),
            'blanks' => $this->content->blanks($document->draft_body),
            'today' => Carbon::now('Asia/Manila')->toDateString(),
            'effective' => $meta ? [
                'version' => $versions->firstWhere('id', $meta['latest_id'])->version,
                'required_from' => $meta['required_from'],
                'first_required_from' => $meta['first_required_from'],
            ] : null,
            'versions' => $versions->map(fn ($v) => [
                'id' => $v->id,
                'version' => $v->version,
                'published_at' => $v->published_at->toIso8601String(),
                'published_by' => $names[$v->published_by] ?? null,
                'withdrawn_at' => $v->withdrawn_at?->toIso8601String(),
                'withdrawn_by' => $names[$v->withdrawn_by] ?? null,
                'required_from' => $v->required_from?->toDateString(),
                'requires_reacceptance' => $v->requires_reacceptance,
                'html' => $this->content->html($v->body),
                'same_as_draft' => trim($v->body) === trim($document->draft_body),
            ]),
        ]);
    }

    public function update(Request $request, PolicyDocument $document)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'draft_body' => ['required', 'string', 'max:100000'],
        ]);

        $document->update($data + ['updated_by' => $request->user()->id]);

        return back()->with('success', 'Draft saved. Nobody sees it until you publish.');
    }

    public function preview(Request $request)
    {
        $body = $request->validate(['draft_body' => ['present', 'nullable', 'string', 'max:100000']])['draft_body'] ?? '';

        return response()->json(['html' => $this->content->html($body), 'blanks' => $this->content->blanks($body)]);
    }

    public function publish(Request $request, PolicyDocument $document, PolicyPublisher $publisher)
    {
        $data = $request->validate([
            'requires_reacceptance' => ['required', 'boolean'],
            'required_from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.Carbon::now('Asia/Manila')->toDateString()],
        ]);

        $version = $publisher->publish($document, $request->user(), $data['requires_reacceptance'], $data['required_from'] ?? null);

        return back()->with('success', "Version {$version->version} is now published.");
    }

    public function reschedule(Request $request, PolicyDocument $document, PolicyPublisher $publisher)
    {
        $data = $request->validate([
            'required_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.Carbon::now('Asia/Manila')->toDateString()],
        ]);

        $publisher->reschedule($document, $request->user(), $data['required_from']);

        return back()->with('success', 'The required date was changed.');
    }

    public function withdraw(Request $request, PolicyDocument $document, PolicyPublisher $publisher)
    {
        $publisher->withdraw($document, $request->user());

        return back()->with('success', "{$document->title} was withdrawn. Past responses are kept.");
    }

    public function compliance(Request $request)
    {
        $audience = $request->query('audience') === 'student' ? 'student' : 'employee';
        $status = in_array($request->query('status'), ['done', 'pending'], true) ? $request->query('status') : 'all';
        $search = trim((string) $request->query('search', ''));

        $rows = $this->report->rows($audience);
        $totals = ['all' => $rows->count(), 'done' => $rows->where('done', true)->count()];
        $totals['pending'] = $totals['all'] - $totals['done'];

        if ($status !== 'all') {
            $rows = $rows->where('done', $status === 'done');
        }
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['name'].' '.$r['identifier']), $needle));
        }

        $page = max(1, (int) $request->query('page', 1));
        $people = new LengthAwarePaginator(
            $rows->forPage($page, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return Inertia::render('Admin/Policies/Compliance', [
            'people' => $people,
            'totals' => $totals,
            'filters' => compact('audience', 'status', 'search'),
            'anythingPublished' => (bool) $this->policies->published(),
        ]);
    }

    public function export(Request $request)
    {
        $audience = $request->query('audience') === 'student' ? 'student' : 'employee';
        $rows = $this->report->rows($audience);
        $purposes = ['publicity', 'recognition', 'alumni', 'research'];
        // Spreadsheet programs run cells that start with these characters as formulas.
        $safe = fn (string $value) => preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;

        return response()->streamDownload(function () use ($rows, $purposes, $safe) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Name', 'Email or ID', 'Under 18', 'Agreed', 'Last answered', 'Publicity', 'Recognition', 'Alumni', 'Research'], escape: '');

            foreach ($rows as $row) {
                fputcsv($out, [
                    $safe($row['name']),
                    $safe($row['identifier']),
                    $row['minor'] ? 'Yes' : 'No',
                    $row['done'] ? 'Yes' : 'No',
                    $row['accepted_at'],
                    ...array_map(fn ($p) => array_key_exists($p, $row['choices']) ? ($row['choices'][$p] ? 'Yes' : 'No') : '', $purposes),
                ], escape: '');
            }
            fclose($out);
        }, "policy-agreement-{$audience}-".now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
