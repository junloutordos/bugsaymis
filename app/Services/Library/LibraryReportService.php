<?php

namespace App\Services\Library;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LibraryReportService
{
    public const CATEGORIES = ['student' => 'Students', 'faculty' => 'Faculty', 'staff' => 'Staff'];

    private const BORROWER_GROUP_SQL = "CASE WHEN b.borrower_type = 'student' THEN 'student' "
        ."WHEN LOWER(u.emp_category) LIKE '%teaching%' AND LOWER(u.emp_category) NOT LIKE '%non%' THEN 'faculty' ELSE 'staff' END";

    /** @return array<int, array{rank:int, accession:int, title:string, author:?string, call_no:?string, category:?string, borrowings:int}> */
    public function mostBorrowed(string $from, string $to, ?string $category, int $limit = 50): array
    {
        $q = DB::table('borrowings as b')
            ->join('library_collections as c', 'c.id', '=', 'b.collection_id')
            ->leftJoin('users as u', function ($j) {
                $j->on('u.id', '=', 'b.borrower_id')->where('b.borrower_type', '=', 'employee');
            })
            ->whereBetween('b.borrow_date', [$from, $to]);

        if ($category && isset(self::CATEGORIES[$category])) {
            $q->whereRaw(self::BORROWER_GROUP_SQL.' = ?', [$category]);
        }

        return $q->selectRaw('c.id accession, c.title, c.author_publisher author, c.call_number call_no, c.category, COUNT(*) borrowings')
            ->groupBy('c.id', 'c.title', 'c.author_publisher', 'c.call_number', 'c.category')
            ->orderByDesc('borrowings')->orderBy('c.title')
            ->limit($limit)->get()
            ->values()
            ->map(fn ($r, $i) => [
                'rank' => $i + 1, 'accession' => (int) $r->accession, 'title' => $r->title, 'author' => $r->author,
                'call_no' => $r->call_no, 'category' => $r->category, 'borrowings' => (int) $r->borrowings,
            ])->all();
    }

    /** Patrons ranked by kiosk visits + borrowings in the period. */
    public function frequentUsers(string $from, string $to, ?string $category, int $limit = 50): array
    {
        $start = $from.' 00:00:00';
        $end = $to.' 23:59:59';
        $people = [];

        $visits = DB::table('library_attendances')
            ->whereBetween('scanned_at', [$start, $end])
            ->whereIn('borrower_type', ['student', 'employee'])
            ->selectRaw("borrower_type type, COALESCE(student_id, user_id) pid, MAX(student_name) name, "
                ."MAX(section) section, MAX(employee_group) grp, COUNT(*) c")
            ->groupBy('type', 'pid')->get();

        foreach ($visits as $v) {
            $group = $v->type === 'student' ? 'student' : ($v->grp ?: 'staff');
            $people["{$v->type}:{$v->pid}"] = [
                'name' => $v->name, 'group' => $group, 'section' => $v->section, 'visits' => (int) $v->c, 'borrowings' => 0,
            ];
        }

        $borrows = DB::table('borrowings as b')
            ->leftJoin('users as u', function ($j) {
                $j->on('u.id', '=', 'b.borrower_id')->where('b.borrower_type', '=', 'employee');
            })
            ->whereBetween('b.borrow_date', [$from, $to])
            ->selectRaw('LOWER(b.borrower_type) type, b.borrower_id pid, '.self::BORROWER_GROUP_SQL.' grp, COUNT(*) c')
            ->groupBy('type', 'pid', 'grp')->get();

        $missingNames = ['student' => [], 'employee' => []];
        foreach ($borrows as $b) {
            $key = "{$b->type}:{$b->pid}";
            if (! isset($people[$key])) {
                $people[$key] = ['name' => null, 'group' => $b->grp, 'section' => null, 'visits' => 0, 'borrowings' => 0];
                $missingNames[$b->type][] = $b->pid;
            }
            $people[$key]['borrowings'] += (int) $b->c;
        }
        if ($missingNames['student']) {
            $names = DB::table('students')->whereIn('id', $missingNames['student'])->get(['id', 'lastname', 'firstname']);
            foreach ($names as $s) {
                $people["student:{$s->id}"]['name'] = strtoupper(trim("{$s->lastname} {$s->firstname}"));
            }
        }
        if ($missingNames['employee']) {
            foreach (DB::table('users')->whereIn('id', $missingNames['employee'])->pluck('name', 'id') as $id => $n) {
                $people["employee:{$id}"]['name'] = strtoupper($n);
            }
        }

        return Collection::make($people)
            ->filter(fn ($p) => ! $category || ! isset(self::CATEGORIES[$category]) || $p['group'] === $category)
            ->map(fn ($p) => $p + ['total' => $p['visits'] + $p['borrowings']])
            ->sortByDesc('total')->values()->take($limit)
            ->map(fn ($p, $i) => ['rank' => $i + 1] + $p + ['group_label' => self::CATEGORIES[$p['group']] ?? ucfirst($p['group'])])
            ->all();
    }
}
