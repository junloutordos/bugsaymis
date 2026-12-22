<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Services\IPCRV2\Rating\RatingProgress;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2EvidenceService;
use App\Services\IPCRV2\IpcrV2ReminderService;
use Illuminate\Validation\ValidationException;
use App\Services\IPCRV2\IpcrV2StudentEvalService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\IPCRV2\Rating\RowRatingService;
use App\Services\IPCRV2\Rating\RowRatingSettings;
use App\Services\IPCRV2\Rating\RowScoring;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Inertia\Inertia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Rating by a row's own rater. No role gate beyond seeing IPCRs: the row says who may act on it. */
class RowRatingController extends Controller
{
    public function __construct(private RowRatingService $rating) {}

    /** The viewer's own rows on every IPCR that is open for rating. */
    public function index(Request $request, IpcrV2EvidenceService $evidence, RowRatingSettings $settings)
    {
        $userId = $request->user()->id;
        $records = IpcrV2Record::with(['user', 'period'])
            ->where('status', IpcrV2WorkflowService::STATUS_FOR_RATING)
            ->where('rating_rules_version', '>=', 2)
            ->where('user_id', '<>', $userId)
            ->where(fn ($q) => $q
                ->whereHas('coreItems', fn ($i) => $i->where('rater_id', $userId))
                ->orWhereHas('supportItems', fn ($i) => $i->where('rater_id', $userId)))
            ->get()
            ->filter(fn (IpcrV2Record $r) => $r->isMutable())
            ->keyBy('id');

        $core = IpcrV2CoreItem::whereIn('ipcr_v2_id', $records->keys())->where('rater_id', $userId)->orderBy('id')->get();
        $support = IpcrV2SupportItem::whereIn('ipcr_v2_id', $records->keys())->where('rater_id', $userId)->orderBy('id')->get();
        $found = $evidence->forItems($core->pluck('id'), $support->pluck('id'), $records->pluck('user_id')->unique()->values()->all());

        $rows = $core->map(fn ($item) => ['core', $item])->concat($support->map(fn ($item) => ['support', $item]))
            ->map(function ($pair) use ($records, $found) {
                [$type, $item] = $pair;
                $record = $records[$item->ipcr_v2_id];
                $item->setRelation('ipcr', $record);

                return $this->rowData($type, $item, $record, $record->user->name, $found[$type][$item->id] ?? []);
            })
            ->values();

        return Inertia::render('IPCRV2/Rating/Index', ['rows' => $rows, 'allowNa' => $settings->allowNa()]);
    }

    /** Who a waiting row could move to. */
    public function raters(Request $request, string $type, int $item)
    {
        $record = $this->row($type, $item)->ipcr()->firstOrFail();
        abort_unless($this->rating->canReassign($request->user(), $record), 403);
        abort_unless($record->usesRowRaters() && $record->status === IpcrV2WorkflowService::STATUS_FOR_RATING && $record->isMutable(), 403, 'This IPCR is not open for rating.');

        return response()->json(User::employees()->where('status', '<>', 'inactive')->where('id', '<>', $record->user_id)->orderBy('name')->get(['id', 'name']));
    }

    public function reassign(Request $request, string $type, int $item)
    {
        $data = $request->validate(['user_id' => 'required|integer|exists:users,id', 'reason' => 'required|string|max:500']);
        $this->rating->reassign($request->user(), $this->row($type, $item), User::findOrFail($data['user_id']), $data['reason']);

        return back()->with('success', 'Row reassigned.');
    }

    public function remind(Request $request, IpcrV2ReminderService $reminders, string $type, int $item)
    {
        $row = $this->row($type, $item);
        $record = $row->ipcr()->firstOrFail();
        abort_unless($this->rating->canReassign($request->user(), $record), 403);
        abort_unless($record->usesRowRaters() && $record->status === IpcrV2WorkflowService::STATUS_FOR_RATING && $record->isMutable(), 403, 'This IPCR is not open for rating.');

        $rater = User::where('status', '<>', 'inactive')->find($row->rater_id);
        if (! $rater) {
            throw ValidationException::withMessages(['remind' => "This rater's account is no longer active. Reassign the row."]);
        }
        if (! $reminders->remindRater($record, $rater)) {
            throw ValidationException::withMessages(['remind' => 'No reminder sent: they were already reminded today, or have nothing left to score.']);
        }

        return back()->with('success', "Reminder sent to {$rater->name}.");
    }

    /** Returns a submitted IPCR to the employee to fix; scores already given stay. */
    public function sendBack(Request $request, IpcrV2WorkflowService $workflow, int $record)
    {
        $ipcr = IpcrV2Record::findOrFail($record);
        abort_unless($this->rating->canReassign($request->user(), $ipcr), 403, "Only this employee's primary supervisor or an Administrator can send it back.");
        abort_unless($ipcr->usesRowRaters() && $ipcr->status === IpcrV2WorkflowService::STATUS_FOR_RATING, 403, 'This IPCR is not open for rating.');
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        $workflow->transition($ipcr, IpcrV2WorkflowService::STATUS_TARGETS_APPROVED, actor: $request->user(), remarks: $data['reason'], actionType: 'sent_back');

        // The My Unit record page refuses an IPCR that is no longer submitted, so go to its list instead.
        $fromMyUnit = str_starts_with(url()->previous(), route('my-unit-ipcr-v2.show', $ipcr->id));

        return ($fromMyUnit ? redirect()->route('my-unit-ipcr-v2.index') : back())->with('success', 'Sent back to the employee.');
    }

