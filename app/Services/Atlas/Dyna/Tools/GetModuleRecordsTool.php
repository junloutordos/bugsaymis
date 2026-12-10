<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaRouteGuard;
use App\Services\Atlas\Dyna\DynaScope;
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

    public function __construct(private readonly ModuleLookupCatalog $catalog, private readonly DynaRouteGuard $guard, private readonly DynaScope $scopes) {}

    public function name(): string { return 'get_module_records'; }

    public function description(): string
    {
        $mods = collect($this->catalog->all())->map(fn ($a, $k) => "{$k} ({$a['label']}".(in_array('shared', $a['modes'], true) ? ', also shared' : (in_array('all_only', $a['modes'], true) ? ', Administrator and OCD only' : '')).')')->implode('; ');

        return 'Looks up records in an Atlas module, read-only, limited to what the user\'s role may see: the whole campus for the '
             . 'Administrator and OCD, the division for a Division Chief or the CID Chief, otherwise the user\'s own records. Newest first, '
             . 'with status. Pass scope "mine" to narrow to only the user\'s own records, or "shared" for the campus-wide list of modules that have one. Filter by status or a search word. '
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

        $allOnly = in_array('all_only', $a['modes'], true);
        if ($allOnly) {
            if ($this->scopes->level($user) !== DynaScope::ALL) {
                return ['error' => "I can't read that module's data for your role yet. Open the module, or I can explain how it works."];
            }
            $a['modes'] = ['shared']; // no personal owner: the whole table, only ever for the Administrator and OCD
        }

        $asked = $input['scope'] ?? null;
        $hasMine = in_array('mine', $a['modes'], true);
        $hasShared = in_array('shared', $a['modes'], true);
        if (($asked === 'shared' && ! $hasShared) || ($asked === 'mine' && ! $hasMine)) {
            return ['error' => $asked === 'shared' ? 'That module can only be looked up for your own records.' : 'That module only has a shared list, not personal records.'];
        }
        // Default is the widest view the person's role allows; "mine" narrows it, "shared" asks for the campus-wide list.
        $scope = $asked ?? ($hasMine ? 'widest' : 'shared');

        $cols = Schema::getColumnListing($a['table']);
        $first = fn (array $c) => collect($c)->first(fn ($x) => in_array($x, $cols, true));
        [$ref, $title] = [$first(self::REFERENCE), $first(self::TITLE)];
        $hasStatus = in_array('status', $cols, true);
        $dateCol = in_array('created_at', $cols, true) ? 'created_at' : null;

        $permission = $a['all_permission'] ?? null;
        $base = DB::table($a['table'])->when(! empty($a['where']), fn ($q) => $q->where($a['where']));
        $level = DynaScope::OWN;
        $showingFor = $scope === 'shared' ? 'the campus' : 'your own records';
        if ($scope === 'mine') {
            $base->where($a['owner'], $user->id);
        } elseif ($scope === 'widest') {
            $this->scopes->applyToOwner($base, $user, $a['owner'], $permission);
            $level = $this->scopes->level($user, $permission);
            $showingFor = $this->scopes->label($user, $permission);
        }

        $q = (clone $base)
            ->when($hasStatus && ! empty($input['status']), fn ($q) => $q->where('status', (string) $input['status']))
            ->when(! empty($input['search']) && ($ref || $title), function ($q) use ($input, $ref, $title) {
                $like = '%'.addcslashes(trim((string) $input['search']), '\\%_').'%';
                $q->where(fn ($w) => collect([$ref, $title])->filter()->each(fn ($c) => $w->orWhere($c, 'like', $like)));
            });

        $total = (clone $q)->count();
        if ($total === 0) {
            return ['total' => 0, 'module' => $a['label'], 'showing_for' => $showingFor, 'note' => "No {$a['label']} records match for {$showingFor}."];
        }

        $sensitive = app(\App\Services\Atlas\Dyna\DynaSensitiveRecords::class);
        if ($sensitive->withholdsModule($key)) {
            return [
                'module' => $a['label'],
                'showing_for' => $showingFor,
                'total' => $total,
                'count_by_status' => $hasStatus ? (clone $base)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all() : null,
                'withheld' => $sensitive->notice([$a['label']]),
            ];
        }

        $wide = $scope === 'widest' && $level !== DynaScope::OWN && ! empty($a['owner']);
        $page = (clone $q)->orderByDesc($dateCol ?? 'id')->limit(self::LIMIT)->get();
        $names = $wide ? User::whereIn('id', $page->pluck($a['owner'])->filter()->unique())->pluck('name', 'id') : collect();

        $rows = $page->map(fn ($r) => array_filter([
            'reference' => $ref ? (string) ($r->{$ref} ?? '') : null,
            'who' => $wide ? (string) ($names[$r->{$a['owner']}] ?? '—') : null,
            'about' => (string) ($r->{$title ?? 'id'} ?? ''),
            'status' => $hasStatus ? str_replace('_', ' ', (string) ($r->status ?? '')) : null,
            'date' => $dateCol && ! empty($r->{$dateCol}) ? substr((string) $r->{$dateCol}, 0, 10) : null,
        ], fn ($v) => $v !== null))->all();

        $columns = array_values(array_filter([
            $ref ? ['key' => 'reference', 'label' => 'Reference'] : null,
            $wide ? ['key' => 'who', 'label' => 'Person'] : null,
            ['key' => 'about', 'label' => ucfirst($title ? str_replace('_', ' ', $title) : 'Record')],
            $hasStatus ? ['key' => 'status', 'label' => 'Status'] : null,
            $dateCol ? ['key' => 'date', 'label' => 'Date', 'format' => 'date'] : null,
        ]));

        return [
            'module' => $a['label'],
            'showing_for' => $showingFor,
            'total' => $total,
            'count_by_status' => $hasStatus ? (clone $base)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all() : null,
            'showing' => count($rows),
            'ui' => [$this->tableCard($a['label'].' ('.$showingFor.')', $columns, $rows, null, 'Newest first. Open the module for the full record.', $key)],
        ];
    }
}
