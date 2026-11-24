<?php

namespace App\Services\Pds;

use App\Models\Pds;

/** Canonical, id/timestamp-free content of a PDS — the thing a digital signature vouches for. */
final class PdsSnapshot
{
    private const ONE = ['personalInfo', 'familyBackground', 'questions', 'otherInfo'];
    private const MANY = ['children', 'education', 'eligibility', 'workExperience', 'voluntaryWork', 'trainings',
        'skillsHobbies', 'nonAcademicRecognition', 'membershipOrganizations', 'references', 'workExperienceSheets'];

    public static function toArray(Pds $pds): array
    {
        $fresh = Pds::with([...self::ONE, ...self::MANY])->findOrFail($pds->id);
        $strip = ['id', 'pds_id', 'created_at', 'updated_at'];
        $out = [];

        foreach (self::ONE as $rel) {
            $out[$rel] = $fresh->{$rel}?->makeHidden($strip)->toArray();
        }
        foreach (self::MANY as $rel) {
            $out[$rel] = $fresh->{$rel}->sortBy('id')->values()->map(fn ($m) => $m->makeHidden($strip)->toArray())->all();
        }

        return $out;
    }

    public static function hash(Pds $pds): string
    {
        return hash('sha256', json_encode(self::toArray($pds), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }
}
