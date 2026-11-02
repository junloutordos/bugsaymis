<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\GradingOption;
use App\Models\ClassRecord\StanineLookup;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Quiz\Quiz;
use App\Services\ClassRecord\ClassRecordMonitorScopeService;
use App\Services\ClassRecord\ClassRecordSignoffService;
use App\Services\ClassRecord\CoordinatorScopeService;
use App\Services\ClassRecord\GradingOptionScopeService;
use App\Services\ClassRecord\WatRuleService;
use App\Services\DigitalSignatureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ClassRecordPageController extends Controller
{
    public function __construct(
        private readonly GradingOptionScopeService $optionScope,
        private readonly ClassRecordMonitorScopeService $monitorScope,
        private readonly ClassRecordSignoffService $signoff,
        private readonly CoordinatorScopeService $coordinators,
    ) {
    }

    private function isAdmin(): bool
    {
        return Auth::user()->hasPermission('class-records.admin');
    }

    /**
     * GET /class-records-page  → renders the list Inertia page
     */
    public function index(Request $request)
    {
        $query = ClassRecord::with(['teacher:id,name', 'gradingOption:id,name', 'quarters'])
            ->orderByDesc('updated_at');

        if (! $this->isAdmin()) {
            // Own records plus those of any teacher this user currently covers (Access Control → Delegations).
            $userIds = Auth::user()->actingIds('class_records');
            // A Homeroom Coordinator also sees every record of the sections they manage (read-only, Setup editable).
            $coordinatedSectionIds = $this->coordinators->sectionIds(Auth::user());
            $query->where(function ($q) use ($userIds, $coordinatedSectionIds) {
                $q->whereIn('teacher_id', $userIds)
                    ->orWhereHas('coTeachers', fn ($ctq) => $ctq->whereIn('user_id', $userIds))
                    ->when($coordinatedSectionIds !== [], fn ($q2) => $q2->orWhereIn('section_id', $coordinatedSectionIds));
            });
        }

        if ($request->filled('school_year')) {
            $query->where('school_year', $request->query('school_year'));
        }
        $status = (string) $request->query('status', '');
        // The progress filters (draft, in_review, ...) are derived from quarter approvals after loading;
        // only the archive view is a stored status.
        if ($status === 'archived') {
            $query->where('status', 'archived');
        } else {
            // Active listing hides archived (soft-deleted) records; they are
            // reachable via the explicit ?status=archived filter for recovery.
            $query->where('status', '<>', 'archived');
        }

        $canFilterByUnit = $this->isAdmin() || $this->monitorScope->canMonitor(Auth::user());
        $filterOptions = $this->filterOptions(clone $query, $canFilterByUnit);

        $grade = (string) $request->query('grade', '');
        $sectionId = (int) $request->query('section_id', 0);
        $unitId = $canFilterByUnit ? (int) $request->query('unit', 0) : 0;
        $search = trim((string) $request->query('search', ''));

        if ($grade !== '') {
            // Section level, else the subject's own level for sectionless (cross-grade) records.
            $query->where(fn ($q) => $q
                ->whereHas('section', fn ($s) => $s->where('levelid', (int) $grade))
                ->orWhere(fn ($q2) => $q2->whereNull('section_id')
                    ->whereHas('subject', fn ($s) => $s->where('grade_level', (int) $grade))));
        }
        if ($sectionId) {
            $query->where('section_id', $sectionId);
        }
        if ($unitId) {
            $teacherInUnit = fn ($u) => $u->where('office_id', $unitId);
            $query->where(fn ($q) => $q
                ->whereHas('teacher', $teacherInUnit)
                ->orWhereHas('coTeachers', fn ($c) => $c->whereHas('user', $teacherInUnit)));
        }
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $query->where(fn ($q) => $q
                ->where('subject_name', 'like', $like)
                ->orWhere('category_label', 'like', $like)
                ->orWhere('year_level_section', 'like', $like)
                ->orWhere('school_year', 'like', $like)
                ->orWhereHas('teacher', fn ($t) => $t->where('name', 'like', $like)));
        }

        $service = app(\App\Services\ClassRecord\QuarterApprovalService::class);
        $perPage = \App\Support\PerPage::resolve(15);
        $page = max(1, (int) $request->query('page', 1));
        $derivedStatus = $status !== '' && $status !== 'archived';

        if ($derivedStatus) {
            // Progress is derived in PHP, so filter the (already SQL-narrowed) set first, then slice.
            $all = $query->get();
            $states = $service->stateMap($all);
            $all->each(function ($r) use ($states, $service) {
                $r->setAttribute('quarter_states', $states[$r->id] ?? []);
                $r->setAttribute('progress', $service->progressSummary($states[$r->id] ?? [], $r->status));
            });
            $all = $all->filter(fn ($r) => match ($status) {
                'in_review', 'submitted' => in_array($r->progress['key'], ['in_review', 'unlock'], true),
                'approved' => in_array('approved', $r->quarter_states, true),
                default => $r->progress['key'] === $status,
            })->values();
            $records = new \Illuminate\Pagination\LengthAwarePaginator(
                $all->forPage($page, $perPage)->values(), $all->count(), $perPage, $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );
        } else {
            $records = $query->paginate($perPage)->withQueryString();
            $states = $service->stateMap($records->getCollection());
            $records->getCollection()->each(function ($r) use ($states, $service) {
                $r->setAttribute('quarter_states', $states[$r->id] ?? []);
                $r->setAttribute('progress', $service->progressSummary($states[$r->id] ?? [], $r->status));
            });
        }

        $currentSY = SchoolYear::where('is_current', true)->first();
        $user = Auth::user();
        $isAdmin = $this->isAdmin();

        // Admins may assign any AUH's unit when creating an option; AUHs are
        // restricted to the unit(s) their own current-term designation covers.
        $unitDesignations = $isAdmin
            ? $this->optionScope->allAuhDesignations()
            : $this->optionScope->managedDesignations($user);

        return Inertia::render('ClassRecord/Index', [
            'classRecords' => $records,
            'filterOptions' => $filterOptions,
            'canFilterByUnit' => $canFilterByUnit,
            'gradingOptions' => $this->optionScope->selectableForUser($user),
            'managedGradingOptions' => $this->optionScope->manageableFor($user),
            'gradingOptionUnits' => $unitDesignations
                ->map(fn ($designation) => [
                    'id' => $designation->id,
                    'code' => $designation->code,
                    'name' => preg_replace('/^Academic Unit Head\s*-\s*/i', '', $designation->name),
                ])
                ->values(),
            // Subjects that share a class record across teachers (PE/Health/
            // Music) — offered as the per-leaf subject picker when a manager
            // is setting up a shared grading option's categories.
            'sharedGroupSubjects' => \App\Models\FacultyLoading\Subject::whereNotNull('subject_group')
                ->orderBy('grade_level')->orderBy('name')
                ->get(['id', 'name', 'subject_group', 'grade_level']),
            'isAdmin' => $isAdmin,
            // Teachers this user covers — drives the "Covering for …" teacher column and the create wizard.
            'coveredTeacherIds' => $isAdmin ? [] : $user->coveredUserIds('class_records'),
            'isCoordinator' => ! $isAdmin && $this->coordinators->isCoordinator($user),
            'canManageGradingOptions' => $this->optionScope->canManage($user),
            'filters' => $request->only(['school_year', 'status', 'grade', 'section_id', 'unit', 'search']),
            'currentSchoolYear' => $currentSY ? $currentSY->name : null,
            'hasPin' => ! empty($user->signature_pin),
            'signatureUri' => app(DigitalSignatureService::class)->getSignatureDataUri($user),
        ]);
    }

    /**
     * Dropdown choices drawn from the records this user can see (before the
     * grade/section/unit/search filters), so teachers only get options that apply.
     */
    private function filterOptions($visible, bool $withUnits): array
    {
        $rows = $visible->with(['section:id,levelid,sectionname', 'subject:id,grade_level', 'teacher:id,office_id', 'coTeachers.user:id,office_id'])
            ->get(['id', 'section_id', 'subject_id', 'teacher_id']);

        $gradeOf = fn ($r) => (int) ($r->section?->levelid ?? $r->subject?->grade_level ?? 0);

        $grades = $rows->map($gradeOf)->filter()->unique()->sort()->values();
        $sections = $rows->filter(fn ($r) => $r->section)->unique('section_id')
            ->map(fn ($r) => ['id' => $r->section_id, 'grade' => (int) $r->section->levelid, 'name' => $r->section->sectionname])
            ->sortBy(fn ($s) => sprintf('%02d-%s', $s['grade'], $s['name']))->values();

        $units = collect();
        if ($withUnits) {
            $officeIds = $rows->flatMap(fn ($r) => collect([$r->teacher?->office_id])
                ->merge($r->coTeachers->map(fn ($c) => $c->user?->office_id)))
                ->filter()->unique();
            $units = \App\Models\Office::whereIn('id', $officeIds)->orderBy('name')->get(['id', 'name']);
        }

        return ['grades' => $grades, 'sections' => $sections, 'units' => $units];
    }

    /**
     * GET /class-records-page/{id}  → renders the detail Inertia page
     */
    public function show(ClassRecord $classRecord)
    {
        $user = Auth::user();
        $isOwner = $classRecord->canEdit($user);
        $isMonitorView = ! $this->isAdmin() && ! $isOwner && $this->monitorScope->canView($user, $classRecord);
        abort_unless($isOwner || $isMonitorView, 403);

        $classRecord->load([
            'teacher:id,name,position',
            'coTeachers.subject:id,name',
            'coTeachers.user:id,name,position',
            'subject:id,name,subject_type,grade_level,academic_unit_id,has_ilp',
            'subject.academicUnit:id,code',
            'section:id,levelid,sectionname',
            'gradingOption.categories',
            'quarters.gradingOption.categories',
            'quarters.assessments.dates',
            'quarters.assessments.gradingCategory',
            'quarters.assessments.pendingDeletionRequest',
            'quarters.students',
        ]);

        // Expose the grading option in force per quarter (per-quarter override,
        // else the record default) so the UI can show/switch it per quarter.
        $defaultOptionId = $classRecord->grading_option_id;
        $classRecord->quarters->each(function ($qtr) use ($defaultOptionId) {
            $qtr->setAttribute('effective_grading_option_id', $qtr->grading_option_id ?? $defaultOptionId);
            $qtr->assessments->each(fn ($assessment) => $assessment->setAttribute(
                'activity_dates',
                $assessment->activityDateStrings()->all()
            ));
        });

        $currentSY = SchoolYear::where('is_current', true)->first();
        $isCurrentSY = $currentSY && $classRecord->school_year_id === $currentSY->id;

        $classRecord->setAttribute('can_change_grading_option', $classRecord->canChangeGradingOption($this->isAdmin()));

        // Weekdays each subject on this record meets this section per the
        // class schedule — drives the Setup datepicker's disabled days.
        // Keyed by subject_id so a shared PEHM record's co-teachers are each
        // checked against THEIR OWN subject's schedule, not the record
        // creator's — PE, Health, and Music can (and normally do) meet the
        // section on different days. Empty for a subject = no schedule
        // plotted yet, so the picker disables nothing for it (fail-open,
        // mirrors WatRuleService::meetsOnDate()).
        $scheduleSubjectIds = $classRecord->coTeachers->isNotEmpty()
            ? $classRecord->coTeachers->pluck('subject_id')->filter()->unique()->values()
            : collect([$classRecord->subject_id])->filter();
        $scheduledDaysBySubject = $scheduleSubjectIds->mapWithKeys(function ($subjectId) use ($classRecord) {
            $days = $classRecord->section_id
                ? ClassSchedule::where('section_id', $classRecord->section_id)
                    ->where('subject_id', $subjectId)
                    ->where('school_year_id', $classRecord->school_year_id)
                    ->distinct()
                    ->pluck('day_of_week')
                    ->values()
                    ->all()
                : [];

            return [(string) $subjectId => $days];
        });
        // Backward-compatible flat prop for the record's own default subject
        // (non-shared records — the overwhelming majority — only ever have
        // one entry anyway).
        $scheduledDays = $scheduledDaysBySubject->get((string) $classRecord->subject_id, []);

        // Other class records by the same teacher for the same subject (for copy-from-section feature).
        // Archived records are excluded — they're soft-deleted and must never resurface as a copy source.
        $sameSubjectRecords = ClassRecord::with([
                'coTeachers',
                'gradingOption.categories',
                'quarters.gradingOption.categories',
                'quarters.assessments:id,class_record_quarter_id,grading_category_id',
            ])
            ->where('id', '!=', $classRecord->id)
            ->where('status', '<>', 'archived')
            ->when(
                $classRecord->subject_id,
                fn ($q) => $q->where('subject_id', $classRecord->subject_id),
                fn ($q) => $q->whereRaw('LOWER(subject_name) = LOWER(?)', [$classRecord->subject_name]),
            )
            ->orderByDesc('school_year')
            ->get(['id', 'teacher_id', 'subject_id', 'section_id', 'grading_option_id', 'school_year_id', 'subject_name', 'year_level_section', 'school_year'])
            ->filter(fn (ClassRecord $record) => $record->canEdit($user)
                && (int) $record->section_id !== (int) $classRecord->section_id)
            ->values();

        // Same teacher + subject in other homerooms: a plot lands in all of them, so their class days gate the picker too.
        $siblingSchedules = app(\App\Services\ClassRecord\AssessmentPlottingService::class)
            ->siblingRecords($classRecord)
            ->map(fn (ClassRecord $record) => [
                'label' => $record->year_level_section,
                'wat' => app(\App\Services\ClassRecord\WatLockService::class)->weekFlags($record->section_id, (int) $record->school_year_id),
                'days' => ClassSchedule::where('section_id', $record->section_id)
                    ->where('subject_id', $record->subject_id)
                    ->where('school_year_id', $record->school_year_id)
                    ->distinct()->pluck('day_of_week')->values()->all(),
            ])
            ->values();

        $isAdmin = $this->isAdmin();
        $isCategoryScoped = ! $isAdmin && $classRecord->coTeachers->isNotEmpty();
        $sourceQuarters = $classRecord->quarters->keyBy('quarter');
        $sourceOwnedCategoryIds = collect(range(1, 4))->mapWithKeys(function (int $number) use ($classRecord, $user) {
            $quarter = $classRecord->quarters->firstWhere('quarter', $number);
            $option = $quarter?->gradingOption ?? $classRecord->gradingOption;

            return [$number => $option?->leafCategories()
                ->filter(fn ($category) => $classRecord->canEdit($user, $category->subject_id))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all() ?? []];
        });

        $sameSubjectRecords->each(function (ClassRecord $record) use (
            $user,
            $isAdmin,
            $isCategoryScoped,
            $sourceQuarters,
            $sourceOwnedCategoryIds
        ) {
            $record->setAttribute('apply_quarters', collect(range(1, 4))->map(function (int $number) use (
                $record,
                $user,
                $isAdmin,
                $isCategoryScoped,
                $sourceQuarters,
                $sourceOwnedCategoryIds
            ) {
                $quarter = $record->quarters->firstWhere('quarter', $number);
                $option = $quarter?->gradingOption ?? $record->gradingOption;
                $assessments = $quarter?->assessments ?? collect();
                $editableCategoryIds = $option?->leafCategories()
                    ->filter(fn ($category) => $record->canEdit($user, $category->subject_id))
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all() ?? [];

                $sourceAssessments = $sourceQuarters->get($number)?->assessments ?? collect();
                if ($isCategoryScoped) {
                    $ownedIds = $sourceOwnedCategoryIds->get($number, []);
                    $sourceAssessments = $sourceAssessments->filter(
                        fn ($assessment) => in_array((int) $assessment->grading_category_id, $ownedIds, true)
                    );
                }

                $scheduleConflicts = [];
                if (! $isAdmin) {
                    foreach ($sourceAssessments as $assessment) {
                        foreach ($assessment->activityDateStrings() as $date) {
                            if (WatRuleService::isExamExempt(
                                $assessment->assessment_type,
                                $record->school_year_id,
                                $number,
                                $date,
                            )) {
                                continue;
                            }
                            if (WatRuleService::meetsOnDate(
                                $record->subject_id,
                                $record->section_id,
                                $record->school_year_id,
                                $date,
                            ) === false) {
                                $scheduleConflicts[] = $date;
                            }
                        }
                    }
                }

                return [
                    'number' => $number,
                    'is_locked' => (bool) ($quarter?->is_locked ?? false),
                    'effective_grading_option_id' => $quarter?->grading_option_id ?? $record->grading_option_id,
                    'assessment_count' => $assessments->count(),
                    'assessment_category_ids' => $assessments->pluck('grading_category_id')
                        ->map(fn ($id) => (int) $id)->unique()->values()->all(),
                    'editable_category_ids' => $editableCategoryIds,
                    'schedule_conflicts' => array_values(array_unique($scheduleConflicts)),
                ];
            })->values()->all());
        });

        // Sibling records splitting this exact subject+section+teacher+SY into
        // separate categories (e.g. STEM Research "Ongoing" vs "Completed") —
        // used by the roster tab's Transfer action.
        $siblings = $classRecord->siblingsQuery()->get(['id', 'subject_name', 'category_label']);

        // Working on this record only because the owner is covered by this user (Access Control → Delegations).
        $coveringFor = ! $this->isAdmin() && $classRecord->isCoveredBy($user)
            ? $classRecord->teacher?->name
            : null;
        $optionOwner = $coveringFor !== null ? ($classRecord->teacher ?? $user) : $user;

        return Inertia::render('ClassRecord/Show', [
            'classRecord' => $classRecord,
            'isAdmin' => $this->isAdmin(),
            'coveringFor' => $coveringFor,
            'isMonitorView' => $isMonitorView,
            // Homeroom Coordinator: read-only everywhere except the Setup tab.
            'canEditSetup' => $isMonitorView && $classRecord->isCoordinatorOnly($user),
            'hasPin' => ! empty($user->signature_pin),
            'panel' => app(\App\Services\ClassRecord\QuarterApprovalService::class)->panel($classRecord, $user),
            'gradingOptions' => $classRecord->subject
                ? $this->optionScope->selectableForSubject($classRecord->subject, $optionOwner)
                : GradingOption::with('categories')
                    ->whereNull('owner_designation_id')
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->get(),
            'stanineLookup' => StanineLookup::orderByDesc('percentage')->get(['percentage', 'grade_equivalent', 'adjectival_equivalent']),
            'gradingScheme' => $classRecord->gradingScheme(),
            'isCurrentSY' => $isCurrentSY,
            'currentSYName' => $currentSY?->name,
            'sameSubjectRecords' => $sameSubjectRecords,
            'siblings' => $siblings,
            'scheduledDays' => $scheduledDays,
            'scheduledDaysBySubject' => $scheduledDaysBySubject,
            'siblingSchedules' => $siblingSchedules,
            'siblingPlotExempt' => \App\Services\ClassRecord\SiblingPlotExemption::subjectId($classRecord->subject_id),
            // Reviewed (locked) weeks and coordinator-opened revision windows of this section's WAT —
            // lets the date pickers grey out / unblock dates; the server re-checks every write.
            'watWeeks' => app(\App\Services\ClassRecord\WatLockService::class)
                ->weekFlags($classRecord->section_id, (int) $classRecord->school_year_id),
            'canOverrideWatLock' => (bool) Auth::user()?->isSuperAdmin(),
            // Open reschedule requests of this record (Setup tab marks the date and hides its Reschedule button)
            'watReschedules' => \App\Models\ClassRecord\WatReschedule::where('class_record_id', $classRecord->id)
                ->where('status', \App\Models\ClassRecord\WatReschedule::STATUS_PENDING)
                ->get(['class_record_assessment_id', 'from_date', 'to_date'])
                ->map(fn ($r) => ['assessment_id' => (int) $r->class_record_assessment_id, 'from_date' => $r->from_date->toDateString(), 'to_date' => $r->to_date->toDateString()])
                ->values()->all(),
            'rescheduleReasons' => \App\Models\ClassRecord\WatReschedule::REASONS,
            'quizzes' => Quiz::where('source_type', 'class_record')
                ->where('source_id', $classRecord->id)
                ->withCount('questions')
                ->get()
                ->map(fn ($q) => ['id' => $q->id, 'title' => $q->title, 'status' => $q->status, 'question_count' => $q->questions_count]),
        ]);
    }
}
