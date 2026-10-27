<?php

namespace App\Services\Planning;

use App\Events\Planning\CalendarUpdated;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Planning\CalendarActivity;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Bulk-loads the consolidated Calendar of Activities from a CSV/XLSX (title, kind, start, end,
 * dates, budget, proponent_email). Parsing is always re-run server-side — a commit never trusts
 * rows a client sends back — and a commit is all-or-nothing.
 */
class CalendarImportService
{
    public const MAX_ROWS = 500;
    public const MAX_SPAN_DAYS = 120;

    private const HEADERS = [
        'title'          => ['title', 'activity', 'activity title', 'activity/competition title', 'name'],
        'kind'           => ['kind', 'type'],
        'start'          => ['start', 'start date', 'date', 'from', 'programmed date'],
        'end'            => ['end', 'end date', 'to'],
        'dates'          => ['dates'],
        'budget'         => ['budget', 'programmed budget', 'amount', 'corresponding budget'],
        'proponent_email' => ['proponent_email', 'proponent email', 'proponent', 'email'],
    ];

    public function __construct(private CalendarService $calendar, private CalendarManageService $manage) {}

    /** @return array{rows:list<array>,valid:int,invalid:int} */
    public function preview(string $binary, string $filename): array
    {
        $grid = $this->readGrid($binary, $filename);
        $map = $this->mapHeaders(array_shift($grid) ?? []);
        $syId = SchoolYear::where('is_current', true)->value('id');

        $existing = CalendarActivity::active()->where('school_year_id', $syId)->pluck('title')->map(fn ($t) => mb_strtolower(trim($t)))->flip();
        $seen = [];
        $rows = [];

        foreach ($grid as $i => $cells) {
            if (! array_filter($cells, fn ($c) => trim((string) $c) !== '')) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
            $row = $this->parseRow($i + 2, $cells, $map);
            $key = mb_strtolower($row['title']);
            if ($key !== '' && isset($existing[$key])) {
                $row['errors'][] = 'Already on the calendar.';
            }
            if ($key !== '' && isset($seen[$key])) {
                $row['errors'][] = 'Listed more than once in this file.';
            }
            $seen[$key] = true;
            $rows[] = $row;
        }

        $invalid = count(array_filter($rows, fn ($r) => $r['errors']));

        return ['rows' => $rows, 'valid' => count($rows) - $invalid, 'invalid' => $invalid];
    }

    /** @param list<array> $rows previewed rows with no errors */
    public function commit(array $rows, User $actor): int
    {
        return DB::transaction(function () use ($rows, $actor) {
            foreach ($rows as $r) {
                $this->manage->create([
                    'title' => $r['title'], 'kind' => $r['kind'], 'dates' => $r['dates'], 'budget' => $r['budget'],
                    'proponent_id' => $r['proponent_id'], 'office_id' => $r['office_id'],
                ], $actor, 'imported', false);
            }
            CalendarUpdated::announce();

            return count($rows);
        });
    }

    // ── parsing ─────────────────────────────────────────────────────────────────

    private function readGrid(string $binary, string $filename): array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $type = match ($ext) {
            'csv'  => 'Csv',
            'xlsx' => 'Xlsx',
            default => throw new \InvalidArgumentException('Upload a .csv or .xlsx file.'),
        };

        $tmp = tempnam(sys_get_temp_dir(), 'cal');
        try {
            file_put_contents($tmp, $binary);
            $reader = IOFactory::createReader($type);
            $reader->setReadDataOnly(true);

            return $reader->load($tmp)->getActiveSheet()->toArray(null, true, false, false);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<string,int> field => column index */
    private function mapHeaders(array $header): array
    {
        $map = [];
        foreach ($header as $idx => $label) {
            $label = mb_strtolower(trim((string) $label));
            foreach (self::HEADERS as $field => $aliases) {
                if (! isset($map[$field]) && in_array($label, $aliases, true)) {
                    $map[$field] = $idx;
                }
            }
        }

        return $map;
    }

    private function cell(array $cells, array $map, string $field): string
    {
        return isset($map[$field]) ? trim((string) ($cells[$map[$field]] ?? '')) : '';
    }

    private function parseRow(int $line, array $cells, array $map): array
    {
        $errors = [];
        $title = $this->cell($cells, $map, 'title');
        if ($title === '') {
            $errors[] = 'Title is required.';
        }

        $kind = mb_strtolower($this->cell($cells, $map, 'kind')) ?: 'activity';
        if (! isset(CalendarActivity::KINDS[$kind])) {
            $errors[] = 'Kind must be "activity" or "competition".';
        }

        $budgetRaw = $this->cell($cells, $map, 'budget');
        $budget = preg_replace('/[^\d.]/', '', $budgetRaw);
        if ($budgetRaw === '' || $budget === '' || ! is_numeric($budget)) {
            $errors[] = 'Budget is required (numbers only).';
            $budget = 0;
        }

        $dates = $this->parseDates($cells, $map, $errors);

        $proponent = null;
        $email = mb_strtolower($this->cell($cells, $map, 'proponent_email'));
        if ($email !== '') {
            $proponent = User::where('email', $email)->where('status', '<>', 'inactive')->first();
            if (! $proponent) {
                $errors[] = "No employee found with email {$email}.";
            }
        }

        return [
            'line'          => $line,
            'title'         => $title,
            'kind'          => $kind,
            'dates'         => $dates,
            'budget'        => (float) $budget,
            'proponent_id'  => $proponent?->id,
            'proponent_name' => $proponent?->name,
            'office_id'     => $proponent?->office_id,
            'errors'        => $errors,
        ];
    }

    private function parseDates(array $cells, array $map, array &$errors): array
    {
        $list = $this->cell($cells, $map, 'dates');
        try {
            if ($list !== '') {
                return $this->calendar->normalizeDates(array_map(fn ($d) => $this->toDate($d), preg_split('/[;,]/', $list)));
            }

            $start = $this->toDate($cells[$map['start'] ?? -1] ?? null);
            $endRaw = $cells[$map['end'] ?? -1] ?? null;
            $end = trim((string) $endRaw) === '' ? $start : $this->toDate($endRaw);

            $s = Carbon::parse($start);
            $e = Carbon::parse($end);
            if ($e->lt($s)) {
                $errors[] = 'End date is before the start date.';

                return [];
            }
            if ($s->diffInDays($e) > self::MAX_SPAN_DAYS) {
                $errors[] = 'Date range is too long; list the dates instead.';

                return [];
            }

            return $this->calendar->normalizeDates(iterator_to_array($s->daysUntil($e)->map(fn ($d) => $d->format('Y-m-d'))));
        } catch (\Throwable) {
            $errors[] = 'Date is missing or not a valid date.';

            return [];
        }
    }

    private function toDate(mixed $value): string
    {
        if ($value === null || trim((string) $value) === '') {
            throw new \InvalidArgumentException('empty');
        }
        if (is_numeric($value) && (float) $value > 20000) { // Excel serial
            return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }

        return Carbon::parse(trim((string) $value))->format('Y-m-d');
    }
}
