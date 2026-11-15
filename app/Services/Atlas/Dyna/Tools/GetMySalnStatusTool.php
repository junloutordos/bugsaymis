<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\SALN\SalnRecord;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;

/** Where the person's own SALN filings stand. Status and dates only: never the declared assets, liabilities or relatives. */
class GetMySalnStatusTool implements DynaTool
{
    use BuildsCards;

    public function name(): string { return 'get_my_saln_status'; }

    public function description(): string
    {
        return "Shows the status of the user's OWN SALN filings by year (draft, submitted, approved, returned, filed) and when they "
             . 'were submitted. It never reveals what was declared. Filing and signing a SALN is done on the SALN page.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function execute(User $user, array $input): array
    {
        $records = SalnRecord::where('user_id', $user->id)->orderByDesc('year')->limit(10)->get();
        if ($records->isEmpty()) {
            return ['total' => 0, 'note' => 'You have no SALN on record yet. Start one on the SALN page.'];
        }

        $rows = $records->map(fn (SalnRecord $r) => [
            'year' => (string) $r->year,
            'status' => $r->status_label ?? ucfirst((string) $r->status),
            'submitted' => $r->submitted_at?->format('Y-m-d') ?? '—',
            'approved' => $r->approved_at?->format('Y-m-d') ?? '—',
        ])->all();

        return [
            'total' => $records->count(),
            'url' => route('saln.index'),
            'ui' => [$this->tableCard('My SALN', [
                ['key' => 'year', 'label' => 'Year'], ['key' => 'status', 'label' => 'Status'],
                ['key' => 'submitted', 'label' => 'Submitted', 'format' => 'date'], ['key' => 'approved', 'label' => 'Approved', 'format' => 'date'],
            ], $rows, null, 'Status only. Open the SALN page to edit or file.', 'my-saln')],
        ];
    }
}
