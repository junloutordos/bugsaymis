<?php

namespace App\Services\Pds;

use App\Models\Pds;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use App\Services\Pds\PdsTemplateMap as M;

final class PdsFormMapper
{
    private const RELATIONS = ['personalInfo', 'familyBackground', 'children', 'education', 'eligibility', 'workExperience',
        'voluntaryWork', 'trainings', 'skillsHobbies', 'nonAcademicRecognition', 'membershipOrganizations', 'questions',
        'references', 'otherInfo'];

    /** @param array|null $signature payload from PdsSigningService::signaturePayload() (null = unsigned) */
    public function map(Pds $pds, ?array $signature = null): PdsForm
    {
        $p = Pds::with(self::RELATIONS)->findOrFail($pds->id);
        $info = $p->personalInfo;
        $fam = $p->familyBackground;

        $fields = [];
        foreach (array_keys(M::C1_FIELDS) as $key) {
            $src = str_starts_with($key, 'spouse_') || str_starts_with($key, 'father_') || str_starts_with($key, 'mother_') ? $fam : $info;
            $fields[$key] = (string) ($src?->{$key} ?? '');
        }
        $fields['date_of_birth'] = $this->date($info?->date_of_birth);

        $tables = [
            'children' => $this->split($p->children->map(fn ($c) => ['name' => (string) $c->child_name, 'dob' => $this->date($c->child_date_of_birth)])->all(), $this->cap(M::CHILD_ROWS)),
            'education' => $this->education($p->education),
            'eligibility' => $this->split($p->eligibility->map(fn ($e) => [
                'eligibility' => (string) $e->eligibility, 'rating' => (string) $e->rating, 'exam_date' => $this->date($e->exam_date),
                'place_taken' => (string) $e->place_taken, 'license_number' => (string) $e->license_number, 'license_validity' => $this->date($e->license_validity),
            ])->all(), $this->cap(M::ELIG_ROWS)),
            'work' => $this->split($this->workRows($p->workExperience), $this->cap(M::WORK_ROWS)),
            'training' => $this->split($p->trainings->map(fn ($t) => [
                'title' => (string) $t->training_title, 'from' => $this->date($t->date_from), 'to' => $this->date($t->date_to),
                'hours' => $this->hours($t->hours), 'type' => (string) $t->training_type, 'conducted_by' => (string) $t->conducted_by,
            ])->all(), $this->cap(M::LD_ROWS)),
            'voluntary' => $this->split($p->voluntaryWork->map(fn ($v) => [
                'organization' => (string) $v->organization, 'from' => $this->date($v->from_date),
                'to' => $v->to_present ? 'PRESENT' : $this->date($v->to_date), 'hours' => $v->hours === null ? '' : (string) $v->hours, 'nature' => (string) $v->nature_of_work,
            ])->all(), $this->cap(M::VOL_ROWS)),
            'other' => $this->split($this->otherRows($p), $this->cap(M::OTHER_ROWS)),
            'references' => $this->split($p->references->map(fn ($r) => ['name' => (string) $r->name, 'address' => (string) $r->office_address, 'contact' => (string) $r->contact_no_email])->all(), $this->cap(M::REF_ROWS)),
        ];

        $questions = $this->questions($p);
        $declaration = [
            'government_id' => (string) ($p->otherInfo?->government_id ?? ''),
            'id_no' => (string) ($p->otherInfo?->id_no ?? ''),
            'date_place_issuance' => (string) ($p->otherInfo?->date_place_issuance ?? ''),
            'photo_key' => $p->otherInfo?->path_passport_photo,
        ];

        $overflow = [];
        foreach ($tables as $key => $t) {
            if ($t['overflow']) {
                $overflow[$key] = $t['overflow'];
            }
        }

        [$cells, $used] = $this->cells($fields, $info, $tables, $questions, $declaration, $signature);

        return new PdsForm($fields, $tables, $questions, $declaration, $cells, $used, $signature, $overflow);
    }

