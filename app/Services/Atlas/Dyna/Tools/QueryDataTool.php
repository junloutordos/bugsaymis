<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaDataCatalog;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Facades\DB;

/**
 * A read-only structured query over any allowed table, for the Administrator and OCD. No raw SQL: the model names a table, columns,
 * filters, grouping and an aggregate, every name is checked against the live schema, and values are always bound.
 */
class QueryDataTool implements DynaTool
{
    use BuildsCards;

    private const MAX_ROWS = 50;
    private const OPS = ['=', '!=', '>', '>=', '<', '<=', 'like', 'in', 'between', 'is_null', 'not_null'];
    private const AGGREGATES = ['count', 'sum', 'avg', 'min', 'max'];

    public function __construct(private readonly DynaDataCatalog $catalog) {}

    public function name(): string { return 'query_data'; }

    public function description(): string
    {
        return 'For the Administrator and OCD: reads rows or aggregates from one Atlas table (find it first with describe_data). Give '
             . 'table, optional select (columns), filters [{column, op, value}] with op one of = != > >= < <= like in between is_null not_null, '
             . 'optional group_by (up to two columns), aggregate {fn: count|sum|avg|min|max, column}, order_by, direction and limit (max 50). '
             . 'Read-only; secret columns do not exist here. Always tell the user which table and filters you used.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'required' => ['table'], 'properties' => [
            'table' => ['type' => 'string'],
            'select' => ['type' => 'array', 'items' => ['type' => 'string']],
            'filters' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'column' => ['type' => 'string'], 'op' => ['type' => 'string', 'enum' => self::OPS], 'value' => [],
            ]]],
            'group_by' => ['type' => 'array', 'items' => ['type' => 'string']],
            'aggregate' => ['type' => 'object', 'properties' => ['fn' => ['type' => 'string', 'enum' => self::AGGREGATES], 'column' => ['type' => 'string']]],
            'order_by' => ['type' => 'string'],
            'direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
            'limit' => ['type' => 'integer'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        if (app(DynaScope::class)->level($user) !== DynaScope::ALL) {
            return ['error' => 'Reading any table is for the Administrator and OCD. Ask me about a specific module instead.'];
        }

        $table = (string) ($input['table'] ?? '');
        if (! $this->catalog->tableAllowed($table)) {
            return ['error' => "I can't read the table \"{$table}\". Use describe_data to find a readable one."];
        }
        if (app(\App\Services\Atlas\Dyna\DynaSensitiveRecords::class)->withholdsTable($table) && ! $this->isPlainTotal($input)) {
            return ['error' => 'This table holds health, guidance or discipline records, which are not shared with the assistant. '
                .'Only a count, optionally grouped by status, is available. Open the module to read the records.'];
        }
        $allowed = $this->catalog->columns($table);
        $ok = fn ($c) => is_string($c) && in_array($c, $allowed, true);

        $query = DB::table($table);

        foreach ((array) ($input['filters'] ?? []) as $f) {
            $col = $f['column'] ?? null;
            $op = $f['op'] ?? null;
            if (! $ok($col) || ! in_array($op, self::OPS, true)) {
                return ['error' => 'A filter used a column or operator that is not allowed.'];
            }
            $v = $f['value'] ?? null;
            switch ($op) {
                case 'is_null': $query->whereNull($col); break;
                case 'not_null': $query->whereNotNull($col); break;
                case 'in':
                    if (! is_array($v) || $v === [] || count($v) > 50) { return ['error' => 'An "in" filter needs a list of 1 to 50 values.']; }
                    $query->whereIn($col, array_map(fn ($x) => is_scalar($x) ? $x : null, $v)); break;
                case 'between':
                    if (! is_array($v) || count($v) !== 2) { return ['error' => 'A "between" filter needs exactly two values.']; }
                    $query->whereBetween($col, array_values($v)); break;
                case 'like':
                    if (! is_scalar($v)) { return ['error' => 'A "like" filter needs a text value.']; }
                    $query->where($col, 'like', '%'.addcslashes((string) $v, '%_\\').'%'); break;
                default:
                    if (! is_scalar($v)) { return ['error' => 'A filter needs a single value.']; }
                    $query->where($col, $op, $v);
            }
        }

        $limit = max(1, min(self::MAX_ROWS, (int) ($input['limit'] ?? 20)));
        $direction = ($input['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $label = fn () => $table.(empty($input['filters']) ? '' : ' with '.count($input['filters']).' filter(s)');

        if (! empty($input['aggregate'])) {
            $fn = $input['aggregate']['fn'] ?? null;
            $col = $input['aggregate']['column'] ?? null;
            if (! in_array($fn, self::AGGREGATES, true) || ($fn !== 'count' && ! $ok($col)) || ($col !== null && $fn === 'count' && ! $ok($col))) {
                return ['error' => 'The aggregate used a function or column that is not allowed.'];
            }
            $expr = $fn === 'count' ? ($col ? "count(`{$col}`)" : 'count(*)') : "{$fn}(`{$col}`)";
            $groups = array_values((array) ($input['group_by'] ?? []));
            foreach ($groups as $g) {
                if (! $ok($g)) {
                    return ['error' => 'A group-by column is not allowed.'];
                }
            }
            if (count($groups) > 2) {
                return ['error' => 'Group by at most two columns.'];
            }

            if ($groups === []) {
                $value = $query->selectRaw("{$expr} as v")->value('v');

                return [
                    'query' => "{$fn}".($col ? " of {$col}" : '').' from '.$label(), 'table' => $table, 'result' => is_numeric($value) ? $value + 0 : $value,
                    'ui' => [$this->metricsCard([['label' => ucfirst($fn).($col ? ' of '.str_replace('_', ' ', $col) : ''), 'value' => (string) ($value ?? 0)]])],
                ];
            }

            $rows = $query->selectRaw(implode(', ', array_map(fn ($g) => "`{$g}`", $groups)).", {$expr} as value")
                ->groupBy($groups)->orderBy('value', $direction)->limit($limit)->get()->map(fn ($r) => (array) $r)->all();

            return [
                'query' => "{$fn}".($col ? " of {$col}" : '').' by '.implode(', ', $groups).' from '.$label(), 'table' => $table, 'total_matching' => count($rows), 'showing' => count($rows),
                'ui' => [$this->tableCard(ucfirst($table).': '.$fn.' by '.implode(', ', $groups), array_merge(
                    array_map(fn ($g) => ['key' => $g, 'label' => ucfirst(str_replace('_', ' ', $g))] + ($this->catalog->isPrivateColumn($table, $g) ? ['private' => true] : []), $groups),
                    [['key' => 'value', 'label' => ucfirst($fn), 'align' => 'right']],
                ), $this->stringify($rows), null, null, $table.'-summary')],
            ];
        }

        $select = array_values(array_filter((array) ($input['select'] ?? []), fn ($c) => true));
        foreach ($select as $c) {
            if (! $ok($c)) {
                return ['error' => "The column \"{$c}\" is not available."];
            }
        }
        $select = $select ?: array_slice($allowed, 0, 8);

        $order = $input['order_by'] ?? null;
        if ($order !== null && ! $ok($order)) {
            return ['error' => 'The order-by column is not available.'];
        }

        $total = (clone $query)->count();
        $rows = (clone $query)->select($select)->when($order, fn ($q) => $q->orderBy($order, $direction))->limit($limit)->get()->map(fn ($r) => (array) $r)->all();

        return [
            'query' => 'rows from '.$label(), 'table' => $table, 'total_matching' => $total, 'showing' => count($rows),
            'ui' => [$this->tableCard(ucfirst(str_replace('_', ' ', $table)), array_map(
                fn ($c) => ['key' => $c, 'label' => ucfirst(str_replace('_', ' ', $c))] + ($this->catalog->isPrivateColumn($table, $c) ? ['private' => true] : []), $select,
            ), $this->stringify($rows), null, $total > $limit ? "First {$limit} of {$total}. Add filters to narrow it." : null, $table)],
        ];
    }

    /** A count of the whole table, optionally by status: nothing that can single out a person. */
    private function isPlainTotal(array $input): bool
    {
        return ($input['aggregate']['fn'] ?? null) === 'count'
            && empty($input['aggregate']['column'])
            && empty($input['filters'])
            && array_diff((array) ($input['group_by'] ?? []), ['status']) === [];
    }

    /** @param  list<array<string,mixed>>  $rows */
    private function stringify(array $rows): array
    {
        return array_map(fn ($r) => array_map(fn ($v) => $v === null || is_scalar($v) ? $v : json_encode($v), $r), $rows);
    }
}
