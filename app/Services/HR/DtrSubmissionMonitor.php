<?php

namespace App\Services\HR;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\DtrSubmission;
use App\Models\User;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Per-employee submission status for the HR monitoring tab and the Division Chief / Academic Unit Head
 * read-only views, scoped by who is looking. Also the data source for reminders.
 */
class DtrSubmissionMonitor
{
    public function __construct(private DtrSubmissionService $svc, private IPCRWorkflowService $workflow) {}

    public function isHr(User $viewer): bool
    {
        return $viewer->isSuperAdmin() || $viewer->hasPermission('hr.dtr.view') || $viewer->hasPermission('hr.dtr.manage');
    }

    /** Employees the viewer may see, or null when they may see none. */
    public function scope(User $viewer): ?Builder
    {
        $q = User::employees()->where('status', 'active')
            ->whereIn('emp_category', array_merge(DtrSubmissionService::PLANTILLA, DtrSubmissionService::NON_PLANTILLA))
            ->with('division:id,division_name');

        if ($this->isHr($viewer)) {
            return $q;
        }

        $divisionIds = Division::where('division_chief_id', $viewer->id)->pluck('id');
        $syId = SchoolYear::where('is_current', true)->value('id');
        $unitIds = $syId
            ? AcademicUnit::active()->where('school_year_id', $syId)->where('head_user_id', $viewer->id)->pluck('id')
            : collect();

        if ($divisionIds->isEmpty() && $unitIds->isEmpty()) {
            return null;
        }

        // Teachers with no explicit unit are resolved to a head by office / teaching load; the head must see them too,
        // because escalations are sent to whoever that resolver names.
        $resolvedIds = $unitIds->isEmpty() ? collect() : User::employees()->where('status', 'active')
            ->whereIn('emp_category', DtrSubmissionService::TEACHING)->whereNull('academic_unit_id')->get()
            ->filter(fn (User $t) => $this->workflow->academicUnitHeadFor($t)?->id === $viewer->id)->pluck('id');

        return $q->where(function ($w) use ($divisionIds, $unitIds, $resolvedIds) {
            if ($divisionIds->isNotEmpty()) {
                $w->orWhereIn('division_id', $divisionIds);
            }
            if ($unitIds->isNotEmpty()) {
                $w->orWhere(fn ($t) => $t->whereIn('academic_unit_id', $unitIds)->whereIn('emp_category', DtrSubmissionService::TEACHING));
            }
            if ($resolvedIds->isNotEmpty()) {
                $w->orWhereIn('id', $resolvedIds);
            }
        });
    }

    public function canView(User $viewer): bool
    {
        return $this->scope($viewer) !== null;
    }

    /** @return Collection<int, array<string, mixed>> */
    public function rows(User $viewer, ?string $group = null, ?Carbon $asOf = null): Collection
    {
        $query = $this->scope($viewer);

        return $query ? $this->rowsFor($query->orderBy('name')->get(), $group, $asOf) : collect();
    }

    /** @param Collection<int, User> $employees */
    public function rowsFor(Collection $employees, ?string $group = null, ?Carbon $asOf = null): Collection
    {
        $today = ($asOf ?? now())->copy()->startOfDay();
        $subs = DtrSubmission::whereIn('user_id', $employees->pluck('id'))->get()->groupBy('user_id');
        $this->svc->preloadHolidays();
        $this->svc->preloadHires($employees->pluck('id'));

        $rows = $employees->map(function (User $u) use ($subs, $today, $group) {
            $g = $this->svc->groupFor($u);
            if (! $g || ($group && $g !== $group)) {
                return null;
            }
            $mine = $subs->get($u->id, collect());
            $period = $this->svc->nextPeriod($u, $mine);
            $refEnd = $this->svc->referenceEnd($u, $mine);
            $due = $this->svc->dueDate($u, $mine);
            $lockDate = $this->svc->lockDate($u, $mine);

            $lockedRow = $mine->first(fn ($r) => $r->locked_at && $r->date_to->gte($period['from']));
            $returned = $mine->first(fn ($r) => $r->status === 'returned' && $r->date_from->isSameDay($period['from']));
            $pending = $mine->where('status', 'submitted')->sortByDesc('date_to')->first();
            $last = $mine->whereIn('status', ['submitted', 'approved'])->sortByDesc('date_to')->first();
            $current = $mine->first(fn ($r) => $r->date_from->isSameDay($period['from']));

            $daysOverdue = $today->gt($due) ? (int) $due->diffInDays($today) : 0;
            $state = match (true) {
                (bool) $lockedRow                              => 'locked',
                (bool) $returned                               => 'returned',
                $daysOverdue > 0                               => 'overdue',
                $today->gte($due->copy()->subDays(2))          => 'due',
                $pending !== null                              => 'submitted',
                $last !== null                                 => 'approved',
                default                                        => 'not_due',
            };

            return [
                'user_id'         => $u->id,
                'name'            => $u->name,
                'emp_category'    => $u->emp_category,
                'group'           => $g,
                'division'        => $u->division?->division_name,
                'covered_through' => $this->svc->coveredThrough($u, $mine)->toDateString(),
                'period_from'     => $period['from']->toDateString(),
                'period_to'       => $refEnd->toDateString(),
                'due_date'        => $due->toDateString(),
                'lock_date'       => $lockDate->toDateString(),
                'days_overdue'    => $daysOverdue,
                'state'           => $state,
                'locked'          => (bool) $lockedRow,
                'locked_id'       => $lockedRow?->id,
                'submission_id'   => $pending?->id,
                'pending_review'  => $pending !== null,
                'last_from'       => $last?->date_from->toDateString(),
                'last_to'         => $last?->date_to->toDateString(),
                'last_status'     => $last?->status,
                'late_days'       => (int) ($last?->late_days ?? 0),
                'unlocked_at'     => $current?->unlocked_at?->toDateTimeString(),
            ];
        })->filter()->values();

        $this->svc->flushHolidays();
        $this->svc->flushHires();

        return $rows;
    }

    /** @return array<string,int> */
    public function counts(Collection $rows): array
    {
        $c = array_fill_keys(['not_due', 'due', 'overdue', 'submitted', 'approved', 'returned', 'locked'], 0);
        foreach ($rows as $r) {
            $c[$r['state']]++;
        }

        return $c;
    }
}