    // ------------------------------------------------------------------ cells

    private function cells(array $fields, $info, array $t, array $questions, array $decl, ?array $sig): array
    {
        $c = [];
        $put = function (string $sheet, string $cell, $v) use (&$c) {
            if ($v !== null && $v !== '') {
                $c[$sheet][$cell] = (string) $v;
            }
        };
        $box = fn (bool $on, string $label) => ($on ? '☑ ' : '☐ ').$label;

        foreach (M::C1_FIELDS as $key => $cell) {
            $put('C1', $cell, $fields[$key] ?? '');
        }

        $sex = (string) ($info?->sex_at_birth ?? '');
        foreach (M::SEX as $label => $cell) {
            $put('C1', $cell, $box($sex === $label, $label));
        }
        $civil = (string) ($info?->civil_status ?? '');
        foreach (M::CIVIL as $label => $cell) {
            $put('C1', $cell, $box($civil === $label, $label === 'Others' ? 'Other/s:' : $label));
        }

        $fil = $this->yes($info?->citizenship_filipino);
        $dual = $this->yes($info?->citizenship_dual);
        $dualType = strtolower((string) ($info?->citizenship_dual_type ?? ''));
        $put('C1', M::CITIZEN_FILIPINO, $box($fil, 'Filipino'));
        $put('C1', M::CITIZEN_DUAL, $box($dual, 'Dual Citizenship'));
        $put('C1', M::CITIZEN_BY_BIRTH, $box($dual && $dualType === 'by birth', 'by birth'));
        $put('C1', M::CITIZEN_BY_NATURALIZATION, $box($dual && $dualType === 'by naturalization', 'by naturalization'));
        if ($dual) {
            $put('C1', M::CITIZEN_COUNTRY, (string) $info?->citizenship_dual_country);
        }

        // children
        foreach ($t['children']['main'] as $i => $r) {
            $row = M::CHILD_ROWS[0] + $i;
            $put('C1', M::CHILD_COLS['name'].$row, $r['name']);
            $put('C1', M::CHILD_COLS['dob'].$row, $r['dob']);
        }
        [$sh, $first, , $cols] = M::CONT['family'];
        foreach ($t['children']['overflow'] as $i => $r) {
            $put($sh, $cols['child_name'].($first + $i), $r['name']);
            $put($sh, $cols['child_dob'].($first + $i), $r['dob']);
        }

        // education (fixed level rows on C1, the rest on C8)
        foreach ($t['education']['main'] as $level => $r) {
            $row = M::EDU_LEVELS[$level];
            foreach (M::EDU_COLS as $key => $col) {
                $put('C1', $col.$row, $r[$key] ?? '');
            }
        }
        [$sh, $first, , $cols] = M::CONT['education'];
        foreach ($t['education']['overflow'] as $i => $r) {
            foreach ($cols as $key => $col) {
                $put($sh, $col.($first + $i), $r[$key] ?? '');
            }
        }

        $this->table($put, 'C2', M::ELIG_ROWS[0], M::ELIG_COLS, $t['eligibility']['main'], ['eligibility', 'rating', 'exam_date', 'place_taken', 'license_number', 'license_validity']);
        $this->cont($put, 'eligibility', $t['eligibility']['overflow'], ['eligibility', 'rating', 'exam_date', 'place_taken', 'license_number', 'license_validity']);

        $workKeys = ['from', 'to', 'position', 'agency', 'salary', 'grade', 'status', 'gov'];
        $this->table($put, 'C2', M::WORK_ROWS[0], M::WORK_COLS, $t['work']['main'], $workKeys);
        $this->cont($put, 'work', $t['work']['overflow'], $workKeys);

        $ldKeys = ['title', 'from', 'to', 'hours', 'type', 'conducted_by'];
        $this->table($put, 'C3', M::LD_ROWS[0], M::LD_COLS, $t['training']['main'], $ldKeys);
        $this->cont($put, 'training', $t['training']['overflow'], $ldKeys);

        $volKeys = ['organization', 'from', 'to', 'hours', 'nature'];
        $this->table($put, 'C3', M::VOL_ROWS[0], M::VOL_COLS, $t['voluntary']['main'], $volKeys);
        $this->cont($put, 'voluntary', $t['voluntary']['overflow'], $volKeys);

        $otherKeys = ['skill', 'recognition', 'membership'];
        $this->table($put, 'C3', M::OTHER_ROWS[0], M::OTHER_COLS, $t['other']['main'], $otherKeys);
        $this->cont($put, 'other', $t['other']['overflow'], $otherKeys);

        $this->table($put, 'C4', M::REF_ROWS[0], M::REF_COLS, $t['references']['main'], ['name', 'address', 'contact']);

        // questions
        foreach (M::QUESTIONS as $field => $q) {
            $a = $questions[$field];
            $put('C4', $q['yes'], $box($a['answer'] === true, 'YES'));
            $put('C4', $q['no'], $box($a['answer'] === false, 'NO'));
            if ($a['answer'] === true) {
                $d = $q['details'];
                $text = (string) $a['details'];
                $put('C4', $d['cell'], isset($d['inline']) ? $d['inline'].$text : $text);
                if (isset($q['date'])) {
                    $put('C4', $q['date'], $a['date']);
                }
                if (isset($q['status'])) {
                    $put('C4', $q['status'], $a['status']);
                }
            }
        }

        foreach (M::ID_CELLS as $key => $cell) {
            $put('C4', $cell, $decl[$key]);
        }

        if ($sig) {
            foreach (M::SIGN as $sheet => $s) {
                $put($sheet, $s['date'], $sig['signed_date']);
            }
        }

        $used = ['C1', 'C2', 'C3', 'C4'];
        $map = ['training' => 'training', 'work' => 'work', 'children' => 'family', 'education' => 'education', 'eligibility' => 'eligibility', 'voluntary' => 'voluntary', 'other' => 'other'];
        foreach ($map as $tableKey => $contKey) {
            if (! empty($t[$tableKey]['overflow'])) {
                $used[] = M::CONT[$contKey][0];
            }
        }

        return [$c, $used];
    }

