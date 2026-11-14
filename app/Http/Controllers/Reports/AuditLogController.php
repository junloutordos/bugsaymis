<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\StudentAttendance\StudentAttendanceDevice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\AuditLogPresenter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogController extends Controller
{
    private const PER_PAGE = [25, 50, 100];

    private const EXPORT_LIMIT = 5000;

    public function __construct(private readonly AuditLogPresenter $presenter)
    {
        $this->middleware('role:Administrator');
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $query = $this->query($filters);

        if (in_array($request->query('export'), ['csv', 'xlsx'], true)) {
            return $this->export($query, $request->query('export'), $filters);
        }

        $perPage = in_array((int) $request->query('per_page'), self::PER_PAGE, true) ? (int) $request->query('per_page') : 25;
        $page = $query->paginate($perPage)->withQueryString();
        $entries = $this->presenter->presentMany(collect($page->items()));

        return Inertia::render('Reports/AuditLogs/Index', [
            'entries' => $entries,
            'pagination' => [
                'from' => $page->firstItem(), 'to' => $page->lastItem(), 'total' => $page->total(),
                'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(),
                'current' => $page->currentPage(), 'last' => $page->lastPage(),
            ],
            'filters' => $filters + ['per_page' => $perPage],
            'options' => [
                'users' => User::whereIn('id', AuditLog::query()->whereNotNull('user_id')->distinct()->pluck('user_id'))
                    ->orderBy('name')->get(['id', 'name']),
                'categories' => collect(AuditLogPresenter::CATEGORIES)->map(fn ($c, $k) => ['value' => $k, 'label' => $c['label']])->values(),
                'modules' => collect(AuditLogPresenter::MODULES)->merge(AuditLogPresenter::ACTION_MODULES)->except(['Sign in'])->values()->reject(fn ($m) => $m === 'Sign in')->unique()->sort()->values(),
                'guards' => User::whereHas('roles', fn ($q) => $q->where('name', 'Security Guard'))->orderBy('name')->get(['id', 'name']),
                'kioskDevices' => StudentAttendanceDevice::orderBy('name')->get(['id', 'name']),
            ],
        ]);
    }

    /** @return array<string,mixed> */
    private function filters(Request $request): array
    {
        $who = in_array($request->query('who'), ['people', 'system', 'all'], true) ? $request->query('who') : 'people';

        return [
            'q' => trim((string) $request->query('q', '')),
            'user_id' => $request->filled('user_id') ? (int) $request->query('user_id') : null,
            'who' => $who,
            'category' => array_key_exists((string) $request->query('category'), AuditLogPresenter::CATEGORIES) ? $request->query('category') : '',
            'module' => (string) $request->query('module', ''),
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
            'sort' => $request->query('sort') === 'oldest' ? 'oldest' : 'newest',
            'show_routine' => $request->boolean('show_routine'),
            'guard_activity' => $request->boolean('guard_activity'),
            'guard_id' => $request->filled('guard_id') ? $request->integer('guard_id') : null,
            'kiosk_device_id' => $request->filled('kiosk_device_id') ? $request->integer('kiosk_device_id') : null,
        ];
    }

    private function date(mixed $value): ?string
    {
        try {
            return $value ? Carbon::parse((string) $value)->format('Y-m-d') : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $f */
    private function query(array $f): Builder
    {
        $query = AuditLog::with(['user', 'impersonator'])->orderBy('created_at', $f['sort'] === 'oldest' ? 'asc' : 'desc')->orderBy('id', $f['sort'] === 'oldest' ? 'asc' : 'desc');

        if ($f['who'] === 'people') {
            $query->whereNotNull('user_id');
        } elseif ($f['who'] === 'system') {
            $query->whereNull('user_id');
        }
        if ($f['user_id']) {
            $query->where('user_id', $f['user_id']);
        }
        if ($f['category']) {
            $query->whereRaw('action REGEXP ?', [AuditLogPresenter::CATEGORIES[$f['category']]['pattern']]);
        }
        if ($f['module']) {
            $this->moduleScope($query, $f['module']);
        }
        if ($f['from']) {
            $query->where('created_at', '>=', Carbon::parse($f['from'], config('app.timezone'))->startOfDay());
        }
        if ($f['to']) {
            $query->where('created_at', '<=', Carbon::parse($f['to'], config('app.timezone'))->endOfDay());
        }
        // Saves that only touched updated_at say nothing to a reader.
        if (! $f['show_routine']) {
            $query->whereNot(fn ($q) => $q->where('action', 'edit')
                ->whereRaw('json_length(new_values) <= 1')
                ->whereRaw("json_contains_path(new_values, 'one', '$.updated_at')"));
        }
        if ($f['guard_activity']) {
            $query->where(fn ($g) => $g->where('action', 'like', 'guard.%')->orWhere('action', 'like', 'admin.guard_%'));
        }
        if ($f['guard_id']) {
            $query->where('user_id', $f['guard_id']);
        }
        if ($f['kiosk_device_id']) {
            $query->where('new_values->kiosk_device_id', $f['kiosk_device_id']);
        }
        if ($f['q'] !== '') {
            $this->searchScope($query, $f['q']);
        }

        return $query;
    }

    private function moduleScope(Builder $query, string $module): void
    {
        $segments = array_keys(array_filter(AuditLogPresenter::MODULES, fn ($label) => $label === $module));
        $prefixes = array_keys(array_filter(AuditLogPresenter::ACTION_MODULES, fn ($label) => $label === $module));

        $query->where(function ($q) use ($segments, $prefixes) {
            foreach ($segments as $seg) {
                $q->orWhereRaw("auditable_type LIKE ? ESCAPE '|'", ['App\\Models\\'.$seg.'\\%']);
            }
            foreach ($prefixes as $p) {
                $q->orWhere('action', 'like', $p.'.%')->orWhere('action', 'like', $p.'\_%');
            }
            if (! $segments && ! $prefixes) {
                $q->whereRaw('1 = 0');
            }
        });
    }

    private function searchScope(Builder $query, string $q): void
    {
        $needle = mb_strtolower($q);
        // Plain words ("released", "role") match the readable phrase of known action codes too.
        $phraseCodes = array_keys(array_filter(
            AuditLogPresenter::PHRASES,
            fn ($phrase) => str_contains(mb_strtolower($phrase), $needle)
        ));

        $query->where(function ($sub) use ($q, $phraseCodes) {
            $sub->where('action', 'like', "%{$q}%")
                ->orWhere('auditable_type', 'like', '%'.str_replace('\\', '\\\\', $q).'%')
                ->orWhere('ip_address', 'like', "%{$q}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%"));
            if (ctype_digit($q)) {
                $sub->orWhere('auditable_id', (int) $q);
            }
            if ($phraseCodes) {
                $sub->orWhereIn('action', $phraseCodes);
            }
        });
    }

    /** @param array<string,mixed> $filters */
    private function export(Builder $query, string $format, array $filters)
    {
        $logs = $query->limit(self::EXPORT_LIMIT)->get();
        $head = ['When', 'Who', 'What happened', 'Type of action', 'Module', 'Record', 'Field', 'Before', 'After', 'IP address', 'Device'];
        $rows = [];
        foreach ($this->presenter->presentMany($logs) as $e) {
            $base = [$e['when'], $e['actor'], $e['what'], $e['category_label'], $e['module'], trim(($e['target']['name'] ?? '').' '.($e['target']['id'] ? '(#'.$e['target']['id'].')' : '')),
                '', '', '', $e['technical']['ip'] ?? '', $e['technical']['device'] ?? ''];
            if (! $e['changes']) {
                $rows[] = $base;
            }
            foreach ($e['changes'] as $c) {
                $rows[] = array_replace($base, [6 => $c['field'], 7 => $c['before'] ?? '', 8 => $c['after'] ?? '']);
            }
        }

        AuditLogger::log([
            'action' => 'report.exported',
            'new_values' => ['report' => 'audit_logs', 'format' => $format, 'rows' => count($rows), 'filters' => array_filter($filters)],
        ]);

        $name = 'audit-log_'.now()->format('Y-m-d').'.'.$format;

        return $format === 'csv' ? $this->csv($head, $rows, $name) : $this->xlsx($head, $rows, $name);
    }

    private function csv(array $head, array $rows, string $name): StreamedResponse
    {
        return new StreamedResponse(function () use ($head, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens it correctly
            fputcsv($out, $head);
            foreach ($rows as $r) {
                fputcsv($out, array_map([$this, 'safeCell'], $r));
            }
            fclose($out);
        }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }

    private function xlsx(array $head, array $rows, string $name): StreamedResponse
    {
        $book = new Spreadsheet;
        $ws = $book->getActiveSheet();
        $ws->setTitle('Audit log');
        foreach (array_merge([$head], $rows) as $i => $row) {
            foreach ($row as $j => $value) {
                $ws->setCellValueExplicit(Coordinate::stringFromColumnIndex($j + 1).($i + 1), (string) $this->safeCell($value), DataType::TYPE_STRING);
            }
        }
        $last = Coordinate::stringFromColumnIndex(count($head));
        $ws->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $ws->freezePane('A2');
        foreach (range(1, count($head)) as $i) {
            $ws->getColumnDimensionByColumn($i)->setAutoSize(true);
        }

        return new StreamedResponse(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /** Stops a value starting with = + - @ from running as a spreadsheet formula. */
    private function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }
}
