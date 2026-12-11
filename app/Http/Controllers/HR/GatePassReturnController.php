<?php

namespace App\Http\Controllers\HR;

use App\Exports\GatePassReturnsExport;
use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\GatePass;
use App\Models\HR\DtrPrintRelease;
use App\Models\User;
use App\Services\HR\GatePassReturnPdfService;
use App\Services\HR\GatePassReturnReminderService;
use App\Services\HR\GatePassReturnService;
use App\Services\HR\GatePassReturnSettings;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/** HR's Gate Pass Returns page. Every route requires hr.gatepass.returns.manage. */
class GatePassReturnController extends Controller
{
    private const OWN = 'You cannot do this for your own gate pass.';

    public function __construct(private GatePassReturnService $returns, private GatePassReturnSettings $settings) {}

    public function index(Request $request)
    {
        $filters = $this->filters($request);

        return Inertia::render('HumanResource/GatePass/Returns', [
            'report'    => $this->returns->report($filters),
            'filters'   => $filters,
            'settings'  => $this->settings->all(),
            'divisions' => Division::where('status', 'active')->orderBy('division_name')->get(['id', 'division_name']),
        ]);
    }

    public function resolve(Request $request, int $id)
    {
        $data = $request->validate([
            'resolution' => 'required|in:not_used,waived',
            'reason'     => 'required_if:resolution,waived|nullable|string|max:500',
        ], ['reason.required_if' => 'Please say why this pass is being waived.']);

        $pass = $this->settleable($request, $id);
        $pass->update([
            'return_resolution'        => $data['resolution'],
            'return_resolution_reason' => $data['reason'] ?? null,
            'return_resolved_by'       => $request->user()->id,
            'return_resolved_at'       => now(),
        ]);

        return back()->with('success', $data['resolution'] === 'waived' ? 'Gate pass waived.' : 'Gate pass marked as not used.');
    }

    public function unresolve(Request $request, int $id)
    {
        $this->settleable($request, $id)->update([
            'return_resolution' => null, 'return_resolution_reason' => null,
            'return_resolved_by' => null, 'return_resolved_at' => null,
        ]);

        return back()->with('success', 'Gate pass is unreturned again.');
    }

    public function settings(Request $request)
    {
        $data = $request->validate([
            'block_enabled'     => 'required|boolean',
            'tracking_from'     => 'nullable|date_format:Y-m-d|required_if:block_enabled,true|required_if:auto_reminders,true',
            'grace_days'        => 'required|integer|min:0|max:30',
            'auto_reminders'    => 'required|boolean',
            'month_end_summary' => 'required|boolean',
        ], ['tracking_from.required_if' => 'Set a start date first, so older gate passes do not count.']);

        $this->settings->save([
            'block_enabled'     => (bool) $data['block_enabled'],
            'tracking_from'     => $data['tracking_from'] ?? null,
            'grace_days'        => (int) $data['grace_days'],
            'auto_reminders'    => (bool) $data['auto_reminders'],
            'month_end_summary' => (bool) $data['month_end_summary'],
        ], $request->user()->id);

        return back()->with('success', 'Gate pass return settings saved.');
    }

    public function remind(Request $request, GatePassReturnReminderService $reminders)
    {
        $data = $request->validate([
            'user_ids'   => 'required|array|min:1|max:500',
            'user_ids.*' => 'integer',
            'from'       => 'required|date_format:Y-m-d',
            'to'         => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);

        $result = $reminders->send($data['user_ids'], $data['from'], $data['to'], $request->user()->id, 'manual');

        $message = "Reminder sent to {$result['sent']} employee(s).";
        if ($result['skipped']) {
            $message .= " {$result['skipped']} skipped: already reminded today, or nothing past the grace period.";
        }

        return back()->with('success', $message);
    }

    /** Let one employee's DTR print although these passes are still out. */
    public function release(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'reason'  => 'required|string|min:5|max:500',
        ]);
        abort_if((int) $data['user_id'] === (int) $request->user()->id, 403, 'You cannot release your own DTR.');

        $from = $this->settings->all()['tracking_from'];
        $ids = $from
            ? $this->returns->blockingFor(User::findOrFail($data['user_id']), $from, now()->toDateString())->pluck('gatepass_id')->all()
            : [];

        if (! $ids) {
            return back()->with('success', 'Nothing is holding this DTR.');
        }

        DtrPrintRelease::create([
            'user_id' => $data['user_id'], 'gatepass_ids' => $ids,
            'reason' => $data['reason'], 'released_by' => $request->user()->id,
        ]);

        return back()->with('success', 'DTR released for printing. The gate passes stay listed as unreturned.');
    }

    public function export(Request $request, string $format, GatePassReturnPdfService $pdf)
    {
        $filters = $this->filters($request);
        $report = $this->returns->report($filters);
        $name = "unreturned-gate-passes_{$filters['from']}_{$filters['to']}";

        if ($format === 'xlsx') {
            return Excel::download(new GatePassReturnsExport($report['employees']), "{$name}.xlsx");
        }

        return response($pdf->render($report, $filters, $request->user()->name), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$name}.pdf\"",
        ]);
    }

    /** Date range (default: last month) plus the optional category, division and name filters. */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d',
            'category'    => 'nullable|string|max:40',
            'division_id' => 'nullable|integer',
            'search'      => 'nullable|string|max:100',
        ]);
        $last = Carbon::now()->subMonthNoOverflow();

        return [
            'from'        => $data['from'] ?? $last->copy()->startOfMonth()->toDateString(),
            'to'          => $data['to'] ?? $last->copy()->endOfMonth()->toDateString(),
            'category'    => $data['category'] ?? null,
            'division_id' => isset($data['division_id']) ? (int) $data['division_id'] : null,
            'search'      => $data['search'] ?? null,
        ];
    }

    private function settleable(Request $request, int $id): GatePass
    {
        $pass = GatePass::findOrFail($id);
        abort_if((string) $request->user()->badge_id === (string) $pass->badgeNumber, 403, self::OWN);
        abort_unless(in_array($pass->status, GatePass::FINAL_STATUSES, true), 422, 'Only an approved gate pass can be settled.');

        return $pass;
    }
}