    private function table(callable $put, string $sheet, int $firstRow, array $cols, array $rows, array $keys): void
    {
        foreach ($rows as $i => $r) {
            foreach ($keys as $k) {
                $put($sheet, $cols[$k].($firstRow + $i), $r[$k] ?? '');
            }
        }
    }

    private function cont(callable $put, string $contKey, array $rows, array $keys): void
    {
        [$sheet, $first, , $cols] = M::CONT[$contKey];
        $this->table($put, $sheet, $first, $cols, $rows, $keys);
    }

    // ------------------------------------------------------------------ rows

    private function workRows(Collection $work): array
    {
        // CS Form 212: "start from your recent work" — running jobs first, then latest end date.
        return $work->sortBy([
            fn ($a, $b) => (int) $b->to_present <=> (int) $a->to_present,
            fn ($a, $b) => strcmp((string) $b->to_date, (string) $a->to_date),
            fn ($a, $b) => strcmp((string) $b->from_date, (string) $a->from_date),
            fn ($a, $b) => $a->id <=> $b->id,
        ])->values()->map(function ($w) {
            $grade = trim((string) $w->salary_grade);
            $step = trim((string) $w->salary_step);

            return [
                'from' => $this->date($w->from_date),
                'to' => $w->to_present ? 'PRESENT' : $this->date($w->to_date),
                'position' => (string) $w->position,
                'agency' => (string) $w->agency,
                'salary' => $w->monthly_salary === null ? '' : number_format((float) $w->monthly_salary, 2),
                'grade' => $grade === '' ? '' : ($step === '' ? $grade : "$grade-$step"),
                'status' => (string) $w->appointment_status,
                'gov' => $this->yn($w->government_service),
            ];
        })->all();
    }

