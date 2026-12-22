<?php

namespace App\Http\Controllers;

use App\Models\Accomplishment;
use App\Models\AccomplishmentPhoto;
use App\Models\CommitteeTaskUpdate;
use App\Models\Division;
use App\Models\EmployeeIPCRPlan;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Milestone;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\Office;
use App\Models\User;
use App\Services\GoogleDriveService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\PerformanceManagement\CommitteeAccomplishmentDiary;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * My Accomplishments — the employee's evidence diary and its link to the IPCR.
 *
 * An entry may be linked to ONE of: a legacy V1 plan row, an IPCR V2 core item, or an IPCR V2 support item (always the
 * employee's own). Nothing flows into the IPCR automatically: the employee chooses entries and presses "Pull into IPCR"
 * (see pullIntoIpcr()), which appends them to the item's actual accomplishment / MOV.
 */
class AccomplishmentController extends Controller
{
    private const MAX_PHOTO_BYTES = 5 * 1024 * 1024;

    private const ALLOWED_PHOTO_MIMES = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/gif'       => 'gif',
        'application/pdf' => 'pdf',
    ];

    /** Statuses where only the TARGET of a V2 item is editable (actuals are not yet open) — mirrors EmployeeIpcrV2Controller. */
    private const V2_TARGET_ONLY_STATUSES = [
        IpcrV2WorkflowService::STATUS_NEW_TARGET,
        IpcrV2WorkflowService::STATUS_FOR_REVIEW,
        IpcrV2WorkflowService::STATUS_RETURNED,
    ];

    private const ACTUAL_MAX = 1000;

    public function __construct(private IPCRWorkflowService $workflow)
    {
    }

    // ───── Page ─────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user  = auth()->user();
        $month = $this->validMonth($request->query('month'));

        $ipcrPlans = EmployeeIPCRPlan::with(['ipcr:id,rating_period', 'plan:id,success_indicator'])
            ->whereHas('ipcr', fn ($q) => $q->where('user_id', $user->id))
            ->get()
            ->map(fn ($p) => [
                'id'            => $p->id,
                'label'         => ($p->ipcr->rating_period ?? '—') . ' — ' . $p->plan->success_indicator,
                'rating_period' => $p->ipcr->rating_period,
            ]);

        $query = Accomplishment::with([
                'ipcrPlan' => fn ($q) => $q->with(['ipcr:id,rating_period', 'plan:id,success_indicator']),
                'coreItem:id,ipcr_v2_id,label,success_indicator',
                'supportItem:id,ipcr_v2_id,label,success_indicator',
                'taskUpdate.task.committee:id,name',
                'milestone:id,title',
                'photos',
            ])
            ->where('user_id', $user->id)
            ->orderBy('accomplishment_date', 'desc');

        if ($month) {
            [$year, $mon] = explode('-', $month);
            $query->whereYear('accomplishment_date', $year)->whereMonth('accomplishment_date', $mon);
        }

        $months = Accomplishment::where('user_id', $user->id)
            ->selectRaw("DATE_FORMAT(accomplishment_date, '%Y-%m') as month")
            ->distinct()->orderByDesc('month')->pluck('month');

        return Inertia::render('PerformanceManagement/MyAccomplishments', [
            'accomplishments'  => $query->get(),
            'ipcrPlans'        => $ipcrPlans,
            'v2Items'          => $this->v2ItemOptions($user),
            'targets'          => $this->targetBoard($user),
            'progressReports'  => app(\App\Services\IPCRV2\IpcrV2ProgressReportService::class)->overviewFor($user),
            'committeeUpdates' => $this->importableCommitteeUpdates($user),
            'months'           => $months,
            'selectedMonth'    => $month,
        ]);
    }

    // ───── CRUD ──────────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        $data = $this->validatedEntry($request);
        $this->assertLinkAllowed($data, null);

        Accomplishment::create([...$data, 'user_id' => auth()->id()]);

        return redirect()->back()->with('success', 'Accomplishment recorded.');
    }

    public function update(Request $request, Accomplishment $accomplishment)
    {
        $this->authorizeOwner($accomplishment);
        $this->assertEntryMutable($accomplishment);

        $data = $this->validatedEntry($request);
        $this->assertLinkAllowed($data, $accomplishment);

        // Re-linking to a different item means it hasn't been pulled into THAT item yet.
        $relinked = ($data['ipcr_v2_core_item_id'] ?? null) !== $accomplishment->ipcr_v2_core_item_id
            || ($data['ipcr_v2_support_item_id'] ?? null) !== $accomplishment->ipcr_v2_support_item_id;
        if ($relinked) {
            $data['pulled_at'] = null;
        }

        $accomplishment->update($data);

        return redirect()->back()->with('success', 'Accomplishment updated.');
    }

    public function destroy(Accomplishment $accomplishment)
    {
        $this->authorizeOwner($accomplishment);
        $this->assertEntryMutable($accomplishment);

        foreach ($accomplishment->photos as $photo) {
            $this->deleteStoredFile($photo);
        }

        $accomplishment->delete();

        return redirect()->back()->with('success', 'Accomplishment deleted.');
    }

    // ───── Proofs ────────────────────────────────────────────────────────────

    public function uploadPhoto(Request $request, Accomplishment $accomplishment)
    {
        $this->authorizeOwner($accomplishment);
        $this->assertEntryMutable($accomplishment);

        $request->validate([
            // base64 inflates ~33%; cap the raw string before decoding so a huge payload is never decoded.
            'photo_base64' => 'nullable|string|max:' . (int) (self::MAX_PHOTO_BYTES * 1.4),
            'drive_link'   => ['nullable', 'url', 'max:500', 'regex:#^https://(drive|docs)\.google\.com/#i'],
        ], [
            'drive_link.regex' => 'Paste a Google Drive or Google Docs link.',
        ]);

        if (! $request->filled('photo_base64') && ! $request->filled('drive_link')) {
            return redirect()->back()->withErrors(['proof' => 'Upload a file or paste a Drive link.']);
        }

        if ($request->filled('photo_base64')) {
            if (! preg_match('/^data:([^;]+);base64,(.+)$/s', $request->input('photo_base64'), $m)) {
                return redirect()->back()->withErrors(['photo' => 'Invalid file format.']);
            }

            $mime = strtolower(trim($m[1]));
            if (! isset(self::ALLOWED_PHOTO_MIMES[$mime])) {
                return redirect()->back()->withErrors(['photo' => 'Proof must be a JPG, PNG, GIF or PDF file.']);
            }

            $binary = base64_decode($m[2], true);
            if ($binary === false) {
                return redirect()->back()->withErrors(['photo' => 'Invalid file data.']);
            }
            if (strlen($binary) > self::MAX_PHOTO_BYTES) {
                return redirect()->back()->withErrors(['photo' => 'Proof must be smaller than 5 MB.']);
            }

            $ext      = self::ALLOWED_PHOTO_MIMES[$mime];
            $fileName = $accomplishment->id . '_' . now()->format('YmdHis') . '.' . $ext;
            // Private S3 bucket (never disk('public')); served only through my-accomplishments.photos.file.
            $path = 'accomplishments/' . $accomplishment->user_id . '/' . uniqid('', true) . '.' . $ext;
            Storage::disk('s3')->put($path, $binary);

            AccomplishmentPhoto::create([
                'accomplishment_id' => $accomplishment->id,
                'file_name'         => $fileName,
                'local_path'        => $path,
            ]);
        }

        if ($request->filled('drive_link')) {
            AccomplishmentPhoto::create([
                'accomplishment_id' => $accomplishment->id,
                'google_drive_link' => $request->input('drive_link'),
                'file_name'         => 'Drive Link',
            ]);
        }

        return redirect()->back()->with('success', 'Proof added.');
    }

    public function deletePhoto(AccomplishmentPhoto $photo)
    {
        $this->authorizeOwner($photo->accomplishment);
        $this->assertEntryMutable($photo->accomplishment);

        $this->deleteStoredFile($photo);
        $photo->delete();

        return redirect()->back()->with('success', 'Proof removed.');
    }

    /** Streams an uploaded proof from the private bucket to the owner and to the people who review their IPCR. */
    public function proofFile(Request $request, AccomplishmentPhoto $photo)
    {
        $photo->loadMissing('accomplishment');
        abort_unless($photo->local_path && $this->canViewProof($request->user(), $photo->accomplishment), 403);
        abort_unless(Storage::disk('s3')->exists($photo->local_path), 404, 'The proof file could not be found.');

        $ext  = strtolower(pathinfo($photo->local_path, PATHINFO_EXTENSION));
        $mime = array_flip(self::ALLOWED_PHOTO_MIMES)[$ext] ?? 'application/octet-stream';

        return response(Storage::disk('s3')->get($photo->local_path), 200, [
            'Content-Type'           => $mime,
            'Content-Disposition'    => 'inline; filename="' . addslashes($photo->file_name ?: basename($photo->local_path)) . '"',
            'Cache-Control'          => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ───── Pull into IPCR (employee-triggered; never automatic) ───────────────

    /**
     * Appends the chosen diary entries to one of the employee's IPCR V2 items: dated lines into actual_accomplishment,
     * and the first proof link into mov_link when the item has none yet. Entries are linked to the item and stamped
     * pulled_at, so a second pull never duplicates them.
     */
    public function pullIntoIpcr(Request $request)
    {
        $data = $request->validate([
            'item_type'         => ['required', Rule::in(['core', 'support'])],
            'item_id'           => 'required|integer',
            'accomplishment_ids'   => 'required|array|min:1|max:50',
            'accomplishment_ids.*' => 'integer',
        ]);

        $user = auth()->user();
        $item = $data['item_type'] === 'core'
            ? IpcrV2CoreItem::find($data['item_id'])
            : IpcrV2SupportItem::find($data['item_id']);
        abort_unless($item, 404);

        $record = IpcrV2Record::with('period')->findOrFail($item->ipcr_v2_id);
        abort_unless($record->user_id === $user->id, 403, 'You can only pull accomplishments into your own IPCR.');
        $this->assertV2Mutable($record);
        if (in_array($record->status, self::V2_TARGET_ONLY_STATUSES, true)) {
            throw ValidationException::withMessages(['item_id' => 'Accomplishments can be added once your targets are approved.']);
        }

        $linkColumn = $data['item_type'] === 'core' ? 'ipcr_v2_core_item_id' : 'ipcr_v2_support_item_id';

        $entries = Accomplishment::with('photos')
            ->where('user_id', $user->id)
            ->whereIn('id', $data['accomplishment_ids'])
            ->where(fn ($q) => $q->whereNull('pulled_at')->orWhere($linkColumn, '!=', $item->id)->orWhereNull($linkColumn))
            ->orderBy('accomplishment_date')
            ->get();

        if ($entries->isEmpty()) {
            return back()->with('warning', 'Those entries were already pulled into this item.');
        }

        foreach ($entries as $e) {
            $this->assertDateWithinPeriod($e->accomplishment_date, $record);
        }

        $lines = $entries->map(fn ($e) => '• ' . $e->accomplishment_date->format('M j, Y') . ': ' . trim(preg_replace('/\s+/', ' ', $e->description)));
        $text  = trim(implode("\n", array_filter([trim((string) $item->actual_accomplishment), $lines->implode("\n")])));
        if (mb_strlen($text) > self::ACTUAL_MAX) {
            throw ValidationException::withMessages([
                'accomplishment_ids' => 'Together with what is already written, these entries exceed ' . self::ACTUAL_MAX . ' characters. Pull fewer entries at a time or shorten them.',
            ]);
        }

        $update = ['actual_accomplishment' => $text];
        if (blank($item->mov_link)) {
            $proof = $entries->flatMap->photos->first();
            if ($proof && $proof->url) {
                $update['mov_link'] = mb_substr($proof->url, 0, 500);
            }
        }
        $item->update($update);

        // A bulk update fires no model events: rows losing an entry to this one have to be rated again.
        \App\Services\IPCRV2\Rating\EvidenceChange::on(
            $entries->pluck('ipcr_v2_core_item_id')->reject(fn ($id) => $data['item_type'] === 'core' && $id === $item->id),
            $entries->pluck('ipcr_v2_support_item_id')->reject(fn ($id) => $data['item_type'] === 'support' && $id === $item->id),
        );

        Accomplishment::whereIn('id', $entries->pluck('id'))->update([
            'ipcr_plan_id'           => null,
            'ipcr_v2_core_item_id'   => $data['item_type'] === 'core' ? $item->id : null,
            'ipcr_v2_support_item_id' => $data['item_type'] === 'support' ? $item->id : null,
            'pulled_at'              => now(),
        ]);

        // A milestone belongs to one item: entries moved onto a different item lose a milestone link that no longer fits.
        Accomplishment::whereIn('id', $entries->pluck('id'))->whereNotNull('milestone_id')
            ->whereNotIn('milestone_id', IpcrV2Milestone::where($linkColumn, $item->id)->select('id'))
            ->update(['milestone_id' => null]);

        return back()->with('success', $entries->count() . ' ' . str('accomplishment')->plural($entries->count()) . ' pulled into your IPCR.');
    }

    // ───── Committee board → diary ────────────────────────────────────────────

    /** Copies one of the employee's own committee accomplishment posts into the diary (idempotent). */
    public function importCommitteeUpdate(Request $request, CommitteeTaskUpdate $update)
    {
        $user = auth()->user();
        abort_unless($update->user_id === $user->id && $update->is_accomplishment, 403);

        $this->importUpdate($user, $update);

        return back()->with('success', 'Added to My Accomplishments.');
    }

    public function importAllCommitteeUpdates(Request $request)
    {
        $user    = auth()->user();
        $updates = $this->importableCommitteeUpdates($user, raw: true);
        foreach ($updates as $u) {
            $this->importUpdate($user, $u);
        }

        return back()->with('success', $updates->count() . ' committee accomplishment(s) added.');
    }

    private function importUpdate(User $user, CommitteeTaskUpdate $update): Accomplishment
    {
        return app(CommitteeAccomplishmentDiary::class)->import($user, $update);
    }

    private function importableCommitteeUpdates(User $user, bool $raw = false)
    {
        $importedIds = Accomplishment::where('user_id', $user->id)->whereNotNull('committee_task_update_id')->pluck('committee_task_update_id');

        $updates = CommitteeTaskUpdate::with('task.committee:id,name')
            ->where('user_id', $user->id)
            ->where('is_accomplishment', true)
            ->whereNotIn('id', $importedIds)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        if ($raw) {
            return $updates;
        }

        return $updates->map(fn ($u) => [
            'id'        => $u->id,
            'body'      => $u->body,
            'mov_link'  => $u->mov_link,
            'date'      => $u->created_at->toDateString(),
            'committee' => $u->task?->committee?->name,
            'task'      => $u->task?->title,
        ])->values();
    }

    // ───── Monthly report data ────────────────────────────────────────────────

    public function monthlyReport(Request $request)
    {
        $user  = auth()->user();
        $month = $this->validMonth($request->query('month')) ?? now()->format('Y-m');

        [$year, $mon] = explode('-', $month);

        $accomplishments = Accomplishment::with([
                'ipcrPlan' => fn ($q) => $q->with(['ipcr:id,rating_period', 'plan:id,success_indicator']),
                'coreItem:id,label', 'supportItem:id,label',
                'photos',
            ])
            ->where('user_id', $user->id)
            ->whereYear('accomplishment_date', $year)
            ->whereMonth('accomplishment_date', $mon)
            ->orderBy('accomplishment_date')
            ->get();

        // The SPMS immediate supervisor (AUH / ACIDAA / CID Chief / Division Chief), not just the division chief.
        $head = $this->workflow->immediateSupervisorFor($user);
        if (! $head && $user->division_id) {
            $head = Division::find($user->division_id)?->divisionchief;
        }

        return response()->json([
            'month'           => $month,
            'employee'        => $user->only('id', 'name', 'position'),
            'accomplishments' => $accomplishments,
            'immediate_head'  => $head ? $head->only('name', 'position') : null,
        ]);
    }

    // ───── Validation + authorization helpers ─────────────────────────────────

    private function validMonth(?string $month): ?string
    {
        return $month && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : null;
    }

    private function validatedEntry(Request $request): array
    {
        $data = $request->validate([
            'ipcr_plan_id'            => 'nullable|integer',
            'ipcr_v2_core_item_id'    => 'nullable|integer',
            'ipcr_v2_support_item_id' => 'nullable|integer',
            'accomplishment_date'     => 'required|date',
            'description'             => 'required|string|max:2000',
            'quantity'                => 'nullable|numeric|min:0|max:100000',
            'milestone_id'            => 'nullable|integer',
        ]);

        $links = array_filter([$data['ipcr_plan_id'] ?? null, $data['ipcr_v2_core_item_id'] ?? null, $data['ipcr_v2_support_item_id'] ?? null]);
        if (count($links) > 1) {
            throw ValidationException::withMessages(['ipcr_plan_id' => 'Link an entry to only one IPCR item.']);
        }

        return $data + ['ipcr_plan_id' => null, 'ipcr_v2_core_item_id' => null, 'ipcr_v2_support_item_id' => null, 'quantity' => null, 'milestone_id' => null];
    }

    /**
     * The link must point at the employee's OWN IPCR (otherwise an entry could be pushed onto someone else's IPCR,
     * where their supervisor and HR would see it), the IPCR must still be mutable, and the date must fall in its period.
     */
    private function assertLinkAllowed(array $data, ?Accomplishment $existing): void
    {
        $user = auth()->user();
        $date = Carbon::parse($data['accomplishment_date']);

        if (! empty($data['ipcr_plan_id'])) {
            $plan = EmployeeIPCRPlan::with('ipcr.period')->find($data['ipcr_plan_id']);
            if (! $plan || $plan->ipcr?->user_id !== $user->id) {
                throw ValidationException::withMessages(['ipcr_plan_id' => 'Choose one of your own IPCR plans.']);
            }
            $this->workflow->assertMutable($plan->ipcr);
            $this->assertPeriodDates($date, $plan->ipcr->period?->start_date, $plan->ipcr->period?->end_date);
        }

        foreach (['ipcr_v2_core_item_id' => IpcrV2CoreItem::class, 'ipcr_v2_support_item_id' => IpcrV2SupportItem::class] as $col => $model) {
            if (empty($data[$col])) {
                continue;
            }
            $item   = $model::find($data[$col]);
            $record = $item ? IpcrV2Record::with('period')->find($item->ipcr_v2_id) : null;
            if (! $record || $record->user_id !== $user->id) {
                throw ValidationException::withMessages([$col => 'Choose one of your own IPCR items.']);
            }
            $this->assertV2Mutable($record);
            $this->assertDateWithinPeriod($date, $record);
        }

        if (! empty($data['milestone_id'])) {
            $itemCol = ! empty($data['ipcr_v2_core_item_id']) ? 'ipcr_v2_core_item_id' : (! empty($data['ipcr_v2_support_item_id']) ? 'ipcr_v2_support_item_id' : null);
            $belongs = $itemCol && IpcrV2Milestone::whereKey($data['milestone_id'])->where($itemCol, $data[$itemCol])->exists();
            if (! $belongs) {
                throw ValidationException::withMessages(['milestone_id' => 'Pick a milestone of the IPCR item this entry is linked to.']);
            }
        }
    }

    private function assertV2Mutable(IpcrV2Record $record): void
    {
        abort_if($record->isFinalized(), 403, 'This IPCR has been signed by the Director and is final.');
        abort_if($record->isPeriodClosed(), 403, 'The rating period for this IPCR is closed. Records in a closed period are read-only.');
        // Diary entries linked to an item are the rater's evidence, so they are fixed with the rest.
        abort_if($record->entriesLocked(), 403, 'This IPCR has been submitted for rating, so your entries are locked.');
    }

    private function assertDateWithinPeriod($date, IpcrV2Record $record): void
    {
        $this->assertPeriodDates(Carbon::parse($date), $record->period?->start_date, $record->period?->end_date);
    }

    private function assertPeriodDates(Carbon $date, $start, $end): void
    {
        if ($start && $end && ($date->lt($start->copy()->startOfDay()) || $date->gt($end->copy()->endOfDay()))) {
            throw ValidationException::withMessages([
                'accomplishment_date' => 'The date must fall within the linked IPCR\'s rating period (' . $start->format('M j, Y') . ' – ' . $end->format('M j, Y') . ').',
            ]);
        }
    }

    private function authorizeOwner(Accomplishment $accomplishment): void
    {
        if ($accomplishment->user_id !== auth()->id()) {
            abort(403, 'You can only modify your own accomplishments.');
        }
    }

    /** Entries linked to an IPCR freeze with it (Director Signed or closed rating period); standalone entries stay editable. */
    private function assertEntryMutable(Accomplishment $a): void
    {
        if ($a->ipcr_plan_id) {
            $ipcr = EmployeeIPCRPlan::with('ipcr.period')->find($a->ipcr_plan_id)?->ipcr;
            if ($ipcr) {
                $this->workflow->assertMutable($ipcr);
            }
        }

        $itemId = $a->ipcr_v2_core_item_id ?: $a->ipcr_v2_support_item_id;
        if ($itemId) {
            $model  = $a->ipcr_v2_core_item_id ? IpcrV2CoreItem::class : IpcrV2SupportItem::class;
            $record = ($i = $model::find($itemId)) ? IpcrV2Record::with('period')->find($i->ipcr_v2_id) : null;
            if ($record) {
                $this->assertV2Mutable($record);
            }
        }
    }

    /**
     * Who may open a proof: the owner, org-wide IPCR administrators and monitors (HR, PMT), or the people in the
     * owner's own supervisor chain (immediate supervisor, division chief, office unit head). Holding an approve
     * permission alone does not open another unit's proofs.
     */
    private function canViewProof(User $viewer, Accomplishment $a): bool
    {
        if ($viewer->id === $a->user_id || $viewer->isSuperAdmin()) {
            return true;
        }
        if ($viewer->hasAnyPermission(['ipcr.admin', 'ipcr.monitor', 'ipcr.v2.monitor'])) {
            return true;
        }
        // A row's assigned rater has to see the evidence they are scoring.
        $rates = fn (string $model, ?int $id) => $id && $model::whereKey($id)->where('rater_id', $viewer->id)
            ->whereHas('ipcr', fn ($q) => $q->where('rating_rules_version', 2))->exists();
        if ($rates(\App\Models\IPCRV2\IpcrV2CoreItem::class, $a->ipcr_v2_core_item_id)
            || $rates(\App\Models\IPCRV2\IpcrV2SupportItem::class, $a->ipcr_v2_support_item_id)) {
            return true;
        }

        $owner = $a->user;
        if (! $owner) {
            return false;
        }

        if ($this->workflow->immediateSupervisorFor($owner)?->id === $viewer->id) {
            return true;
        }
        if ($owner->division_id && Division::where('id', $owner->division_id)->where('division_chief_id', $viewer->id)->exists()) {
            return true;
        }

        return $owner->office_id && Office::where('id', $owner->office_id)->where('unit_head', $viewer->id)->exists();
    }

    private function deleteStoredFile(AccomplishmentPhoto $photo): void
    {
        if ($photo->local_path) {
            Storage::disk('s3')->delete($photo->local_path);
        } elseif ($photo->google_drive_file_id && config('services.google_drive.credentials')) {
            try {
                app(GoogleDriveService::class)->delete($photo->google_drive_file_id);
            } catch (\Throwable) {
                // Legacy Drive proof: ignore Drive errors, the DB row is removed anyway.
            }
        }
    }

    /** The employee's own mutable V2 items, as options for the entry form and the "Pull into IPCR" dialog. */
    private function v2ItemOptions(User $user): array
    {
        return IpcrV2Record::with(['period', 'coreItems:id,ipcr_v2_id,label,success_indicator', 'supportItems:id,ipcr_v2_id,label,success_indicator', 'coreItems.milestones:id,ipcr_v2_core_item_id,title,due_date,status', 'supportItems.milestones:id,ipcr_v2_support_item_id,title,due_date,status'])
            ->where('user_id', $user->id)
            ->get()
            ->filter(fn (IpcrV2Record $r) => $r->isMutable())
            ->flatMap(function (IpcrV2Record $r) {
                $period = $r->period?->label ?? '—';
                $pullable = ! in_array($r->status, self::V2_TARGET_ONLY_STATUSES, true);
                $map = fn ($kind) => fn ($i) => [
                    'key'      => $kind . ':' . $i->id,
                    'kind'     => $kind,
                    'id'       => $i->id,
                    'label'    => $period . ' — ' . ($kind === 'core' ? 'Core: ' : 'Support: ') . $i->label . ($i->success_indicator ? ' — ' . $i->success_indicator : ''),
                    'pullable' => $pullable,
                    'milestones' => $i->milestones->map(fn ($m) => ['id' => $m->id, 'title' => $m->title, 'due_date' => $m->due_date?->toDateString(), 'status' => $m->status])->values(),
                    'period_start' => $r->period?->start_date?->toDateString(),
                    'period_end'   => $r->period?->end_date?->toDateString(),
                ];

                return $r->coreItems->map($map('core'))->concat($r->supportItems->map($map('support')));
            })->values()->all();
    }
    /**
     * "By target" board: each of the employee's open IPCR V2 items with its milestones and what has been logged against it.
     * Read-only data for the page; the milestone CRUD lives in IPCRV2\MilestoneController.
     */
    private function targetBoard(User $user): array
    {
        $records = IpcrV2Record::with([
            'period',
            'coreItems.milestones', 'supportItems.milestones',
        ])->where('user_id', $user->id)->get()->filter(fn (IpcrV2Record $r) => $r->isMutable());

        if ($records->isEmpty()) {
            return [];
        }

        $coreIds    = $records->flatMap->coreItems->pluck('id');
        $supportIds = $records->flatMap->supportItems->pluck('id');

        $entries = Accomplishment::where('user_id', $user->id)
            ->where(fn ($q) => $q->whereIn('ipcr_v2_core_item_id', $coreIds)->orWhereIn('ipcr_v2_support_item_id', $supportIds))
            ->get(['id', 'ipcr_v2_core_item_id', 'ipcr_v2_support_item_id', 'accomplishment_date', 'quantity']);

        // Notes the supervisor chose to share with this employee (private notes never leave the rater).
        $sharedNotes = \App\Models\IPCRV2\IpcrV2Observation::with('author:id,name')
            ->whereIn('ipcr_v2_id', $records->pluck('id'))->where('shared_with_ratee', true)
            ->orderByDesc('observed_on')->orderByDesc('id')->get();

        $stats = fn ($rows) => [
            'entries'  => $rows->count(),
            'quantity' => (float) $rows->sum('quantity'),
            'last'     => $rows->max(fn ($e) => $e->accomplishment_date->toDateString()),
        ];

        $map = function (string $kind, $items, IpcrV2Record $r) use ($entries, $stats, $sharedNotes) {
            $col = $kind === 'core' ? 'ipcr_v2_core_item_id' : 'ipcr_v2_support_item_id';

            return $items->map(fn ($i) => [
                'key'               => $kind . ':' . $i->id,
                'kind'              => $kind,
                'id'                => $i->id,
                'label'             => $i->label,
                'success_indicator' => $i->success_indicator,
                'target'            => $i->target,
                'weight_percent'    => $i->weight_percent,
                'period'            => $r->period?->label,
                'period_start'      => $r->period?->start_date?->toDateString(),
                'period_end'        => $r->period?->end_date?->toDateString(),
                'status'            => $r->status,
                'milestones'        => $i->milestones->map(fn ($m) => [
                    'id' => $m->id, 'title' => $m->title, 'due_date' => $m->due_date?->toDateString(),
                    'quantity' => $m->quantity !== null ? (float) $m->quantity : null,
                    'status' => $m->status, 'is_overdue' => $m->is_overdue,
                ])->values(),
                'progress'          => $stats($entries->where($col, $i->id)),
                'notes'             => $sharedNotes->where($col, $i->id)->map(fn ($o) => [
                    'id' => $o->id, 'date' => $o->observed_on->toDateString(), 'body' => $o->body, 'author' => $o->author?->name,
                ])->values(),
            ]);
        };

        return $records->flatMap(fn (IpcrV2Record $r) => $map('core', $r->coreItems, $r)->concat($map('support', $r->supportItems, $r)))->values()->all();
    }
}
