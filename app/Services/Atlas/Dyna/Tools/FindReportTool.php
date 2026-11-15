<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaReportCatalog;

/** Finds the report, export, print or PDF the person needs and shows buttons for the formats they may open. */
class FindReportTool implements DynaTool
{
    public function __construct(private readonly DynaReportCatalog $catalog) {}

    public function name(): string { return 'find_report'; }

    public function description(): string
    {
        return 'Finds Atlas reports, exports, prints and PDFs by what the user describes (for example "overtime", "leave credits ledger", '
             . '"DTR summary", "faculty load") and shows buttons to open the report page or download PDF, Excel, CSV or print it. Only '
             . 'reports the user\'s role can open are returned. Pass `filters` (month as YYYY-MM, year, from, to as YYYY-MM-DD, or '
             . 'division_id) when the user named a period or division: they are added to the links. Use it when the user asks to '
             . '"generate", "print", "download" or "export" a report.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['query'],
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'What report the user wants, in their words.'],
                'filters' => ['type' => 'object', 'description' => 'Optional query-string filters, for example {"month":"2026-11","division_id":2}.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            return ['error' => 'Tell me which report you want.'];
        }

        $filters = is_array($input['filters'] ?? null) ? $input['filters'] : [];
        $found = $this->catalog->search($user, $query, $filters);

        if (! $found) {
            return ['note' => "I couldn't find a report matching that for your role. Try other words (the module or what the report shows), or open the module's own Reports page."];
        }

        $cards = array_map(function ($g) use ($filters) {
            $hasPage = in_array('open', array_column($g['actions'], 'kind'), true);

            return array_filter([
                'type' => 'report',
                'title' => $g['title'],
                'description' => 'Opens in Atlas with your access. Downloads and prints open in a new tab.',
                'scope' => $filters ? 'Filters: '.collect($filters)->filter(fn ($v, $k) => is_scalar($v))->map(fn ($v, $k) => "{$k} {$v}")->implode(', ') : null,
                'actions' => $g['actions'],
                'needs' => $hasPage && count($g['actions']) > 1 ? 'Set or confirm the period and filters on the report page, then download.' : null,
            ], fn ($v) => $v !== null);
        }, $found);

        return [
            'matches' => array_map(fn ($g) => ['title' => $g['title'], 'formats' => array_column($g['actions'], 'kind')], $found),
            'ui' => $cards,
        ];
    }
}
