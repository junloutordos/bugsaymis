<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaRouteGuard;
use App\Services\Atlas\Dyna\ModuleLookups\ModuleLookupCatalog;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** One safe, read-only lookup across the Atlas modules listed in ModuleLookupCatalog: your own records, or a shared campus list. */
class GetModuleRecordsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 20;
    private const REFERENCE = ['reference_no', 'request_no', 'control_no', 'dv_no', 'rfq_no', 'po_no', 'tracking_no', 'issuance_no', 'activity_no', 'number'];
    private const TITLE = ['title', 'subject', 'name', 'purpose', 'activity', 'activity_name', 'activity_title', 'program_name', 'item_name', 'event_title', 'description', 'label', 'version'];

    public function __construct(private readonly ModuleLookupCatalog $catalog, private readonly DynaRouteGuard $guard) {}

    public function name(): string { return 'get_module_records'; }

    public function description(): string
    {
        $mods = collect($this->catalog->all())->map(fn ($a, $k) => "{$k} ({$a['label']}".(in_array('shared', $a['modes'], true) ? ', also shared' : '').')')->implode('; ');

        return "Looks up records in an Atlas module, read-only. By default it lists the user's OWN records in that module, newest first, "
             . 'with status. Scope "shared" lists the campus-wide list for modules that have one. Filter by status or a search word. '
             . "Modules: {$mods}. If the module is not listed, say you cannot read that module's data yet and explain it instead.";
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['module'],
            'properties' => [
                'module' => ['type' => 'string', 'enum' => array_keys($this->catalog->all())],
                'scope' => ['type' => 'string', 'enum' => ['mine', 'shared']],
                'status' => ['type' => 'string'],
                'search' => ['type' => 'string'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $key = (string) ($input['module'] ?? '');
        $a = $this->catalog->all()[$key] ?? null;
        if (! $a || ! Schema::hasTable($a['table'])) {
            return ['error' => "I can't read that module's data yet."];
        }

        // A person who cannot open the module's own page gets nothing from it.
        if (! ($this->guard->check($user, $a['route'])['ok'] ?? false)) {
            return ['error' => "That module isn't available for your role."];
        }

        $scope = $input['scope'] ?? (in_array('mine', $a['modes'], true) ? 'mine' : 'shared');
        if (! in_array($scope, $a['modes'], true)) {
            return ['error' => $scope === 'shared' ? 'That module can only be looked up for your own records.' : 'That module only has a shared list, not personal records.'];
        }

        $cols = Schema::getColumnListing($a['table']);
        $first = fn (array $c) => collect($c)->first(fn ($x) => in_array($x, $cols, true));
        [$ref, $title] = [$first(self::REFERENCE), $first(self::TITLE)];
        $hasStatus = in_array('status', $cols, true);
        $dateCol = in_array('created_at', $cols, true) ? 'created_at' : null;

        $base = DB::table($a['table'])
            ->when($scope === 'mine', fn ($q) => $q->where($a['owner'], $user->id))
            ->when(! empty($a['where']), fn ($q) => $q->where($a['where']));

        $q = (clone $base)
            ->when($hasStatus && ! empty($input['status']), fn ($q) => $q->where('status', (string) $input['status']))
            ->when(! empty($input['search']) && ($ref || $title), function ($q) use ($input, $ref, $title) {
                $like = '%'.addcslashes(trim((string) $input['search']), '\\%_').'%';
                $q->where(fn ($w) => collect([$ref, $title])->filter()->each(fn ($c) => $w->orWhere($c, 'like', $like)));
            });

        $total = (clone $q)->count();
        if ($total === 0) {
            return ['total' => 0, 'module' => $a['label'], 'note' => $scope === 'mine' ? "You have no {$a['label']} records that match." : "No {$a['label']} records match."];
        }

        $rows = (clone $q)->orderByDesc($dateCol ?? 'id')->limit(self::LIMIT)->get()->map(fn ($r) => array_filter([
            'reference' => $ref ? (string) ($r->{$ref} ?? '') : null,
            'about' => (string) ($r->{$title ?? 'id'} ?? ''),
            'status' => $hasStatus ? str_replace('_', ' ', (string) ($r->status ?? '')) : null,
            'date' => $dateCol && ! empty($r->{$dateCol}) ? substr((string) $r->{$dateCol}, 0, 10) : null,
        ], fn ($v) => $v !== null))->all();

        $columns = array_values(array_filter([
            $ref ? ['key' => 'reference', 'label' => 'Reference'] : null,
            ['key' => 'about', 'label' => ucfirst($title ? str_replace('_', ' ', $title) : 'Record')],
            $hasStatus ? ['key' => 'status', 'label' => 'Status'] : null,
            $dateCol ? ['key' => 'date', 'label' => 'Date', 'format' => 'date'] : null,
        ]));

        return [
            'module' => $a['label'],
            'total' => $total,
            'count_by_status' => $hasStatus ? (clone $base)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all() : null,
            'showing' => count($rows),
            'ui' => [$this->tableCard($a['label'].($scope === 'mine' ? ' (yours)' : ''), $columns, $rows, null, 'Newest first. Open the module for the full record.', $key)],
        ];
    }
}