    /** HR, the Campus Director and Administrators see the campus; a Division Chief sees their division. */
    public function progress(Request $request, RatingProgress $progress, IPCRWorkflowService $chain)
    {
        $user = $request->user();
        // Roles, not ipcr.v2.monitor: Division Chiefs hold that permission too and see only their division.
        $all = $user->isSuperAdmin() || $user->hasAnyRole(['HR', 'OCD']);
        $divisionIds = $all ? null : Division::where('division_chief_id', $user->id)->where('status', 'active')->pluck('id')->all();
        abort_unless($all || $divisionIds, 403, 'Rating progress is for HR, Administrators and Division Chiefs.');

        $periods = IPCRRatingPeriod::orderByDesc('year')->orderByDesc('semester')->get(['id', 'label', 'is_current']);
        $periodId = $periods->firstWhere('id', $request->integer('period'))?->id
            ?? $periods->firstWhere('is_current', true)?->id ?? $periods->first()?->id;
        $page = $user->isSuperAdmin() ? 'admin-ipcr-v2.show' : ($all ? 'hr-ipcr-v2.show' : 'division-chief-ipcr-v2.show');

        $summary = $periodId ? $progress->summary($divisionIds, $periodId) : ['divisions' => [], 'raters' => [], 'unassigned' => []];
        // Say who can move each row, so the link does not lead to a page with nothing to do.
        $owners = IpcrV2Record::with('user')->whereIn('id', array_column($summary['unassigned'], 'record_id'))->get()->keyBy('id');
        $summary['unassigned'] = array_map(function ($row) use ($owners, $page, $user, $chain) {
            $record = $owners[$row['record_id']];

            return $row + [
                'url' => route($page, $row['record_id']),
                'can_reassign' => $this->rating->canReassign($user, $record),
                'handler' => $record->user ? $chain->immediateSupervisorFor($record->user)?->name : null,
            ];
        }, $summary['unassigned']);

        return Inertia::render('IPCRV2/Rating/Progress', ['summary' => $summary, 'periods' => $periods, 'periodId' => $periodId]);
    }

    private function rowData(string $type, Model $item, IpcrV2Record $record, string $name, array $evidence): array
    {
        $scoring = app(RowScoring::class);
        $rubric = $scoring->isRubric($item);
        $studentEval = $item instanceof IpcrV2CoreItem && app(IpcrV2StudentEvalService::class)->isStudentEvalRow($item);
        $score = fn ($value) => $value === null ? null : (int) $value;

        return [
            'type' => $type,
            'id' => $item->id,
            'person' => ['id' => $record->user_id, 'name' => $name],
            'period' => $record->period?->label,
            'label' => $item->label,
            'target' => $item->success_indicator,
            'planned' => $item->target,
            'accomplishment' => $item->actual_accomplishment,
            // Only web links are clickable; anything else the employee typed is left out.
            'mov_link' => preg_match('#^https?://#i', (string) $item->mov_link) ? $item->mov_link : null,
            'columns' => array_map(fn ($key) => [
                'key' => $key,
                'label' => ucfirst(str_replace('_', ' ', $key === 'im_development' ? 'IM_development' : $key)),
                'weight' => $rubric ? RowScoring::RUBRIC[$key] : 1,
                'self' => $score($item->{"self_{$key}_rating"}),
                'score' => $score($item->getRawOriginal("{$key}_rating")),
            ], $scoring->columns($item)),
            'plan_off' => array_values($item->plan_na_columns ?? $scoring->planOff($item)),
            'tickable' => $this->rating->tickable($item),
            'na_columns' => $item->na_columns ?? [],
            'student_eval' => $studentEval ? ['value' => app(IpcrV2StudentEvalService::class)->resolve($item)] : null,
            'remarks' => $type === 'support' && $item->chair_remarks ? $item->chair_remarks : $item->remarks,
            'state' => $scoring->state($item),
            'na_reason' => $item->na_reason,
            'reason' => $item->rater_reason,
            'evidence' => $evidence,
        ];
    }

    public function rate(Request $request, string $type, int $item)
    {
        $row = $this->row($type, $item);
        $this->rating->assertRater($request->user(), $row);

        $data = $request->validate([
            'na_columns' => 'nullable|array',
            'na_columns.*' => 'string',
            'remarks' => 'nullable|string|max:1000',
        ]);
        $scores = $request->validate(array_fill_keys(
            array_map(fn ($c) => "{$c}_rating", $this->rating->toScore($row, $data['na_columns'] ?? [])),
            'required|integer|min:1|max:5',
        ));

        $this->rating->rate($request->user(), $row, $scores, $data['na_columns'] ?? [], array_key_exists('remarks', $data) ? (string) $data['remarks'] : null);

        return back()->with('success', 'Rating saved.');
    }

    public function requestNa(Request $request, string $type, int $item)
    {
        $data = $request->validate(['reason' => 'required|string|max:1000']);
        $this->rating->requestNa($request->user(), $this->row($type, $item), $data['reason']);

        return back()->with('success', 'Marked not applicable. The Division Chief has to confirm it.');
    }

    public function withdrawNa(Request $request, string $type, int $item)
    {
        $this->rating->withdrawNa($request->user(), $this->row($type, $item));

        return back()->with('success', 'Not applicable withdrawn.');
    }

    public function confirmNa(Request $request, string $type, int $item)
    {
        $this->rating->confirmNa($request->user(), $this->row($type, $item));

        return back()->with('success', 'Confirmed as not applicable.');
    }

    private function row(string $type, int $id): Model
    {
        return $type === 'core' ? IpcrV2CoreItem::findOrFail($id) : IpcrV2SupportItem::findOrFail($id);
    }
}
