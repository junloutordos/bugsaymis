<?php

namespace App\Http\Controllers\PerformanceManagement;

use App\Http\Controllers\Controller;
use App\Models\Committee as GlobalCommittee;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Committee;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\CommitteeTask;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use App\Services\FacultyLoading\CommitteeRosterService;
use App\Services\FacultyLoading\LoadComputationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CommitteeAssignmentController extends Controller
{
    public function __construct(
        private readonly LoadComputationService $loads,
        private readonly \App\Services\PerformanceManagement\CommitteeIpcrSyncService $ipcrSync,
        private readonly \App\Services\PerformanceManagement\CommitteeIpcrRatingService $ipcrRating,
        private readonly CommitteeRosterService $roster,
        private readonly \App\Services\PerformanceManagement\CommitteeNotificationService $notifications,
        private readonly \App\Services\Committee\CommitteeAccess $access,
        private readonly \App\Services\Committee\CommitteeMembershipLogger $membershipLog,
        private readonly \App\Services\PerformanceManagement\CommitteeTaskAutoSyncService $taskAutoSync = new \App\Services\PerformanceManagement\CommitteeTaskAutoSyncService(),
        private readonly \App\Services\PerformanceManagement\CommitteePdfService $pdfExport = new \App\Services\PerformanceManagement\CommitteePdfService(),
        private readonly \App\Services\PerformanceManagement\CommitteeExcelService $excelExport = new \App\Services\PerformanceManagement\CommitteeExcelService(),
    ) {}

    // ── List committee assignments ────────────────────────────────────────────

    public function index(Request $request): Response
    {
        // Open to any authenticated user with accomplishments.view OR
        // faculty_loading.manage (route middleware) — unlike FL's own former
        // index(), this is NOT faculty_loading.manage-only: PMS's original
        // CommitteePerformanceController::index() had no authorize() call at
        // all, scoping the catalog to each viewer's own committees instead.
        // That scoped-visibility behavior is preserved below for `catalog`;
        // the campus-wide `assignments`/`faculty` admin data stays
        // manage-only, gated by $canManage rather than a hard abort so a
        // non-admin viewer still gets the rest of the page.
        $user      = auth()->user();
        $canManage = $user->hasPermission('faculty_loading.manage');

        $currentTerm = AcademicTerm::where('is_current', true)->first();
        $termId      = $request->input('term_id', $currentTerm?->id);
        $facultyId   = $request->input('faculty_id');

        $assignments = $canManage
            ? FacultyCommitteeAssignment::with(['faculty:id,name', 'committee:id,name,code,parent_committee_id', 'academicTerm.schoolYear'])
                ->when($termId,    fn ($q) => $q->where('academic_term_id', $termId))
                ->when($facultyId, fn ($q) => $q->where('user_id', $facultyId))
                ->orderBy('user_id')
                ->get()
                ->map(fn ($a) => $this->mapAssignment($a))
            : collect();

        $terms = AcademicTerm::with('schoolYear')->orderByDesc('start_date')->get()
            ->map(fn ($t) => ['id' => $t->id, 'label' => $t->full_label, 'is_current' => $t->is_current]);

        $faculty = $canManage
            ? User::whereHas('roles', fn ($q) => $q->where('roles.name', 'Faculty'))->orderBy('name')->get(['id', 'name', 'position'])
            : collect();

        $currentYear = \App\Models\IPCRRatingPeriod::current()->value('year') ?? (int) now()->format('Y');
        $selectedFY  = $request->query('fiscal_year', (string) $currentYear);

        // Catalog: fully-qualified GlobalCommittee — needs forFiscalYear(),
        // which App\Models\FacultyLoading\Committee does not declare.
        $catalogQuery = GlobalCommittee::with(['head', 'members', 'workDistributionPlans', 'subCommittees.head', 'subCommittees.members', 'issuance:id,title,control_number,reference_number', 'revokedBy:id,name', 'amendedInto:id,name'])
            ->whereNull('parent_committee_id')
            ->when($selectedFY !== 'all', fn ($q) => $q->forFiscalYear((int) $selectedFY))
            ->when(! $request->boolean('show_revoked'), fn ($q) => $q->notRevoked());

        if (! $user->hasAnyPermission(['committees.view', 'committees.manage'])) {
            $catalogQuery->where(function ($q) use ($user) {
                $q->where('head_id', $user->id)
                  ->orWhereHas('members', fn ($mq) => $mq->where('users.id', $user->id))
                  ->orWhereHas('subCommittees', function ($sq) use ($user) {
                      $sq->where('head_id', $user->id)
                         ->orWhereHas('members', fn ($mq) => $mq->where('users.id', $user->id));
                  });
            });
        }

        $catalogRaw = $catalogQuery->orderBy('name')->get();
        $allCatalogIds = $catalogRaw->flatMap(fn ($c) => collect([$c->id])->merge($c->subCommittees->pluck('id')));
        $assignmentCounts = $termId
            ? FacultyCommitteeAssignment::whereIn('committee_id', $allCatalogIds)
                ->where('academic_term_id', $termId)->where('status', 'active')
                ->selectRaw('committee_id, COUNT(*) as cnt')->groupBy('committee_id')->pluck('cnt', 'committee_id')
            : collect();

        $mapMember = fn ($m) => [
            'id'    => $m->id,
            'name'  => $m->name,
            'pivot' => [
                'task'                => $m->pivot->task,
                'role'                => $m->pivot->role ?? 'member',
                'load_units_override' => $m->pivot->load_units_override !== null ? (float) $m->pivot->load_units_override : null,
            ],
        ];

        $catalog = $catalogRaw->map(fn ($c) => [
            'id' => $c->id, 'name' => $c->name, 'fiscal_year' => $c->fiscal_year,
            'head_id' => $c->head_id, 'head' => $c->head?->only('id', 'name'), 'description' => $c->description,
            'max_members' => $c->max_members,
            'scope_type' => $c->scope_type, 'school_year_id' => $c->school_year_id,
            'season_starts_at' => $c->season_starts_at?->toDateString(), 'season_ends_at' => $c->season_ends_at?->toDateString(),
            'so_number' => $c->so_number, 'issuance_id' => $c->issuance_id,
            'issuance' => $c->issuance ? ['id' => $c->issuance->id, 'label' => $c->issuance->display_number ?? $c->issuance->title] : null,
            'is_revoked' => $c->isRevoked(), 'revoked_at' => $c->revoked_at?->toIso8601String(),
            'revoked_by' => $c->revokedBy?->only('id', 'name'), 'revocation_reason' => $c->revocation_reason,
            'amended_from_committee_id' => $c->amended_from_committee_id,
            'amended_into' => $c->amendedInto ? ['id' => $c->amendedInto->id, 'name' => $c->amendedInto->name] : null,
            'chairperson_load_units' => (float) $c->chairperson_load_units,
            'member_load_units' => (float) $c->member_load_units,
            'default_submission_frequency' => $c->default_submission_frequency,
            'members' => $c->members->map($mapMember),
            'active_assignment_count' => $assignmentCounts->get($c->id, 0),
            'work_distribution_plans' => $c->workDistributionPlans->map(fn ($p) => ['id' => $p->id])->values(),
            'sub_committees' => $c->subCommittees->map(fn ($sub) => [
                'id' => $sub->id, 'name' => $sub->name, 'head_id' => $sub->head_id, 'head' => $sub->head?->only('id', 'name'),
                'chairperson_load_units' => (float) $sub->chairperson_load_units,
                'member_load_units' => (float) $sub->member_load_units,
                'active_assignment_count' => $assignmentCounts->get($sub->id, 0),
                'members' => $sub->members->map($mapMember),
            ])->values(),
        ]);

        $committees = Committee::active()
            ->with(['workDistributionPlans:id', 'subCommittees:id,name,code,chairperson_load_units,member_load_units,parent_committee_id,is_active'])
            ->whereNull('parent_committee_id')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'committee_type', 'chairperson_load_units', 'member_load_units', 'parent_committee_id'])
            ->map(fn ($c) => [
                'id'                     => $c->id,
                'name'                   => $c->name,
                'code'                   => $c->code,
                'committee_type'         => $c->committee_type,
                'chairperson_load_units' => (float) $c->chairperson_load_units,
                'member_load_units'      => (float) $c->member_load_units,
                'plan_ids'               => $c->workDistributionPlans->pluck('id')->toArray(),
                'sub_committees'         => $c->subCommittees
                    ->where('is_active', true)
                    ->map(fn ($s) => [
                        'id'                     => $s->id,
                        'name'                   => $s->name,
                        'code'                   => $s->code,
                        'chairperson_load_units' => (float) $s->chairperson_load_units,
                        'member_load_units'      => (float) $s->member_load_units,
                    ])->values(),
            ]);

        $plans = WorkDistributionPlan::orderBy('success_indicator')
            ->get(['id', 'success_indicator', 'rated_by']);

        return Inertia::render('PerformanceManagement/Committees/Index', [
            'assignments' => $assignments,
            'terms'       => $terms,
            'faculty'     => $faculty,
            'committees'  => $committees,
            'catalog'     => $catalog,
            'plans'       => $plans,
            'defaultPlanId' => self::defaultPlanId(),
            'currentTerm' => $currentTerm ? ['id' => $currentTerm->id, 'label' => $currentTerm->full_label] : null,
            'filters'     => $request->only(['term_id', 'faculty_id']),
            'users'       => User::employees()->select('id', 'name', 'position')->orderBy('name')->get(),
            'authUser'    => $user->only('id', 'name'),
            'canManage'   => $canManage,
            'canManageCatalog' => $user->hasPermission('committees.manage'),
            'fiscalYears' => \App\Models\IPCRRatingPeriod::query()->distinct()->orderByDesc('year')->pluck('year'),
            'selectedFiscalYear' => $selectedFY,
            'currentFiscalYear'  => $currentYear,
            'schoolYears' => \App\Models\FacultyLoading\SchoolYear::orderByDesc('id')->get(['id', 'name']),
            'showRevoked' => $request->boolean('show_revoked'),
        ]);
    }

    // ── Committee catalog CRUD (folded in from the retired CommitteePerformanceController) ──

    /** The plan every new committee starts with (system setting `committee.default_plan_id`), if it still exists. */
    public static function defaultPlanId(): ?int
    {
        $id = SystemSetting::find('committee.default_plan_id')?->value;

        return is_numeric($id) && WorkDistributionPlan::whereKey((int) $id)->exists() ? (int) $id : null;
    }

    public function storeCommittee(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('committees.manage'), 403);

        $validated = $this->validateCatalogPayload($request);

        $committee = GlobalCommittee::create([
            'name'              => $validated['name'],
            'head_id'           => $validated['head_id'] ?? null,
            'description'       => $validated['description'] ?? null,
            'fiscal_year'       => $validated['fiscal_year'] ?? null,
            'max_members'       => $validated['max_members'] ?? null,
            'scope_type'        => $validated['scope_type'] ?? GlobalCommittee::SCOPE_PERPETUAL,
            'school_year_id'    => $validated['school_year_id'] ?? null,
            'season_starts_at'  => $validated['season_starts_at'] ?? null,
            'season_ends_at'    => $validated['season_ends_at'] ?? null,
            'so_number'         => $validated['so_number'] ?? null,
            'issuance_id'       => $validated['issuance_id'] ?? null,
            'chairperson_load_units' => $validated['chairperson_load_units'] ?? 0,
            'member_load_units'      => $validated['member_load_units'] ?? 0,
            'default_submission_frequency' => $validated['default_submission_frequency'] ?? null,
        ]);

        // A form that sent no plan_ids at all (an API caller, an old tab) gets the default plan. An explicit empty
        // list means the person unticked it on purpose, and stays empty.
        $planIds = array_key_exists('plan_ids', $validated)
            ? $validated['plan_ids']
            : array_filter([self::defaultPlanId()]);
        $committee->workDistributionPlans()->sync($planIds ?? []);

        if (!empty($validated['has_subcommittees'])) {
            foreach ($validated['sub_committees'] ?? [] as $subData) {
                $sub = GlobalCommittee::create([
                    'name'                => $subData['name'],
                    'head_id'             => $subData['head_id'] ?? null,
                    'parent_committee_id' => $committee->id,
                    // Sub-committees never carry their own load-unit rate —
                    // they always inherit the parent's, resolved at create
                    // time (a real stored value, so loadUnitsFor() and the
                    // roster/assignment sync code work unchanged).
                    'chairperson_load_units' => $committee->chairperson_load_units,
                    'member_load_units'      => $committee->member_load_units,
                ]);
                $this->syncCatalogMembers($sub, $subData['member_ids'] ?? [], $subData['member_tasks'] ?? [], $subData['member_roles'] ?? [], $subData['member_load_overrides'] ?? []);
            }
        } else {
            $this->syncCatalogMembers($committee, $validated['member_ids'] ?? [], $request->input('member_tasks', []), $request->input('member_roles', []), $request->input('member_load_overrides', []));
        }

        $this->roster->reconcileCurrentTerm($committee);
        $this->ipcrSync->syncForCommittee($committee->id);
        $this->notifyRosterAdditions($committee, [], $validated['member_ids'] ?? [], $request->input('member_roles', []), $request->input('member_load_overrides', []));
        \App\Services\AuditLogger::logModelEvent($committee, 'created');

        return redirect()->back()->with('success', 'Committee created.');
    }

    public function updateCommittee(Request $request, GlobalCommittee $committee)
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('committees.manage'), 403);

        $validated = $this->validateCatalogPayload($request, $committee);

        $previousMemberIds = $committee->members()->pluck('users.id')->all();

        $committee->update([
            'name'              => $validated['name'],
            'head_id'           => $validated['head_id'] ?? null,
            'description'       => $validated['description'] ?? null,
            'fiscal_year'       => $validated['fiscal_year'] ?? null,
            'max_members'       => $validated['max_members'] ?? null,
            'scope_type'        => $validated['scope_type'] ?? $committee->scope_type,
            'school_year_id'    => $validated['school_year_id'] ?? null,
            'season_starts_at'  => $validated['season_starts_at'] ?? null,
            'season_ends_at'    => $validated['season_ends_at'] ?? null,
            'so_number'         => $validated['so_number'] ?? null,
            'issuance_id'       => $validated['issuance_id'] ?? null,
            'chairperson_load_units' => $validated['chairperson_load_units'] ?? 0,
            'member_load_units'      => $validated['member_load_units'] ?? 0,
            'default_submission_frequency' => $validated['default_submission_frequency'] ?? $committee->default_submission_frequency,
        ]);
        \App\Services\AuditLogger::logModelEvent($committee, 'updated');

        $committee->workDistributionPlans()->sync($validated['plan_ids'] ?? []);

        if (!empty($validated['has_subcommittees'])) {
            foreach ($validated['sub_committees'] ?? [] as $subData) {
                if (!empty($subData['id'])) {
                    $sub = GlobalCommittee::find($subData['id']);
                    if ($sub && $sub->parent_committee_id === $committee->id) {
                        $sub->update([
                            'name' => $subData['name'],
                            'head_id' => $subData['head_id'] ?? null,
                            'chairperson_load_units' => $committee->chairperson_load_units,
                            'member_load_units'      => $committee->member_load_units,
                        ]);
                        $this->syncCatalogMembers($sub, $subData['member_ids'] ?? [], $subData['member_tasks'] ?? [], $subData['member_roles'] ?? [], $subData['member_load_overrides'] ?? []);
                    }
                } else {
                    $sub = GlobalCommittee::create([
                        'name'                => $subData['name'],
                        'head_id'             => $subData['head_id'] ?? null,
                        'parent_committee_id' => $committee->id,
                        'chairperson_load_units' => $committee->chairperson_load_units,
                        'member_load_units'      => $committee->member_load_units,
                    ]);
                    $this->syncCatalogMembers($sub, $subData['member_ids'] ?? [], $subData['member_tasks'] ?? [], $subData['member_roles'] ?? [], $subData['member_load_overrides'] ?? []);
                }
            }

            // Cascade the parent's (possibly just-changed) load-unit rate to
            // every sub-committee, including any not present in this
            // request's sub_committees payload — a rate change on the
            // parent must propagate to the whole family, not only to the
            // rows this particular save happened to touch.
            $committee->subCommittees()->update([
                'chairperson_load_units' => $committee->chairperson_load_units,
                'member_load_units'      => $committee->member_load_units,
            ]);
        } else {
            $newMemberIds = $validated['member_ids'] ?? [];
            $this->syncCatalogMembers($committee, $newMemberIds, $request->input('member_tasks', []), $request->input('member_roles', []), $request->input('member_load_overrides', []));

            $this->notifyRosterAdditions($committee, $previousMemberIds, $newMemberIds, $request->input('member_roles', []), $request->input('member_load_overrides', []));
            $this->notifyRosterRemovals($committee, $previousMemberIds, $newMemberIds);
        }

        // A rename must reach the seats' own copies of the name, for this committee and its sub-committees.
        $renamed = [$committee->id => $this->roster->refreshNameCopies($committee->id, $committee->name)];
        foreach ($committee->subCommittees()->get(['id', 'name']) as $sub) {
            $renamed[$sub->id] = $this->roster->refreshNameCopies($sub->id, $sub->name);
        }

        $this->roster->reconcileCurrentTerm($committee);
        $this->ipcrSync->syncForCommittee($committee->id);
        foreach (array_keys(array_filter($renamed)) as $id) {
            if ($id !== $committee->id) {
                $this->ipcrSync->syncForCommittee($id);
            }
        }

        return redirect()->back()->with('success', 'Committee updated.');
    }

    /**
     * Shared validation for storeCommittee()/updateCommittee() — folds in
     * the lifecycle/scope model, SO number/issuance tagging, and
     * per-member role + load-unit override fields the merged catalog
     * modal now captures (replacing the retired standalone Assign
     * Committee modal).
     */
    private function validateCatalogPayload(Request $request, ?GlobalCommittee $committee = null): array
    {
        return $request->validate([
            'name'                              => 'required|string|max:255',
            'head_id'                            => 'nullable|exists:users,id',
            'description'                        => 'nullable|string',
            'fiscal_year'                        => 'nullable|integer|min:2000|max:2100',
            'max_members'                        => 'nullable|integer|min:1|max:255',
            'has_subcommittees'                  => 'boolean',
            'member_ids'                         => 'nullable|array',
            'member_ids.*'                       => 'exists:users,id',
            'member_tasks'                       => 'nullable|array',
            'member_roles'                       => 'nullable|array',
            'member_roles.*'                     => ['nullable', Rule::in(['member', 'secretary', 'co_chair'])],
            'member_load_overrides'              => 'nullable|array',
            'member_load_overrides.*'            => 'nullable|numeric|min:0|max:5',
            'plan_ids'                           => 'nullable|array',
            'plan_ids.*'                         => 'exists:work_distribution_plans,id',
            'scope_type'                         => ['nullable', Rule::in([GlobalCommittee::SCOPE_PERPETUAL, GlobalCommittee::SCOPE_SCHOOL_YEAR, GlobalCommittee::SCOPE_SEASONAL])],
            'school_year_id'                     => 'nullable|required_if:scope_type,' . GlobalCommittee::SCOPE_SCHOOL_YEAR . '|exists:school_years,id',
            'season_starts_at'                   => 'nullable|required_if:scope_type,' . GlobalCommittee::SCOPE_SEASONAL . '|date',
            'season_ends_at'                      => 'nullable|required_if:scope_type,' . GlobalCommittee::SCOPE_SEASONAL . '|date|after_or_equal:season_starts_at',
            'so_number'                          => 'nullable|string|max:100',
            'issuance_id'                        => 'nullable|exists:issuances,id',
            'chairperson_load_units'              => 'nullable|numeric|min:0|max:5',
            'member_load_units'                  => 'nullable|numeric|min:0|max:5',
            'default_submission_frequency'        => ['nullable', Rule::in(\App\Models\CommitteeTask::FREQUENCIES)],
            'sub_committees'                     => 'nullable|array',
            'sub_committees.*.id'                => 'nullable|exists:committees,id',
            'sub_committees.*.name'               => 'required_with:sub_committees|string|max:255',
            'sub_committees.*.head_id'            => 'nullable|exists:users,id',
            'sub_committees.*.member_ids'         => 'nullable|array',
            'sub_committees.*.member_ids.*'       => 'exists:users,id',
            'sub_committees.*.member_tasks'        => 'nullable|array',
            'sub_committees.*.member_roles'        => 'nullable|array',
            'sub_committees.*.member_load_overrides' => 'nullable|array',
        ]);
    }

    /** Sends assignment-added notifications for members newly present in the roster diff. */
    private function notifyRosterAdditions(GlobalCommittee $committee, array $previousMemberIds, array $newMemberIds, array $roles, array $loadOverrides): void
    {
        $addedIds = array_diff($newMemberIds, $previousMemberIds);
        if (empty($addedIds)) return;

        foreach (User::whereIn('id', $addedIds)->get() as $member) {
            $role      = in_array($roles[$member->id] ?? 'member', ['secretary', 'co_chair'], true) ? $roles[$member->id] : 'member';
            $roleLabel = $member->id === $committee->head_id ? 'chairperson' : $role;
            $loadUnits = (float) ($loadOverrides[$member->id] ?? $committee->loadUnitsFor($roleLabel));
            $this->notifications->assignmentAdded($committee, $member, $roleLabel, $loadUnits);
        }
    }

    /** Sends assignment-removed notifications for members dropped from the roster diff. */
    private function notifyRosterRemovals(GlobalCommittee $committee, array $previousMemberIds, array $newMemberIds): void
    {
        $removedIds = array_diff($previousMemberIds, $newMemberIds);
        if (empty($removedIds)) return;

        foreach (User::whereIn('id', $removedIds)->get() as $member) {
            $this->notifications->assignmentRemoved($committee, $member, 'member');
        }
    }

    /**
     * Revoke a committee — ends its lifecycle deliberately (distinct from
     * is_active/delete): sets revoked_at/revoked_by/revocation_reason,
     * deactivates every active assignment this term, and notifies every
     * currently-active member + the chairperson.
     */
    public function revokeCommittee(Request $request, GlobalCommittee $committee)
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('committees.manage'), 403);

        $data = $request->validate([
            'revocation_reason' => 'nullable|string|max:1000',
        ]);

        $affectedMembers = $this->performRevoke($committee, $user->id, $data['revocation_reason'] ?? null);

        $this->notifications->revoked($committee, $data['revocation_reason'] ?? null, $affectedMembers);

        return redirect()->back()->with('success', 'Committee revoked.');
    }

    /** Marks the committee revoked and deactivates this term's active assignments. Returns the members to notify. */
    private function performRevoke(GlobalCommittee $committee, int $byUserId, ?string $reason)
    {
        $affectedMembers = $committee->members()->get();

        $committee->update(['revoked_at' => now(), 'revoked_by' => $byUserId, 'revocation_reason' => $reason]);

        // Through the roster service so each seat's load row is removed and the member's IPCR items are re-synced.
        $this->roster->deactivateCommitteeSeats($committee);

        return $affectedMembers;
    }

    /**
     * Carry a committee over to a new fiscal year / school year / season: copies the setup, the roster with roles
     * and tasks (not term dates), the work-distribution plan links and the sub-committees. Optionally revokes the
     * previous one so load is not counted twice. Issuance code is not copied (it is unique per committee).
     */
    public function carryOver(Request $request, GlobalCommittee $committee)
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('committees.manage'), 403);
        abort_if($committee->isSubCommittee(), 422, 'Carry over the parent committee; its sub-committees come with it.');

        $data = $request->validate([
            'fiscal_year'       => 'nullable|integer|min:2000|max:2100',
            'name'              => 'nullable|string|max:255',
            'school_year_id'    => ['nullable', Rule::requiredIf($committee->scope_type === GlobalCommittee::SCOPE_SCHOOL_YEAR), 'exists:school_years,id'],
            'season_starts_at'  => ['nullable', Rule::requiredIf($committee->scope_type === GlobalCommittee::SCOPE_SEASONAL), 'date'],
            'season_ends_at'    => ['nullable', Rule::requiredIf($committee->scope_type === GlobalCommittee::SCOPE_SEASONAL), 'date', 'after_or_equal:season_starts_at'],
            'copy_members'      => 'boolean',
            'revoke_previous'   => 'boolean',
        ]);

        $copyMembers = $request->boolean('copy_members', true);

        $clone = function (GlobalCommittee $src, ?int $parentId) use ($data, $copyMembers, &$clone) {
            $new = GlobalCommittee::create([
                'name'                   => $parentId ? $src->name : ($data['name'] ?? $src->name),
                'head_id'                => $src->head_id,
                'description'            => $src->description,
                'fiscal_year'            => $data['fiscal_year'] ?? $src->fiscal_year,
                'max_members'            => $src->max_members,
                'parent_committee_id'    => $parentId,
                'scope_type'             => $src->scope_type,
                'school_year_id'         => $parentId ? $src->school_year_id : ($data['school_year_id'] ?? $src->school_year_id),
                'season_starts_at'       => $parentId ? $src->season_starts_at : ($data['season_starts_at'] ?? $src->season_starts_at),
                'season_ends_at'         => $parentId ? $src->season_ends_at : ($data['season_ends_at'] ?? $src->season_ends_at),
                'chairperson_load_units' => $src->chairperson_load_units,
                'member_load_units'      => $src->member_load_units,
                'default_submission_frequency' => $src->default_submission_frequency,
            ]);
            $new->workDistributionPlans()->sync($src->workDistributionPlans()->pluck('work_distribution_plans.id'));
            if ($copyMembers) {
                $rows = $src->members()->get()->mapWithKeys(fn ($m) => [$m->id => [
                    'task' => $m->pivot->task, 'role' => $m->pivot->role, 'load_units_override' => $m->pivot->load_units_override,
                ]])->all();
                $new->members()->sync($rows);
                foreach ($rows as $uid => $row) {
                    $this->membershipLog->record($new->id, (int) $uid, 'joined', $row['role'], null, 'Carried over from #' . $src->id);
                }
            }
            foreach ($src->subCommittees as $sub) {
                $clone($sub, $new->id);
            }

            return $new;
        };

        $committee->load(['subCommittees', 'workDistributionPlans']);
        $new = \DB::transaction(fn () => $clone($committee, null));

        if ($request->boolean('revoke_previous')) {
            $affected = $this->performRevoke($committee, $user->id, 'Carried over to committee #' . $new->id);
            $this->notifications->revoked($committee, 'Carried over to a new version of this committee.', $affected);
        }

        foreach ([$new, ...$new->subCommittees()->get()] as $c) {
            $this->roster->reconcileCurrentTerm($c);
            $this->ipcrSync->syncForCommittee($c->id);
        }
        \App\Services\AuditLogger::logModelEvent($new, 'created');

        return redirect()->route('pm-committees.show', $new->id)->with('success', 'Committee carried over.');
    }

    /** Set a member's term dates (roster tab). */
    public function updateMemberTerm(Request $request, Committee $committee, User $user): RedirectResponse
    {
        $gc = GlobalCommittee::findOrFail($committee->id);
        abort_unless($this->access->canManageRoster(auth()->user(), $gc), 403, 'Only the committee chairperson or an administrator can manage members.');

        $data = $request->validate([
            'term_starts_at' => 'nullable|date',
            'term_ends_at'   => 'nullable|date|after_or_equal:term_starts_at',
        ]);
        abort_unless($gc->members()->where('users.id', $user->id)->exists(), 404);

        $gc->members()->updateExistingPivot($user->id, ['term_starts_at' => $data['term_starts_at'] ?? null, 'term_ends_at' => $data['term_ends_at'] ?? null]);
        $this->membershipLog->record($gc->id, $user->id, 'term_updated', null, null, trim(($data['term_starts_at'] ?? '…') . ' → ' . ($data['term_ends_at'] ?? '…')));

        return back()->with('success', 'Term dates updated.');
    }

    /**
     * Amend a committee — creates a new versioned committee row that
     * replaces this one (amended_from_committee_id points the NEW row back
     * to the OLD row), instead of mutating history in place. The old row is
     * revoked as part of the same action. New name/description/etc. come
     * from the same catalog payload shape as store/update.
     */
    public function amendCommittee(Request $request, GlobalCommittee $committee)
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('committees.manage'), 403);

        $validated = $this->validateCatalogPayload($request, $committee);

        $affectedMembers = $committee->members()->get();

        $newCommittee = GlobalCommittee::create([
            'name'                     => $validated['name'],
            'head_id'                  => $validated['head_id'] ?? null,
            'description'              => $validated['description'] ?? null,
            'fiscal_year'               => $validated['fiscal_year'] ?? null,
            'max_members'               => $validated['max_members'] ?? null,
            'scope_type'                => $validated['scope_type'] ?? $committee->scope_type,
            'school_year_id'             => $validated['school_year_id'] ?? null,
            'season_starts_at'           => $validated['season_starts_at'] ?? null,
            'season_ends_at'             => $validated['season_ends_at'] ?? null,
            'so_number'                  => $validated['so_number'] ?? null,
            'issuance_id'                => $validated['issuance_id'] ?? null,
            'chairperson_load_units'     => $validated['chairperson_load_units'] ?? 0,
            'member_load_units'          => $validated['member_load_units'] ?? 0,
            'default_submission_frequency' => $validated['default_submission_frequency'] ?? null,
            'amended_from_committee_id'  => $committee->id,
        ]);

        $newCommittee->workDistributionPlans()->sync($validated['plan_ids'] ?? []);
        $this->syncCatalogMembers($newCommittee, $validated['member_ids'] ?? [], $request->input('member_tasks', []), $request->input('member_roles', []), $request->input('member_load_overrides', []));

        $committee->update([
            'revoked_at'        => now(),
            'revoked_by'        => $user->id,
            'revocation_reason' => 'Amended into committee #' . $newCommittee->id,
        ]);

        $this->roster->deactivateCommitteeSeats($committee);

        $this->roster->reconcileCurrentTerm($newCommittee);
        $this->ipcrSync->syncForCommittee($newCommittee->id);
        $this->notifications->amended($committee, $newCommittee, $affectedMembers);

        return redirect()->back()->with('success', 'Committee amended — a new version is now active.');
    }

    public function destroyCommittee(GlobalCommittee $committee)
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('committees.manage'), 403);

        // faculty_committee_assignments.committee_id has no FK — deleting
        // the committee alone leaves every assignment dangling, which in
        // turn leaves its synced EmployeeFunction row (and anything IPCR
        // V2 already materialized from it) stuck forever, since nothing
        // else ever re-checks whether committee_id still resolves to a
        // real committee. Clean up explicitly, in the same order the
        // single-assignment destroy() endpoint already uses, for every
        // affected assignment across this committee AND its sub-committees
        // (a sub-committee's own delete path already does this per-row via
        // this same method — deleting the parent must reach the same rows).
        $committeeIds = collect([$committee->id])
            ->merge(GlobalCommittee::where('parent_committee_id', $committee->id)->pluck('id'));

        $assignments = FacultyCommitteeAssignment::whereIn('committee_id', $committeeIds)->get();
        $affectedUserIds = $assignments->pluck('user_id')->unique();

        foreach ($assignments as $assignment) {
            $userId = $assignment->user_id;
            $termId = $assignment->academic_term_id;
            $laId   = $assignment->load_assignment_id;

            $assignment->delete();

            if ($laId) {
                LoadAssignment::destroy($laId);
            }

            $load = FacultyLoad::where('user_id', $userId)->where('academic_term_id', $termId)->first();
            if ($load) {
                $this->loads->syncLoad($load);
            }
        }

        // Re-sync each affected user's Employee Functions AFTER the
        // assignments are gone — EmployeeFunctionSyncService's own
        // "detach rows no longer represented" cleanup then correctly
        // drops the now-stale committee-sourced EmployeeFunction row
        // (still preserving it if any IPCR V2 item on it already has real
        // accomplishment data, per that service's existing rule).
        $functionSync = new \App\Services\EmployeeFunctionSyncService();
        foreach (User::whereIn('id', $affectedUserIds)->get() as $affectedUser) {
            $functionSync->syncFromFacultyLoading($affectedUser);
        }

        $committee->delete();
        return redirect()->back()->with('success', 'Committee deleted.');
    }

    // ── "My Committees" — the logged-in user's own committee memberships ─────
    // across every term they've held one, since one employee can belong to
    // several committees simultaneously. Self-service, no permission gate
    // beyond being authenticated (route middleware already requires
    // accomplishments.view|faculty_loading.manage, which every employee with
    // a committee membership already needs to reach this page in practice).

    public function myCommittees(Request $request): Response
    {
        $user = auth()->user();

        // Seats come from the catalog (head / roster pivot) so a member appears as soon as they are added, even
        // before the term assignment row has been materialized. Past terms come from the assignment history.
        $seatCommittees = GlobalCommittee::with(['parentCommittee:id,name', 'head:id,name'])
            ->where(function ($q) use ($user) {
                $q->where('head_id', $user->id)
                  ->orWhereHas('members', fn ($m) => $m->where('users.id', $user->id));
            })
            ->get();
        $pivot = \DB::table('committee_user')->where('user_id', $user->id)->get()->keyBy('committee_id');

        $currentTerm = AcademicTerm::where('is_current', true)->first();
        $assignments = FacultyCommitteeAssignment::with(['committee:id,name,code,parent_committee_id,scope_type,revoked_at', 'academicTerm.schoolYear'])
            ->where('user_id', $user->id)
            ->orderByDesc('academic_term_id')
            ->get();
        $ratings = $this->ipcrRating->resolveSupportItemsBatch($assignments);
        $currentAssignmentByCommittee = $assignments->where('academic_term_id', $currentTerm?->id)->keyBy('committee_id');

        // Seats granted only through a current-term assignment (e.g. created directly by Faculty Loading) still count.
        $assignmentOnlyIds = $currentAssignmentByCommittee->filter(fn ($a) => $a->status === 'active')->keys()->diff($seatCommittees->pluck('id'));
        if ($assignmentOnlyIds->isNotEmpty()) {
            $seatCommittees = $seatCommittees->concat(
                GlobalCommittee::with(['parentCommittee:id,name', 'head:id,name'])->whereIn('id', $assignmentOnlyIds)->get()
            );
        }

        $seatIds = $seatCommittees->pluck('id');

        // Open tasks assigned to me, per committee (count + soonest due date + overdue count).
        $taskRows = CommitteeTask::query()
            ->whereIn('committee_id', $seatIds)
            ->where('status', '<>', 'done')
            ->whereHas('assignees', fn ($q) => $q->where('users.id', $user->id))
            ->get(['id', 'committee_id', 'title', 'due_date'])
            ->groupBy('committee_id');

        $nextMeetings = \App\Models\CommitteeMeeting::upcoming()->whereIn('committee_id', $seatIds)
            ->orderBy('scheduled_at')->get(['id', 'committee_id', 'title', 'scheduled_at'])->groupBy('committee_id');

        $issuingIds = collect($this->access->issuingCommitteeIds($user));

        $current = $seatCommittees->map(function (GlobalCommittee $c) use ($user, $pivot, $currentAssignmentByCommittee, $taskRows, $nextMeetings, $issuingIds) {
            $p      = $pivot->get($c->id);
            $assn   = $currentAssignmentByCommittee->get($c->id);
            $isHead = $c->head_id === $user->id;
            $role   = $isHead ? 'chairperson' : ($p->role ?? $assn?->role ?? 'member');
            $tasks  = $taskRows->get($c->id, collect());
            $due    = $tasks->whereNotNull('due_date')->sortBy('due_date')->first();
            $next   = $nextMeetings->get($c->id)?->first();

            return [
                'committee_id'   => $c->id,
                'name'           => $c->name,
                'parent_name'    => $c->parentCommittee?->name,
                'head_name'      => $c->head?->name,
                'scope_type'     => $c->scope_type,
                'season_ends_at' => $c->season_ends_at?->toDateString(),
                'is_revoked'     => $c->isRevoked(),
                'role'           => $role,
                'is_chair'       => $isHead || in_array($role, ['chairperson', 'co_chair'], true),
                'load_units'     => (float) ($assn?->load_units ?? $p->load_units_override ?? $c->loadUnitsFor($role)),
                'term_ends_at'   => $p->term_ends_at ?? null,
                'open_tasks'     => $tasks->count(),
                'overdue_tasks'  => $tasks->filter(fn ($t) => $t->due_date && $t->due_date->isPast())->count(),
                'next_due'       => $due ? ['title' => $due->title, 'due_date' => $due->due_date->toDateString()] : null,
                'next_meeting'   => $next ? ['id' => $next->id, 'title' => $next->title, 'scheduled_at' => $next->scheduled_at->toIso8601String()] : null,
                'can_issue'      => $issuingIds->contains($c->id),
            ];
        })->sortBy([['is_revoked', 'asc'], ['name', 'asc']])->values();

        $currentIds = $seatCommittees->where('revoked_at', null)->pluck('id');
        $past = $assignments
            ->filter(fn ($a) => $a->academic_term_id !== $currentTerm?->id || ! $currentIds->contains($a->committee_id) || $a->status !== 'active')
            ->map(function ($a) use ($ratings) {
                $latest = $ratings->get($a->id)?->first();

                return [
                    'assignment_id'  => $a->id,
                    'committee_id'   => $a->committee_id,
                    'committee_name' => $a->committee?->name ?? $a->committee_name,
                    'is_revoked'     => $a->committee?->revoked_at !== null,
                    'role'           => $a->role,
                    'load_units'     => (float) $a->load_units,
                    'status'         => $a->status,
                    'term'           => $a->academicTerm ? ['id' => $a->academicTerm->id, 'label' => $a->academicTerm->full_label] : null,
                    'rating_status'  => $latest ? ['row_average' => $latest->row_average, 'ipcr_status' => $latest->ipcr->status ?? null] : null,
                ];
            })->values();

        $active = $current->where('is_revoked', false);

        return Inertia::render('PerformanceManagement/Committees/MyCommittees', [
            'current' => $current,
            'past'    => $past,
            'stats'   => [
                'active_seats'  => $active->count(),
                'chair_seats'   => $active->where('is_chair', true)->count(),
                'open_tasks'    => $active->sum('open_tasks'),
                'overdue_tasks' => $active->sum('overdue_tasks'),
                'total_load'    => round($active->sum('load_units'), 2),
                'upcoming_meetings' => $active->filter(fn ($c) => $c['next_meeting'])->count(),
            ],
            'currentTerm' => $currentTerm ? ['id' => $currentTerm->id, 'label' => $currentTerm->full_label] : null,
        ]);
    }

    private function syncCatalogMembers(GlobalCommittee $committee, array $memberIds, array $memberTasks, array $memberRoles = [], array $memberLoadOverrides = []): void
    {
        $previous          = $committee->members()->get()->keyBy('id');
        $previousMemberIds = $previous->keys()->all();

        $syncData = [];
        foreach ($memberIds as $userId) {
            $role = in_array($memberRoles[$userId] ?? 'member', ['secretary', 'co_chair'], true) ? $memberRoles[$userId] : 'member';
            $syncData[$userId] = [
                'task'                => $memberTasks[$userId] ?? null,
                'role'                => $role,
                // Keep existing term dates: the catalog modal does not edit them, and sync() would otherwise null them.
                'term_starts_at'      => $previous->get($userId)?->pivot->term_starts_at,
                'term_ends_at'        => $previous->get($userId)?->pivot->term_ends_at,
                'load_units_override' => isset($memberLoadOverrides[$userId]) && $memberLoadOverrides[$userId] !== ''
                    ? (float) $memberLoadOverrides[$userId]
                    : null,
            ];
        }
        $committee->members()->sync($syncData);

        foreach ($syncData as $userId => $row) {
            $before = $previous->get($userId);
            if (! $before) {
                $this->membershipLog->record($committee->id, (int) $userId, 'joined', $row['role']);
            } elseif (($before->pivot->role ?? 'member') !== $row['role']) {
                $this->membershipLog->record($committee->id, (int) $userId, 'role_changed', $row['role'], $before->pivot->role ?? 'member');
            }
        }
        foreach (array_diff($previousMemberIds, array_map('intval', $memberIds)) as $removedId) {
            $this->membershipLog->record($committee->id, (int) $removedId, 'left', null, $previous->get($removedId)?->pivot->role);
        }

        // Materialize each member's roster "task" text into a real board
        // task (idempotent — safe on every save), and unassign anyone
        // dropped from the roster from their auto-synced task(s).
        $actingUserId = auth()->id();
        foreach ($memberIds as $userId) {
            $taskText = $memberTasks[$userId] ?? null;
            $user     = User::find($userId);
            if ($user) {
                $this->taskAutoSync->syncMemberTask($committee, $user, $taskText, $actingUserId);
            }
        }
        foreach (array_diff($previousMemberIds, $memberIds) as $removedUserId) {
            $removedUser = User::find($removedUserId);
            if ($removedUser) {
                $this->taskAutoSync->unassignMember($committee, $removedUser);
            }
        }
    }

    // ── Add a single member to a committee's roster (from the Show page) ─────
    // Appends to the existing committee_user pivot (unlike the catalog
    // modal's syncCatalogMembers(), which replaces the WHOLE roster) —
    // Show page must never be able to accidentally drop every other member
    // by only knowing about the one it's adding.

    public function addMember(Request $request, Committee $committee): RedirectResponse
    {
        $currentTerm = AcademicTerm::where('is_current', true)->first();
        abort_if(! $currentTerm, 422, 'No current academic term is configured.');

        $globalCommittee = GlobalCommittee::findOrFail($committee->id);

        abort_unless(
            $this->access->canManageRoster(auth()->user(), $globalCommittee),
            403,
            'Only the committee chairperson or an administrator can manage members.'
        );

        $data = $request->validate([
            'user_id'            => 'required|integer|exists:users,id',
            'role'               => ['required', Rule::in(['member', 'secretary', 'co_chair'])],
            'task'               => 'nullable|string|max:255',
            'load_units_override' => 'nullable|numeric|min:0|max:5',
            'term_starts_at'     => 'nullable|date',
            'term_ends_at'       => 'nullable|date|after_or_equal:term_starts_at',
        ]);

        $alreadyMember = $globalCommittee->members()->where('users.id', $data['user_id'])->exists();
        abort_if($alreadyMember, 422, 'This user is already a member of this committee.');
        abort_if(
            $globalCommittee->max_members && $globalCommittee->members()->count() >= $globalCommittee->max_members,
            422,
            "This committee is full (maximum {$globalCommittee->max_members} members)."
        );

        $globalCommittee->members()->attach($data['user_id'], [
            'task'                => $data['task'] ?? null,
            'role'                => $data['role'],
            'load_units_override' => $data['load_units_override'] ?? null,
            'term_starts_at'      => $data['term_starts_at'] ?? null,
            'term_ends_at'        => $data['term_ends_at'] ?? null,
        ]);
        $this->membershipLog->record($globalCommittee->id, (int) $data['user_id'], 'joined', $data['role']);

        $this->roster->reconcileCurrentTerm($globalCommittee);
        $this->ipcrSync->syncForCommittee($committee->id);

        $member = User::find($data['user_id']);
        if ($member) {
            $loadUnits = (float) ($data['load_units_override'] ?? $committee->loadUnitsFor($data['role']));
            $this->notifications->assignmentAdded($globalCommittee, $member, $data['role'], $loadUnits);
            $this->taskAutoSync->syncMemberTask($globalCommittee, $member, $data['task'] ?? null, auth()->id());
        }

        \App\Services\AuditLogger::logModelEvent($globalCommittee, 'committee_member_added');

        return back()->with('success', 'Member added.');
    }

    // ── Remove a single member from a committee's roster (from the Show page) ──

    public function removeMember(Committee $committee, User $user): RedirectResponse
    {
        $currentTerm = AcademicTerm::where('is_current', true)->first();
        abort_if(! $currentTerm, 422, 'No current academic term is configured.');

        $globalCommittee = GlobalCommittee::findOrFail($committee->id);

        abort_unless(
            $this->access->canManageRoster(auth()->user(), $globalCommittee),
            403,
            'Only the committee chairperson or an administrator can manage members.'
        );

        abort_if($globalCommittee->head_id === $user->id, 422, 'This user is the committee head — change the Head field on the committee catalog first.');

        $previousRole = $globalCommittee->members()->where('users.id', $user->id)->first()?->pivot->role;
        $globalCommittee->members()->detach($user->id);
        $this->membershipLog->record($globalCommittee->id, $user->id, 'left', null, $previousRole);

        $this->roster->reconcileCurrentTerm($globalCommittee);
        $this->ipcrSync->syncForCommittee($committee->id);
        $this->notifications->assignmentRemoved($globalCommittee, $user, 'member');
        $this->taskAutoSync->unassignMember($globalCommittee, $user);

        \App\Services\AuditLogger::logModelEvent($globalCommittee, 'committee_member_removed');

        return back()->with('success', 'Member removed.');
    }

    // ── Committee detail / performance view ───────────────────────────────────

    public function show(Request $request, Committee $committee): Response
    {
        // Admins see everything; chairpersons and members see their own
        // committee (or its parent/subs). Everyone else is blocked below,
        // after membership is resolved.
        $currentTerm = AcademicTerm::where('is_current', true)->first();
        $termId      = $request->input('term_id', $currentTerm?->id);

        $terms = AcademicTerm::with('schoolYear')->orderByDesc('start_date')->get()
            ->map(fn ($t) => ['id' => $t->id, 'label' => $t->full_label, 'is_current' => $t->is_current]);

        $committee->load(['head:id,name,position', 'workDistributionPlans:id,success_indicator,rated_by']);

        $assignments = FacultyCommitteeAssignment::with(['faculty:id,name,position'])
            ->where('committee_id', $committee->id)
            ->where('academic_term_id', $termId)
            ->where('status', 'active')
            ->get();

        $authUser  = auth()->user();
        $canManage = $this->access->isAdmin($authUser);
        $gc        = GlobalCommittee::findOrFail($committee->id);

        // Chair authority comes from CommitteeAccess (head / roster role / term assignment, parent covers sub-committees).
        $isChairperson = $this->access->isChair($authUser, $gc);

        // Membership gate (route is open to view_own holders): admins,
        // chairpersons, this committee's assignees, and heads always pass.
        $isMember = $assignments->contains('user_id', $authUser->id)
            || $committee->head_id === $authUser->id
            || FacultyCommitteeAssignment::whereIn('committee_id', array_filter([$committee->id, $committee->parent_committee_id]))
                ->where('user_id', $authUser->id)
                ->where('status', 'active')
                ->exists();

        abort_unless($canManage || $isChairperson || $isMember || $this->access->canView($authUser, $gc), 403, 'You are not a member of this committee.');

        // Member-centric: each active assignment's own resolved IPCR V2
        // Support Item(s) for the current rating period — replaces the old
        // committee-level-tagged-plan grouping, which could disagree with
        // what EmployeeFunctionSyncService actually resolves per member
        // (it prefers the assignment's OWN tagged plans, falling back to
        // the committee's only when the assignment has none of its own).
        $ratingMap = $this->ipcrRating->resolveSupportItemsBatch($assignments);
        $members = $assignments->map(function ($a) use ($ratingMap, $authUser) {
            $items = $ratingMap->get($a->id, collect())->map(fn ($item) => [
                'id'                    => $item->id,
                'label'                 => $item->label,
                'success_indicator'     => $item->success_indicator,
                'target'                => $item->target,
                'actual_accomplishment' => $item->actual_accomplishment,
                'mov_link'              => $item->mov_link,
                'quality_rating'        => $item->quality_rating,
                'efficiency_rating'     => $item->efficiency_rating,
                'timeliness_rating'     => $item->timeliness_rating,
                'row_average'           => $item->row_average,
                'off_columns'           => $item->ipcr->usesRowRaters() ? app(\App\Services\IPCRV2\Rating\RowRaterView::class)->offColumns($item) : [],
                'ipcr_status'           => $item->ipcr->status,
                'row_raters'            => $item->ipcr->usesRowRaters(),
                // With row raters only the row's rater may rate it, and only while it is submitted.
                'can_rate'              => $item->ipcr->usesRowRaters()
                    ? $item->rater_id === $authUser->id && $item->ipcr->status === 'Submitted for Rating'
                    : $this->access->canRateAssignment($authUser, $a) && in_array($item->ipcr->status, ['Targets Approved', 'Submitted for Rating'], true),
                'chair_remarks'         => $item->chair_remarks,
                'chair_rated_at'        => $item->chair_rated_at?->toIso8601String(),
            ])->values();

            return [
                'assignment_id'  => $a->id,
                'user_id'        => $a->faculty->id,
                'user_name'      => $a->faculty->name,
                'user_position'  => $a->faculty->position,
                'role'           => $a->role,
                'is_chairperson' => $a->isChairperson(),
                'can_rate'       => $this->access->canRateAssignment($authUser, $a),
                'items'          => $items,
            ];
        });

        $globalCommittee = GlobalCommittee::with(['parentCommittee:id,name', 'revokedBy:id,name', 'amendedFrom:id,name', 'amendedInto:id,name', 'issuance:id,title,control_number,reference_number', 'members'])
            ->find($committee->id);

        // Roster tab: the authoritative catalog membership
        // (committee_user pivot — name/role/task/load override), merged
        // with each member's current-term FacultyCommitteeAssignment
        // status. This is intentionally NOT the same list as $members
        // above — $members is assignment-centric (built off
        // FacultyCommitteeAssignment, for IPCR V2 rating); a member can
        // exist in the catalog pivot before CommitteeRosterService has
        // materialized/synced their term assignment, and the roster tab
        // must still show them.
        $assignmentStatusByUserId = $assignments->pluck('status', 'user_id');
        $roster = ($globalCommittee?->members ?? collect())->map(fn ($m) => [
            'user_id'              => $m->id,
            'name'                 => $m->name,
            'position'             => $m->position,
            'role'                 => $m->pivot->role ?? 'member',
            'task'                 => $m->pivot->task,
            'load_units_override'  => $m->pivot->load_units_override !== null ? (float) $m->pivot->load_units_override : null,
            'effective_load_units' => (float) ($m->pivot->load_units_override ?? $committee->loadUnitsFor($m->pivot->role ?? 'member')),
            'term_starts_at'       => $m->pivot->term_starts_at,
            'term_ends_at'         => $m->pivot->term_ends_at,
            'is_head'               => $globalCommittee->head_id === $m->id,
            'term_status'          => $assignmentStatusByUserId->get($m->id, 'inactive'),
        ])->values();

        $auditTrail = \App\Models\AuditLog::where('auditable_type', GlobalCommittee::class)
            ->where('auditable_id', $committee->id)
            ->orWhere(function ($q) use ($committee) {
                $q->where('auditable_type', GlobalCommittee::class)
                  ->where(function ($sub) use ($committee) {
                      $sub->whereJsonContains('old_values->amended_into_committee_id', $committee->id)
                          ->orWhereJsonContains('new_values->amended_into_committee_id', $committee->id);
                  });
            })
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn ($log) => [
                'id'         => $log->id,
                'action'     => $log->action,
                'user_name'  => $log->user?->name ?? 'System',
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'created_at' => $log->created_at->toIso8601String(),
            ]);

        return Inertia::render('PerformanceManagement/Committees/Show', [
            'committee' => [
                'id'                     => $committee->id,
                'name'                   => $committee->name,
                'code'                   => $committee->code,
                'committee_type'         => $committee->committee_type,
                'description'            => $committee->description,
                'chairperson_title'      => $committee->chairperson_title,
                'chairperson_load_units' => (float) $committee->chairperson_load_units,
                'member_load_units'      => (float) $committee->member_load_units,
                'head'                   => $committee->head?->only('id', 'name', 'position'),
                'scope_type'             => $globalCommittee?->scope_type,
                'season_starts_at'       => $globalCommittee?->season_starts_at?->toDateString(),
                'season_ends_at'         => $globalCommittee?->season_ends_at?->toDateString(),
                'so_number'              => $globalCommittee?->so_number,
                'fiscal_year'            => $globalCommittee?->fiscal_year,
                'max_members'            => $globalCommittee?->max_members,
                'parent'                 => $globalCommittee?->parentCommittee ? ['id' => $globalCommittee->parentCommittee->id, 'name' => $globalCommittee->parentCommittee->name] : null,
                'issuance'               => $globalCommittee?->issuance ? ['id' => $globalCommittee->issuance->id, 'label' => $globalCommittee->issuance->display_number ?? $globalCommittee->issuance->title] : null,
                'is_revoked'             => $globalCommittee?->isRevoked() ?? false,
                'revoked_at'             => $globalCommittee?->revoked_at?->toIso8601String(),
                'revoked_by'             => $globalCommittee?->revokedBy?->only('id', 'name'),
                'revocation_reason'      => $globalCommittee?->revocation_reason,
                'amended_from'           => $globalCommittee?->amendedFrom ? ['id' => $globalCommittee->amendedFrom->id, 'name' => $globalCommittee->amendedFrom->name] : null,
                'amended_into'           => $globalCommittee?->amendedInto ? ['id' => $globalCommittee->amendedInto->id, 'name' => $globalCommittee->amendedInto->name] : null,
            ],
            'members'        => $members,
            'roster'         => $roster,
            'canManageRoster' => $this->access->canManageRoster($authUser, $gc),
            'availableUsers' => User::employees()
                ->whereNotIn('id', $roster->pluck('user_id'))
                ->select('id', 'name', 'position')
                ->orderBy('name')
                ->get(),
            'terms'          => $terms,
            'selectedTermId' => (int) $termId,
            'authUser'       => $authUser->only('id', 'name'),
            'isChairperson'  => $isChairperson,
            'canManage'      => $canManage,
            'auditTrail'     => $auditTrail,
            'tasks'            => \App\Models\CommitteeTask::with(['assignees:id,name', 'plan:id,success_indicator', 'period:id,label', 'updates.user:id,name', 'accomplishmentUpdates'])
                                    ->withCount('updates')
                                    ->where('committee_id', $committee->id)
                                    ->forPeriod(\App\Models\IPCRRatingPeriod::current()->value('id'))
                                    ->orderBy('sort_order')
                                    ->get()
                                    ->map(function (\App\Models\CommitteeTask $task) {
                                        $latest = $task->accomplishmentUpdates->first();

                                        return array_merge($task->toArray(), [
                                            'next_due_date'         => $task->nextDueDate()?->toDateString(),
                                            'latest_accomplishment' => $latest ? [
                                                'id'         => $latest->id,
                                                'body'       => $latest->body,
                                                'mov_link'   => $latest->mov_link,
                                                'created_at' => $latest->created_at->toIso8601String(),
                                            ] : null,
                                        ]);
                                    }),
            'boardMembers'     => $assignments->map(fn ($a) => $a->faculty->only('id', 'name'))->unique('id')->values(),
            'canManageBoard'   => app(\App\Services\CommitteeBoardService::class)->canManageBoard($authUser, GlobalCommittee::find($committee->id)),
            'defaultSubmissionFrequency' => $globalCommittee?->default_submission_frequency,
        ] + app(\App\Services\Committee\CommitteeHub::class)->extras($gc, $authUser));
    }

    // ── Check compliance status (JSON) ────────────────────────────────────────

    public function compliance(Request $request): JsonResponse
    {
        $this->authorize('faculty_loading.manage');

        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'term_id' => 'required|integer|exists:academic_terms,id',
        ]);

        return response()->json($this->loads->checkCommitteeCompliance($data['user_id'], $data['term_id']));
    }

    // ── Issuance search for the "Link Issuance" picker (JSON) ─────────────────

    public function searchIssuances(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => 'nullable|string|max:200']);

        $issuances = \App\Models\Issuance::query()
            ->where('status', 'released')
            ->whereNull('issuer_committee_id')
            ->when($data['q'] ?? null, fn ($q) => $q->where(function ($sub) use ($data) {
                $sub->where('title', 'like', "%{$data['q']}%")
                    ->orWhere('control_number', 'like', "%{$data['q']}%")
                    ->orWhere('reference_number', 'like', "%{$data['q']}%");
            }))
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'title', 'control_number', 'reference_number']);

        return response()->json($issuances->map(fn ($i) => [
            'id'    => $i->id,
            'label' => ($i->reference_number ?: $i->control_number) . ' — ' . $i->title,
        ]));
    }

    // ── Load-unit conflict check for a member being added/edited (JSON) ──────
    // Sums a member's active committee load_units for the term and flags
    // (soft warning, never a hard block) when it looks abnormally high.

    public function loadConflictCheck(Request $request): JsonResponse
    {
        $this->authorize('faculty_loading.manage');

        $data = $request->validate([
            'user_id'          => 'required|integer|exists:users,id',
            'term_id'          => 'required|integer|exists:academic_terms,id',
            'additional_units' => 'nullable|numeric|min:0|max:5',
            'exclude_committee_id' => 'nullable|integer',
        ]);

        $threshold = (float) config('committees.load_conflict_threshold', 3.0);

        $currentTotal = (float) FacultyCommitteeAssignment::where('user_id', $data['user_id'])
            ->where('academic_term_id', $data['term_id'])
            ->where('status', 'active')
            ->when($data['exclude_committee_id'] ?? null, fn ($q) => $q->where('committee_id', '!=', $data['exclude_committee_id']))
            ->sum('load_units');

        $projectedTotal = $currentTotal + (float) ($data['additional_units'] ?? 0);

        return response()->json([
            'current_total'   => round($currentTotal, 2),
            'projected_total' => round($projectedTotal, 2),
            'threshold'       => $threshold,
            'exceeds'         => $projectedTotal > $threshold,
        ]);
    }

    // ── Roster/compliance export ──────────────────────────────────────────────

    public function exportRosterPdf(Request $request, GlobalCommittee $committee)
    {
        $termId = $request->integer('term_id') ?: null;
        $bytes  = $this->pdfExport->exportRoster($committee, $termId);

        return response($bytes, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . str($committee->name)->slug() . '-roster.pdf"',
        ]);
    }

    public function exportRosterExcel(Request $request, GlobalCommittee $committee)
    {
        $termId = $request->integer('term_id') ?: null;
        $path   = $this->excelExport->exportRoster($committee, $termId);

        return response()->download($path, str($committee->name)->slug() . '-roster.xlsx')->deleteFileAfterSend(true);
    }

    // ── Create a committee assignment ─────────────────────────────────────────

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('faculty_loading.manage');

        $data = $request->validate([
            'user_id'          => 'required|exists:users,id',
            'school_year_id'   => 'required|exists:school_years,id',
            'academic_term_id' => 'required|exists:academic_terms,id',
            'committee_id'     => 'nullable|exists:committees,id',
            'committee_name'   => 'required|string|max:200',
            'role'             => ['required', Rule::in(['chairperson', 'co_chair', 'member', 'secretary'])],
            'load_units'       => 'required|numeric|min:0|max:5',
            'remarks'          => 'nullable|string|max:500',
            'plan_ids'         => 'nullable|array',
            'plan_ids.*'       => 'exists:work_distribution_plans,id',
        ]);

        $duplicate = FacultyCommitteeAssignment::where('user_id', $data['user_id'])
            ->where('academic_term_id', $data['academic_term_id'])
            ->where('status', 'active')
            ->when(
                $data['committee_id'],
                fn ($q) => $q->where('committee_id', $data['committee_id']),
                fn ($q) => $q->where('committee_name', $data['committee_name'])
            )
            ->exists();

        if ($duplicate) {
            return back()->withErrors([
                'committee_name' => 'This faculty member already has an active assignment for this committee this term.',
            ]);
        }

        $existingLoad = FacultyLoad::where('user_id', $data['user_id'])
            ->where('academic_term_id', $data['academic_term_id'])
            ->first();
        if ($existingLoad?->is_locked) {
            return back()->withErrors(['faculty_load_id' => 'This faculty load record is locked and cannot be modified.']);
        }

        if ($data['committee_id'] ?? null) {
            $committee = Committee::find($data['committee_id']);
            if ($committee) {
                if ($request->missing('load_units')) {
                    $data['load_units'] = $committee->loadUnitsFor($data['role']);
                }
                // Promote to committee head when chairperson
                if (in_array($data['role'], ['chairperson', 'co_chair'])) {
                    $committee->update(['head_id' => $data['user_id']]);
                }
            }
        }

        $load = $this->loads->findOrCreateFacultyLoad($data['user_id'], $data['school_year_id'], $data['academic_term_id']);

        // Only create a LoadAssignment row when this assignment actually
        // carries a unit load — a zero-unit committee assignment (e.g. a
        // plain "member" role with no configured load_units) has nothing
        // to reflect on the Faculty Load sheet. Creating one anyway gave
        // EmployeeFunctionSyncService a permanent load_assignment source
        // to re-derive from, so a manually deleted Employee Function for
        // this committee would silently reappear the next time anything
        // (roster edit, another member's change) re-triggered the sync.
        $assignment = (float) $data['load_units'] > 0
            ? LoadAssignment::create([
                'faculty_load_id'  => $load->id,
                'user_id'          => $data['user_id'],
                'school_year_id'   => $data['school_year_id'],
                'academic_term_id' => $data['academic_term_id'],
                'assignment_type'  => 'committee',
                'load_units'       => $data['load_units'],
                'description'      => "{$data['committee_name']} ({$data['role']})",
                'created_by'       => Auth::id(),
            ])
            : null;

        $created = FacultyCommitteeAssignment::create(array_merge(
            collect($data)->except('plan_ids')->all(),
            ['load_assignment_id' => $assignment?->id, 'status' => 'active']
        ));
        // The plans picked on this form belong to THIS member's seat. They no longer overwrite the committee-wide tag,
        // which every other member of the committee also inherits.
        if (! empty($data['plan_ids'])) {
            $created->workDistributionPlans()->sync($data['plan_ids']);
        }

        $this->loads->syncLoad($load);
        $this->ipcrSync->syncForUser(User::find($data['user_id']));

        return back()->with('success', 'Committee assignment added.');
    }

    // ── Update a committee assignment ─────────────────────────────────────────

    public function update(Request $request, FacultyCommitteeAssignment $committeeAssignment): RedirectResponse
    {
        $this->authorize('faculty_loading.manage');

        $load = FacultyLoad::where('user_id', $committeeAssignment->user_id)
            ->where('academic_term_id', $committeeAssignment->academic_term_id)
            ->first();
        if ($load?->is_locked) {
            return back()->withErrors(['faculty_load_id' => 'This faculty load record is locked and cannot be modified.']);
        }

        $data = $request->validate([
            'role'       => ['required', Rule::in(['chairperson', 'co_chair', 'member', 'secretary'])],
            'load_units' => 'required|numeric|min:0|max:5',
            'status'     => ['nullable', Rule::in(['active', 'inactive'])],
            'remarks'    => 'nullable|string|max:500',
            'plan_ids'   => 'nullable|array',
            'plan_ids.*' => 'exists:work_distribution_plans,id',
        ]);

        $committeeAssignment->update(collect($data)->except('plan_ids')->all());
        if (array_key_exists('plan_ids', $data)) {
            $committeeAssignment->workDistributionPlans()->sync($data['plan_ids'] ?? []);
        }

        if ($committeeAssignment->committee_id) {
            $committee = Committee::find($committeeAssignment->committee_id);
            if ($committee) {
                if (in_array($data['role'], ['chairperson', 'co_chair'])) {
                    $committee->update(['head_id' => $committeeAssignment->user_id]);
                }
            }
        }

        // Keep the LoadAssignment row's existence symmetric with load_units:
        // create one if units just became > 0 and none exists yet; drop it
        // if units just became 0 (mirrors store()'s creation gate, and the
        // deactivate()/destroy() cleanup elsewhere in this file/CommitteeRosterService).
        $hasUnits = (float) $data['load_units'] > 0;

        if ($committeeAssignment->load_assignment_id && ! $hasUnits) {
            LoadAssignment::destroy($committeeAssignment->load_assignment_id);
            $committeeAssignment->update(['load_assignment_id' => null]);
        } elseif ($committeeAssignment->load_assignment_id && $hasUnits) {
            LoadAssignment::where('id', $committeeAssignment->load_assignment_id)->update([
                'load_units'  => $data['load_units'],
                'description' => $committeeAssignment->committee_name . ' (' . $data['role'] . ')',
            ]);
        } elseif (! $committeeAssignment->load_assignment_id && $hasUnits) {
            $load = $load ?: $this->loads->findOrCreateFacultyLoad($committeeAssignment->user_id, $committeeAssignment->school_year_id, $committeeAssignment->academic_term_id);
            $newLa = LoadAssignment::create([
                'faculty_load_id'  => $load->id,
                'user_id'          => $committeeAssignment->user_id,
                'school_year_id'   => $committeeAssignment->school_year_id,
                'academic_term_id' => $committeeAssignment->academic_term_id,
                'assignment_type'  => 'committee',
                'load_units'       => $data['load_units'],
                'description'      => $committeeAssignment->committee_name . ' (' . $data['role'] . ')',
                'created_by'       => Auth::id(),
            ]);
            $committeeAssignment->update(['load_assignment_id' => $newLa->id]);
        }

        $load = FacultyLoad::where('user_id', $committeeAssignment->user_id)
            ->where('academic_term_id', $committeeAssignment->academic_term_id)
            ->first();
        if ($load) $this->loads->syncLoad($load);
        $this->ipcrSync->syncForUser($committeeAssignment->faculty);

        return back()->with('success', 'Committee assignment updated.');
    }

    // ── Remove a committee assignment ─────────────────────────────────────────

    public function destroy(FacultyCommitteeAssignment $committeeAssignment): RedirectResponse
    {
        $this->authorize('faculty_loading.manage');

        $load = FacultyLoad::where('user_id', $committeeAssignment->user_id)
            ->where('academic_term_id', $committeeAssignment->academic_term_id)
            ->first();
        if ($load?->is_locked) {
            return back()->withErrors(['faculty_load_id' => 'This faculty load record is locked and cannot be modified.']);
        }

        $userId = $committeeAssignment->user_id;
        $termId = $committeeAssignment->academic_term_id;
        $laId   = $committeeAssignment->load_assignment_id;

        $committeeAssignment->delete();

        if ($laId) LoadAssignment::destroy($laId);

        $load = FacultyLoad::where('user_id', $userId)->where('academic_term_id', $termId)->first();
        if ($load) $this->loads->syncLoad($load);
        $this->ipcrSync->syncForUser(User::find($userId));

        return back()->with('success', 'Committee assignment removed.');
    }

    // ── Rate a member (chairperson / admin only) — writes IPCR V2 ────────────
    // The chair records ratings + chair_remarks; the member's own accomplishment text and MOV are never overwritten.

    public function rateAssignment(Request $request, FacultyCommitteeAssignment $committeeAssignment): RedirectResponse
    {
        $user = auth()->user();

        abort_unless($committeeAssignment->status === 'active', 422, 'Only an active committee seat can be rated.');
        abort_unless(
            $this->access->canRateAssignment($user, $committeeAssignment),
            403,
            'Only the committee chairperson or an administrator can rate members, and nobody can rate their own seat.'
        );

        $data = $request->validate([
            'support_item_id'   => 'required|integer|exists:ipcr_v2_support_items,id',
            'remarks'           => 'nullable|string|max:1000',
            'quality_rating'    => 'required|integer|min:1|max:5',
            'efficiency_rating' => 'required|integer|min:1|max:5',
            'timeliness_rating' => 'required|integer|min:1|max:5',
        ]);

        $validItemIds = $this->ipcrRating->resolveSupportItems($committeeAssignment)->pluck('id');
        abort_unless($validItemIds->contains((int) $data['support_item_id']), 404, 'This item does not belong to this committee assignment.');

        $item = \App\Models\IPCRV2\IpcrV2SupportItem::findOrFail($data['support_item_id']);
        $rated = $this->ipcrRating->rate($item, $data, $user->id);

        if ($committeeAssignment->committee_id && $rated->row_average !== null) {
            $globalCommittee = GlobalCommittee::find($committeeAssignment->committee_id);
            if ($globalCommittee) {
                $this->notifications->ratingReceived($globalCommittee, $committeeAssignment->faculty, (float) $rated->row_average);
            }
        }

        return back()->with('success', 'Rating saved.');
    }

    /** Evidence for the rating dialog: the member's own IPCR text/MOV, their board accomplishment posts and linked diary entries. */
    public function assignmentEvidence(Request $request, FacultyCommitteeAssignment $committeeAssignment): JsonResponse
    {
        $user = auth()->user();
        abort_unless(
            $this->access->canRateAssignment($user, $committeeAssignment) || $committeeAssignment->user_id === $user->id,
            403
        );

        $items = $this->ipcrRating->resolveSupportItems($committeeAssignment);
        $item  = $request->filled('support_item_id') ? $items->firstWhere('id', (int) $request->input('support_item_id')) : $items->first();

        return response()->json($this->ipcrRating->evidenceFor($committeeAssignment, $item) + [
            'item' => $item ? [
                'id' => $item->id, 'label' => $item->label, 'success_indicator' => $item->success_indicator, 'target' => $item->target,
                'actual_accomplishment' => $item->actual_accomplishment, 'mov_link' => $item->mov_link,
                'chair_remarks' => $item->chair_remarks,
            ] : null,
        ]);
    }

    // ── Link / replace this assignment's own Work Distribution Plans ─────────
    // (distinct from the committee-level workDistributionPlans() tagging —
    // this lets one specific faculty member's committee assignment carry its
    // own plan links, e.g. when the assignment has no unit load and should
    // surface as a Support Function on their IPCR.)

    public function syncPlans(Request $request, FacultyCommitteeAssignment $committeeAssignment): RedirectResponse
    {
        $this->authorize('faculty_loading.manage');

        $data = $request->validate([
            'plan_ids'   => 'nullable|array',
            'plan_ids.*' => 'exists:work_distribution_plans,id',
        ]);

        $committeeAssignment->workDistributionPlans()->sync($data['plan_ids'] ?? []);

        return back()->with('success', 'Work Distribution Plans updated for this committee assignment.');
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function mapAssignment(FacultyCommitteeAssignment $a): array
    {
        return [
            'id'             => $a->id,
            'committee_id'   => $a->committee_id,
            'committee_name' => $a->committee_name,
            'role'           => $a->role,
            'load_units'     => (float) $a->load_units,
            'status'         => $a->status,
            'remarks'        => $a->remarks,
            'is_chairperson' => $a->isChairperson(),
            'plan_ids'       => $a->workDistributionPlans->pluck('id')->toArray(),
            'faculty'        => $a->faculty ? $a->faculty->only('id', 'name') : null,
            'committee'      => $a->committee ? ['id' => $a->committee->id, 'name' => $a->committee->name, 'code' => $a->committee->code, 'parent_committee_id' => $a->committee->parent_committee_id] : null,
            'term'           => $a->academicTerm ? ['id' => $a->academicTerm->id, 'label' => $a->academicTerm->full_label] : null,
        ];
    }
}