    private function otherRows(Pds $p): array
    {
        $skills = $p->skillsHobbies->pluck('skills_hobbies')->all();
        $rec = $p->nonAcademicRecognition->pluck('recognition')->all();
        $mem = $p->membershipOrganizations->pluck('organization_name')->all();
        $rows = [];
        for ($i = 0, $n = max(count($skills), count($rec), count($mem)); $i < $n; $i++) {
            $rows[] = ['skill' => (string) ($skills[$i] ?? ''), 'recognition' => (string) ($rec[$i] ?? ''), 'membership' => (string) ($mem[$i] ?? '')];
        }

        return $rows;
    }

    private function education(Collection $edu): array
    {
        $main = [];
        $overflow = [];
        foreach ($edu as $e) {
            $row = [
                'level' => (string) $e->level, 'school_name' => (string) $e->school_name, 'degree' => (string) $e->degree,
                'from' => (string) $e->from, 'to' => $e->to_present ? 'PRESENT' : (string) $e->to,
                'highest_level' => (string) $e->highest_level, 'year_graduated' => (string) $e->year_graduated, 'honors' => (string) $e->honors,
            ];
            $slot = $this->educationSlot((string) $e->level);
            if ($slot && ! isset($main[$slot])) {
                $main[$slot] = $row;
            } else {
                $overflow[] = $row;
            }
        }

        return ['main' => $main, 'overflow' => array_slice($overflow, 0, M::CONT['education'][2] - M::CONT['education'][1] + 1)];
    }

    private function educationSlot(string $level): ?string
    {
        $l = strtolower($level);

        return match (true) {
            (bool) preg_match('/elementary|primary/', $l) => 'Elementary',
            (bool) preg_match('/secondary|high ?school|junior|senior/', $l) => 'Secondary',
            (bool) preg_match('/vocational|trade/', $l) => 'Vocational/Trade Course',
            (bool) preg_match('/undergrad|college|bachelor|tertiary/', $l) => 'College',
            (bool) preg_match('/graduate|master|doctor|post/', $l) => 'Graduate Studies',
            default => null,
        };
    }

    private function questions(Pds $p): array
    {
        $q = $p->questions;
        $out = [];
        foreach (M::QUESTIONS as $field => $_) {
            $raw = $q?->{$field};
            $answer = $raw === null ? null : (bool) (int) $raw;
            $out[$field] = [
                'answer' => $answer,
                'details' => $q?->{M::Q_DETAIL_FIELDS[$field]},
                'date' => $field === 'q35b_criminal_charge' ? $this->date($q?->q35b_date_filed) : null,
                'status' => $field === 'q35b_criminal_charge' ? $q?->q35b_status : null,
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{main:array,overflow:array} */
    private function split(array $rows, int $capacity): array
    {
        return ['main' => array_slice($rows, 0, $capacity), 'overflow' => array_slice($rows, $capacity)];
    }

    private function cap(array $range): int
    {
        return $range[1] - $range[0] + 1;
    }

    private function date($v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        try {
            return Carbon::parse((string) $v)->format('d/m/Y');
        } catch (\Throwable) {
            return (string) $v;
        }
    }

    private function hours($v): string
    {
        return $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }

    private function yes($v): bool
    {
        return $v === true || $v === 1 || in_array(strtolower((string) $v), ['yes', '1', 'true'], true);
    }

    private function yn($v): string
    {
        $s = strtolower(trim((string) $v));

        return match (true) {
            $s === '' => '',
            in_array($s, ['y', 'yes', '1', 'true'], true) => 'Y',
            in_array($s, ['n', 'no', '0', 'false'], true) => 'N',
            default => (string) $v,
        };
    }
}
