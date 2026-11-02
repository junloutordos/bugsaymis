<?php

namespace App\Http\Controllers;

use App\Exports\Library\LibraryReportExport;
use App\Models\Borrowing;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Records Management: archive closed (returned) circulation transactions so the
 * Circulation Services list stays current, while keeping them searchable and exportable.
 */
class LibraryRecordsController extends Controller
{
    public function index(Request $request)
    {
        $view = $request->input('view') === 'archived' ? 'archived' : 'closed';
        $q = trim((string) $request->input('q'));

        $query = $this->query($view, $q)->orderByDesc('return_date')->orderByDesc('id');
        $records = $query->paginate(\App\Support\PerPage::resolve(15))->appends($request->only('view', 'q'));

        $this->nameBorrowers($records->getCollection());

        return Inertia::render('Library/Records', [
            'view'    => $view,
            'q'       => $q,
            'records' => $records,
            'counts'  => [
                'closed'   => $this->query('closed', '')->count(),
                'archived' => $this->query('archived', '')->count(),
            ],
        ]);
    }

    public function archive(Request $request)
    {
        $data = $request->validate(['before' => 'required|date|before_or_equal:today']);

        $n = Borrowing::whereNotNull('return_date')
            ->whereNull('archived_at')
            ->whereDate('return_date', '<=', $data['before'])
            ->update(['archived_at' => Carbon::now('Asia/Manila')]);

        return back()->with('success', "{$n} transaction(s) archived.");
    }

    public function restore(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array|max:500', 'ids.*' => 'integer']);
        $n = Borrowing::whereIn('id', $data['ids'])->update(['archived_at' => null]);

        return back()->with('success', "{$n} transaction(s) restored.");
    }

    public function export(Request $request)
    {
        $view = $request->input('view') === 'archived' ? 'archived' : 'closed';
        $records = $this->query($view, trim((string) $request->input('q')))->orderBy('id')->limit(20000)->get();
        $this->nameBorrowers($records);

        $rows = $records->map(fn ($b) => [
            $b->id, $b->collection_id, $b->collection->call_number ?? '', $b->collection->title ?? '',
            $b->borrower_name, ucfirst($b->borrower_type), (string) $b->borrow_date, (string) $b->due_date,
            (string) $b->return_date, $b->status, (string) $b->archived_at,
        ])->all();

        return Excel::download(new LibraryReportExport(
            ['Transaction', 'Accession No.', 'Call No.', 'Title', 'Borrower', 'Type', 'Borrowed', 'Due', 'Returned', 'Status', 'Archived At'],
            $rows,
        ), "library-records-{$view}-".Carbon::now('Asia/Manila')->format('Ymd').'.xlsx');
    }

    private function query(string $view, string $q)
    {
        $query = Borrowing::with('collection')->whereNotNull('return_date');
        $view === 'archived' ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');

        if ($q !== '') {
            $query->whereHas('collection', function ($c) use ($q) {
                $c->where('title', 'like', "%{$q}%")
                    ->orWhere('call_number', 'like', "%{$q}%")
                    ->when(ctype_digit($q), fn ($w) => $w->orWhere('id', (int) $q));
            });
        }

        return $query;
    }

    private function nameBorrowers($borrowings): void
    {
        $studentIds = $borrowings->where('borrower_type', 'student')->pluck('borrower_id')->unique();
        $userIds = $borrowings->where('borrower_type', '!=', 'student')->pluck('borrower_id')->unique();
        $students = DB::table('students')->whereIn('id', $studentIds)->get(['id', 'lastname', 'firstname'])->keyBy('id');
        $users = DB::table('users')->whereIn('id', $userIds)->pluck('name', 'id');

        foreach ($borrowings as $b) {
            $name = $b->borrower_type === 'student'
                ? ($students->has($b->borrower_id) ? trim($students[$b->borrower_id]->lastname.' '.$students[$b->borrower_id]->firstname) : null)
                : ($users[$b->borrower_id] ?? null);
            $b->borrower_name = strtoupper($name ?: "{$b->borrower_type} #{$b->borrower_id}");
        }
    }
}
