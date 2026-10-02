<?php

namespace App\Services\SCM;

use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\PersonNameFormatter;

/**
 * Turns the signatory rows into the names printed on a packet. In "auto" mode the name comes from the school's own
 * records (designations, division chiefs, the grade-range coordinator of the section) so the signature blocks follow
 * staff changes; "manual" keeps the typed name; an auto row nobody currently holds falls back to its typed name.
 */
class ScmSignatoryResolver
{
    public function __construct(
        private ScmOrgDirectory $org,
        private PersonNameFormatter $names,
    ) {
    }

    /** @return list<array{role_key:string,name:string,title:string,source:string}> source = auto|manual|fallback */
    public function resolve(int $sectionId, int $schoolYearId): array
    {
        $termId = $this->org->termId($schoolYearId);
        $out = [];
        foreach (ScmSignatory::orderBy('sort')->get() as $row) {
            if ($row->mode === 'manual') {
                [$name, $source] = [$row->display_name, 'manual'];
            } elseif ($user = $this->userFor($row->role_key, $sectionId, $termId)) {
                [$name, $source] = [$this->names->formal($user), 'auto'];
            } else {
                [$name, $source] = [$row->display_name, 'fallback'];
            }
            $out[] = ['role_key' => $row->role_key, 'name' => $name, 'title' => $row->title, 'source' => $source];
        }

        return $out;
    }

    /** What an auto row resolves to today, for the Settings preview (null = nobody / not resolvable). */
    public function preview(ScmSignatory $row): ?string
    {
        if ($row->role_key === 'homeroom_coordinator') {
            return 'Resolved per section from its grade-range coordinator';
        }
        $user = $this->userFor($row->role_key, null, $this->org->termId(null));

        return $user ? $this->names->formal($user) : null;
    }

    private function userFor(string $roleKey, ?int $sectionId, ?int $termId): ?User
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
