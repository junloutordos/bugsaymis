<?php

namespace App\Http\Controllers\Planning;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Office;
use App\Models\Planning\CalendarActivity;
use App\Models\User;
use App\Services\Planning\CalendarImportService;
use App\Services\Planning\CalendarManageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class CalendarManageController extends Controller
{
    public function __construct(private CalendarManageService $manage, private CalendarImportService $import) {}

    public function index(Request $request)
    {
        $user = Auth::user();
        $syId = $request->integer('school_year_id') ?: SchoolYear::where('is_current', true)->value('id');

        $activities = CalendarActivity::with(['dates', 'proponent:id,name', 'office:id,name'])
            ->when($syId, fn ($q) => $q->where('school_year_id', $syId))
            ->get()
            ->sortBy(fn ($a) => $a->dates->first()?->date?->format('Y-m-d') ?? '9999')
            ->values()
            ->map(fn (CalendarActivity $a) => $a->forUser($user) + [
                'budget'           => (float) $a->budget,
                'budget_remaining' => (float) $a->budget_remaining,
                'remarks'          => $a->remarks,
                'source'           => $a->source,
                'proponent_name'   => $a->proponent?->name,
                'office_name'      => $a->office?->name,
            ]);

        return Inertia::render('Planning/Calendar/Manage', [
            'activities'   => $activities,
            'schoolYears'  => SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']),
            'schoolYearId' => $syId,
            'offices'      => Office::orderBy('name')->get(['id', 'name']),
            'employees'    => User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function store(Request $request)
    {
        $this->manage->create($this->validated($request), Auth::user());

        return back()->with('success', 'Added to the Calendar of Activities.');
    }

    public function update(Request $request, CalendarActivity $activity)
    {
        $this->manage->update($activity, $this->validated($request), Auth::user());

        return back()->with('success', 'Calendar entry updated.');
    }

    public function cancel(Request $request, CalendarActivity $activity)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->manage->cancel($activity, $data['reason'], Auth::user());

        return $request->wantsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Calendar entry cancelled.');
    }

    /** Preview a CSV/XLSX (default) or, with commit=true, import it — all or nothing. */
    public function import(Request $request)
    {
        $data = $request->validate([
            'file_base64' => ['required', 'string', 'max:4000000'],
            'filename'    => ['required', 'string', 'max:255', 'regex:/\.(csv|xlsx)$/i'],
            'commit'      => ['nullable', 'boolean'],
        ]);

        $binary = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $data['file_base64']), true);
        abort_if($binary === false, 422, 'The file could not be read.');

        try {
            $preview = $this->import->preview($binary, $data['filename']);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'That file could not be read. Use the CSV or Excel template.'], 422);
        }

        if (! ($data['commit'] ?? false)) {
            return response()->json($preview);
        }
        if ($preview['invalid'] > 0 || $preview['valid'] === 0) {
            return response()->json(['message' => 'Fix the highlighted rows before importing.'] + $preview, 422);
        }

        return response()->json(['created' => $this->import->commit($preview['rows'], Auth::user())]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'title'             => ['required', 'string', 'max:255'],
            'kind'              => ['required', 'in:activity,competition'],
            'dates'             => ['required', 'array', 'min:1', 'max:120'],
            'dates.*'           => ['date'],
            'budget'            => ['required', 'numeric', 'min:0', 'max:999999999'],
            'proponent_id'      => ['nullable', 'exists:users,id'],
            'office_id'         => ['nullable', 'exists:offices,id'],
            'allows_concurrent' => ['nullable', 'boolean'],
            'remarks'           => ['nullable', 'string', 'max:2000'],
            'school_year_id'    => ['nullable', 'exists:school_years,id'],
        ]);
    }
}
