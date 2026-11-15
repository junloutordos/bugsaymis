<?php

namespace App\Services\Atlas\Dyna;

use App\Models\User;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Every report, export, print and PDF page Atlas has, found from its own routes, so Dyna can point people at the right one.
 * A route appears only if the person's role/permissions would open it (the same middleware the page uses) and it needs no
 * record id (a report for one specific record is reached from that record's own page). Variants of one report (the page, its
 * PDF, its Excel, its print) are grouped into one entry.
 */
class DynaReportCatalog
{
    private const PATTERN = '/(report|export|print|pdf|download|csv|xlsx|excel)/';

    private const EXCLUDE = '/^(mobile\.|api\.|atlasgo|dyna|impersonate|error-reports\.(index|dashboard|my)$)|template/';

    /** Words in a question that do not say WHICH report. */
    private const GENERIC = ['report', 'reports', 'print', 'pdf', 'excel', 'xlsx', 'csv', 'download', 'export', 'generate', 'give', 'need', 'want', 'the', 'for', 'and', 'with', 'please', 'show', 'make', 'create', 'get', 'can', 'you', 'summary', 'monthly'];

    private const ACRONYMS = ['hr' => 'HR', 'dtr' => 'DTR', 'wfh' => 'WFH', 'alp' => 'ALP', 'ams' => 'AMS', 'csm' => 'CSM', 'pds' => 'PDS', 'ipcr' => 'IPCR', 'ila' => 'ILA', 'ilas' => 'ILAs', 'cid' => 'CID', 'saln' => 'SALN', 'ppmp' => 'PPMP', 'scm' => 'SCM', 'it' => 'IT', 'wat' => 'WAT', 'ocd' => 'OCD'];

    public function __construct(private readonly DynaRouteGuard $guard) {}

    /**
     * @param  array<string, mixed>  $filters  query-string filters (month, year, from, to...) added to every link
     * @return array<int, array{key:string,title:string,actions:array<int,array{label:string,url:string,kind:string}>}>
     */
    public function search(User $user, string $query, array $filters = [], int $limit = 4): array
    {
        $tokens = array_values(array_diff(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)),
            fn ($t) => mb_strlen($t) >= 3,
        )), self::GENERIC));

        $scored = [];
        foreach ($this->groups($user) as $group) {
            $haystack = mb_strtolower($group['key'].' '.$group['title'].' '.implode(' ', $group['uris']));
            $score = 0;
            foreach ($tokens as $t) {
                $score += str_contains($haystack, $t) ? 1 : 0;
            }
            if ($tokens && $score === 0) {
                continue;
            }
            $scored[] = [$score, $group];
        }

        usort($scored, fn ($a, $b) => [$b[0], $a[1]['title']] <=> [$a[0], $b[1]['title']]);

        $suffix = $this->queryString($filters);

        return array_map(fn ($row) => [
            'key' => $row[1]['key'],
            'title' => $row[1]['title'],
            'actions' => array_map(fn ($a) => ['label' => $a['label'], 'kind' => $a['kind'], 'url' => $a['url'].($suffix === '' ? '' : (str_contains($a['url'], '?') ? '&' : '?').$suffix)], $row[1]['actions']),
        ], array_slice($scored, 0, $limit));
    }

    /** How many distinct reports this person can reach. */
    public function size(User $user): int
    {
        return count($this->groups($user));
    }

    /** @return array<string, array{key:string,title:string,uris:array,actions:array}> */
    private function groups(User $user): array
    {
        $groups = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var LaravelRoute $route */
            $name = (string) $route->getName();
            if ($name === '' || ! in_array('GET', $route->methods(), true) || ! preg_match(self::PATTERN, $name) || preg_match(self::EXCLUDE, $name)) {
                continue;
            }
            if (preg_match('/\{[^}?]+\}/', $route->uri()) || ! $this->guard->permitted($user, $route)) {
                continue; // needs a specific record, or the person's role cannot open it
            }

            [$key, $kind] = $this->classify($name);
            $groups[$key] ??= ['key' => $key, 'title' => $this->title($key), 'uris' => [], 'actions' => []];
            $groups[$key]['uris'][] = $route->uri();
            $groups[$key]['actions'][$kind] ??= ['kind' => $kind, 'label' => $this->label($kind), 'url' => route($name)];
        }

        $order = ['open' => 0, 'pdf' => 1, 'xlsx' => 2, 'csv' => 3, 'print' => 4];
        foreach ($groups as &$g) {
            $actions = array_values($g['actions']);
            usort($actions, fn ($a, $b) => $order[$a['kind']] <=> $order[$b['kind']]);
            $g['actions'] = $actions;
        }

        return $groups;
    }

    /** @return array{0:string,1:string} [group key, kind] */
    private function classify(string $name): array
    {
        $parts = explode('.', $name);
        $last = end($parts);

        $kind = match (true) {
            str_contains($last, 'pdf') => 'pdf',
            str_contains($last, 'xlsx') || str_contains($last, 'excel') || $last === 'export' => 'xlsx',
            str_contains($last, 'csv') => 'csv',
            str_starts_with($last, 'print') => 'print',
            default => 'open',
        };

        // A variant belongs to the report named by everything before its last segment; a plain page is its own group.
        $key = $kind === 'open' || count($parts) === 1 ? $name : implode('.', array_slice($parts, 0, -1));

        return [$key, $kind];
    }

    private function title(string $key): string
    {
        $words = array_filter(explode('.', $key), fn ($p) => ! in_array($p, ['index', 'show'], true));

        return implode(' · ', array_map(function ($segment) {
            return implode(' ', array_map(fn ($w) => self::ACRONYMS[$w] ?? Str::ucfirst($w), explode('-', $segment)));
        }, $words));
    }

    private function label(string $kind): string
    {
        return ['open' => 'Open report page', 'pdf' => 'Download PDF', 'xlsx' => 'Download Excel', 'csv' => 'Download CSV', 'print' => 'Print'][$kind];
    }

    private function queryString(array $filters): string
    {
        $safe = [];
        foreach ($filters as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z][a-z_]{0,29}$/', $k) && is_scalar($v) && mb_strlen((string) $v) <= 60) {
                $safe[$k] = (string) $v;
            }
        }

        return http_build_query($safe);
    }
}
