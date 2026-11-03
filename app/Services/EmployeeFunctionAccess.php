<?php

namespace App\Services;

use App\Models\Division;
use App\Models\EmployeeFunctionCatalog;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\Office;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Decides which employees a caller may view/manage Core & Support Functions
 * for. HR (employee_functions.manage) and Administrator are unrestricted;
 * Division Chiefs, Unit Heads and Academic Unit Heads are limited to the
 * employees under what they head (union if they head several), and nobody
 * but HR/Administrator may edit their own functions.
 */
class EmployeeFunctionAccess
{
    public function isUnrestricted(User $actor): bool
    {
        return $actor->isSuperAdmin() || $actor->hasPermission('employee_functions.manage');
    }

    public function isHead(User $actor): bool
    {
        return $this->divisionIds($actor)->isNotEmpty()
            || $this->officeIds($actor)->isNotEmpty()
            || $this->unitIds($actor)->isNotEmpty();
    }

    /** Whether the caller may open the Employee Functions page at all. */
    public function canAccessPage(User $actor): bool
    {
        return $this->isUnrestricted($actor) || $this->isHead($actor);
    }

    /** Anyone who can open the page can use the catalogue; Academic Unit Heads only see entries that reach Teaching staff. */
    public function canUseCatalogue(User $actor): bool
    {
        return $this->canAccessPage($actor);
    }

    /** The `applies_to` values this caller may see and apply. */
    public function catalogueAppliesTo(User $actor): array
    {
        if ($this->isUnrestricted($actor) || $this->divisionIds($actor)->isNotEmpty() || $this->officeIds($actor)->isNotEmpty()) {
            return EmployeeFunctionCatalog::APPLIES_TO;
        }

        return $this->unitIds($actor)->isNotEmpty()
            ? [EmployeeFunctionCatalog::APPLIES_TEACHING, EmployeeFunctionCatalog::APPLIES_BOTH]
            : [];
    }

    public function canApplyCatalogueEntry(User $actor, EmployeeFunctionCatalog $entry): bool
    {
        return in_array($entry->effectiveAppliesTo(), $this->catalogueAppliesTo($actor), true);
    }

    /** Employee ids the caller may reach; null means unrestricted. */
    public function employeeIdsFor(User $actor): ?Collection
    {
        if ($this->isUnrestricted($actor)) {
            return null;
        }

        return $this->headScopeQuery($actor)->pluck('id');
    }

    /** Active employees the caller may reach. */
    public function scopedQuery(User $actor): Builder
    {
        $query = User::employees()->where('status', '<>', 'inactive');

        if ($this->isUnrestricted($actor)) {
            return $query;
        }

        return $query->whereIn('users.id', $this->headScopeQuery($actor)->select('users.id'));
    }

    public function canManage(User $actor, User $target): bool
    {
        if ($this->isUnrestricted($actor)) {
            return true;
        }

        if ($actor->id === $target->id) {
            return false;
        }

        return $this->headScopeQuery($actor)->whereKey($target->id)->exists();
    }

    private function headScopeQuery(User $actor): Builder
    {
        $divisionIds = $this->divisionIds($actor);
        $officeIds = $this->officeIds($actor);
        $unitIds = $this->unitIds($actor);

        return User::employees()
            ->where('status', '<>', 'inactive')
            ->where('users.id', '<>', $actor->id)
            ->where(function (Builder $q) use ($divisionIds, $officeIds, $unitIds) {
                $q->whereRaw('1 = 0')
                    ->when($divisionIds->isNotEmpty(), fn ($q) => $q->orWhereIn('division_id', $divisionIds))
                    ->when($officeIds->isNotEmpty(), fn ($q) => $q->orWhereIn('office_id', $officeIds))
                    ->when($unitIds->isNotEmpty(), fn ($q) => $q->orWhereIn('academic_unit_id', $unitIds));
            });
    }

    // Only active divisions / academic units count, matching the isAUH shared prop.
    private function divisionIds(User $actor): Collection
    {
        return Division::where('division_chief_id', $actor->id)->where('status', 'active')->pluck('id');
    }

    private function officeIds(User $actor): Collection
    {
        return Office::where('unit_head', $actor->id)->pluck('id');
    }

    private function unitIds(User $actor): Collection
    {
        return AcademicUnit::where('head_user_id', $actor->id)->where('is_active', true)->pluck('id');
    }
}
