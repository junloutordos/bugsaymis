<?php

namespace App\Services\SCM;

use App\Models\FacultyLoading\Section;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\PersonNameFormatter;

/**
 * Turns the signatory rows into the names printed on a packet. A row linked to an account (user_id) always prints
 * that person; otherwise "auto" takes the name from the school's own records (designations, division chiefs, the
 * grade-range coordinator of the section) so the signature blocks follow staff changes, "manual" keeps the typed name,
 * and an auto row nobody currently holds falls back to its typed name.
 *
 * A role can have several rows scoped by grade level (the Student Conduct Officer differs for Grades 7–9 and 10–12):
 * only the row covering the packet's grade is returned, under the shared base role key.
 */
class ScmSignatoryResolver
{
    /** Office lookups already made by this instance (one inbox/panel build resolves many packets of the same term). */
    private array $memo = [];

    public function __construct(
        private ScmOrgDirectory $org,
        private PersonNameFormatter $names,
    ) {
    }

    /**
     * @return list<array{role_key:string,name:string,title:string,source:string,user_id:?int}> source = linked|auto|manual|fallback
     */
    public function resolve(int $sectionId, int $schoolYearId): array
    {
        $termId = $this->org->termId($schoolYearId);
        $level = $sectionId > 0 ? (int) Section::whereKey($sectionId)->value('levelid') : null;
        $out = [];
        foreach (ScmSignatory::orderBy('sort')->get() as $row) {
            if ($level && ! $this->covers($row, $level)) {
                continue;
            }
            $key = $row->base_role ?: $row->role_key;
            $user = $this->holder($row, $sectionId, $termId);
            if ($row->user_id && $user) {
                [$name, $source] = [$this->names->formal($user), 'linked'];
            } elseif ($row->mode === 'manual') {
                [$name, $source] = [$row->display_name, 'manual'];
            } elseif ($user) {
                [$name, $source] = [$this->names->formal($user), 'auto'];
            } else {
                [$name, $source] = [$row->display_name, 'fallback'];
            }
            $out[] = [
                'role_key' => $key, 'name' => $name, 'title' => $row->title, 'source' => $source,
                'user_id' => in_array($source, ['linked', 'auto'], true) ? $user?->id : null,
            ];
        }

        return $out;
    }

    /** The account that signs a role for a section (null = nobody resolvable, so nobody can sign it yet). */
    public function userIdFor(string $roleKey, int $sectionId, int $schoolYearId): ?int
    {
        return collect($this->resolve($sectionId, $schoolYearId))->firstWhere('role_key', $roleKey)['user_id'] ?? null;
    }

    /** What a row resolves to today, for the Settings preview (null = nobody / not resolvable). */
    public function preview(ScmSignatory $row): ?string
    {
        if ($row->user_id) {
            $user = User::find($row->user_id);

            return $user ? $this->names->formal($user) : null;
        }
        if ($row->role_key === 'homeroom_coordinator') {
            return 'Resolved per section from its grade-range coordinator';
        }
        $user = $this->holder($row, null, $this->org->termId(null));

        return $user ? $this->names->formal($user) : null;
    }

    private function covers(ScmSignatory $row, int $level): bool
    {
        return ($row->grade_min === null || $level >= $row->grade_min) && ($row->grade_max === null || $level <= $row->grade_max);
    }

    private function holder(ScmSignatory $row, ?int $sectionId, ?int $termId): ?User
    {
        if ($row->user_id) {
            return User::where('id', $row->user_id)->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'inactive'))->first();
        }

        return $this->userFor($row->base_role ?: $row->role_key, $sectionId, $termId);
    }

    private function userFor(string $roleKey, ?int $sectionId, ?int $termId): ?User
    {
        $key = $roleKey.'|'.$termId.'|'.($roleKey === 'homeroom_coordinator' ? (int) $sectionId : 0);
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $this->lookup($roleKey, $sectionId, $termId);
        }

        return $this->memo[$key];
    }

    private function lookup(string $roleKey, ?int $sectionId, ?int $termId): ?User
    {
        $first = fn (array $ids) => $ids[0] ?? null;
        $id = match ($roleKey) {
            'homeroom_coordinator' => $sectionId ? $this->org->coordinatorUserId($sectionId, $termId) : null,
            'registrar' => $this->org->registrarUserId(),
            'acid_aa' => $first($this->org->holders('ACIDAA', $termId)),
            'acid_sa' => $first($this->org->holders('ACIDSA', $termId)),
            'ssd_chief' => $first($this->org->holders('SSD-Chief', $termId)) ?? $this->org->divisionChiefId('SSD'),
            'cid_chief' => $first($this->org->holders('CID-Chief', $termId)) ?? $this->org->divisionChiefId('CID'),
            'campus_director' => $this->org->divisionChiefId('OCD'),
            'student_conduct_officer' => (count($ids = $this->org->holdersByCategory('SCO', $termId)) === 1) ? $ids[0] : null,
            default => null,                                  // e.g. the Conduct Committee chairperson has no known source
        };

        return $id ? User::find($id) : null;
    }
}
