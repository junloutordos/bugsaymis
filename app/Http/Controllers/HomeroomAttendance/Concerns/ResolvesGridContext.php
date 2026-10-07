<?php

namespace App\Http\Controllers\HomeroomAttendance\Concerns;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Shared plumbing for the quarter-grid pages (Daily, Flag, Activities): the
 * current SY/term, the sections the user may open, and the one section a
 * request targets. Requires a $this->roster (RosterService).
 */
trait ResolvesGridContext
{
    /** @return array{User, SchoolYear, \Illuminate\Support\Collection} */
    private function shellContext(): array
    {
        $user = Auth::user();
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $sections = $this->roster->accessibleSections($user, $term->id, $sy->id);
        abort_if($sections->isEmpty(), 403, 'You have no homeroom advisory sections assigned.');

        return [$user, $sy, $sections];
    }

    private function shellSections($sections)
    {
        return $sections->map(fn (Section $s) => ['id' => $s->id, 'name' => $s->sectionname, 'level' => $s->levelid])->values();
    }

    /** @return array{User, SchoolYear, Section} */
    private function sectionContext(int $sectionId): array
    {
        $user = Auth::user();
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        return [$user, $sy, $this->roster->authorizedSection($user, $sectionId, $sy, $term)];
    }

    /** The signing adviser's name only when the printer actually advises this section. */
    private function advisoryUserFor(User $user, SchoolYear $sy, Section $section): ?User
    {
        $term = $this->roster->currentAcademicTerm($sy);

        return $this->roster->myAdvisorySections($user, $term->id, $sy->id)->contains('id', $section->id) ? $user : null;
    }

    private function sectionFromQuery(Request $request, $sections): int
    {
        $sectionId = (int) $request->query('section', $sections->first()->id);
        abort_unless($sections->pluck('id')->contains($sectionId), 403, 'You do not have access to that section.');

        return $sectionId;
    }
}
