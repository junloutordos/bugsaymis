<?php

namespace App\Services\SCM;

use App\Models\FacultyLoading\Subject;
use App\Models\SCM\ScmSubjectGroup;
use Illuminate\Support\Facades\DB;

/**
 * Builds a grade level's SCM grade-sheet columns from the Subjects module (Faculty Loading) so nobody retypes them.
 *
 * Rules (read off the Q1/Q4 workbooks):
 *  - subjects sharing a `subject_group` (e.g. PEHM) are ONE column whose units are summed;
 *  - "Elective: …" subjects are one ELECTIVE column; Grade 11–12 Biology/Chemistry/Physics "Level 2" are one
 *    SCIENCE CORE column; "Mathematics N Level 1/2" are one MATH N column (alternatives weigh ONE subject, not the sum);
 *  - every other subject is its own column;
 *  - weight = units ÷ 3 rounded to 0.1 (5u→1.7, 4u→1.3, 3u→1.0, 2u→0.7); STEM Research is 2.0;
 *  - SMCT = the subject's is_stem flag (Research is always SMCT).
 * Everything is only a DEFAULT — an admin edits weight/SMCT/label, and a re-sync preserves those edits.
 */
class ScmSubjectSync
{
    private const ABBREVIATIONS = [
        'INTEGRATED SCIENCE' => 'IS', 'COMPUTER SCIENCE' => 'COM SCI', 'SOCIAL SCIENCE' => 'SOC SCI',
        'VALUES EDUCATION' => 'VAL ED', 'EARTH SCIENCE' => 'EARTH SCI', 'STEM RESEARCH' => 'RES',
        'MATHEMATICS' => 'MATH', 'BIOLOGY' => 'BIO', 'CHEMISTRY' => 'CHEM', 'PHYSICS' => 'PHYS', 'STATISTICS' => 'STAT',
    ];

    /** @return list<array{slot_key:string,label:string,subject_ids:list<int>,patterns:string,weight:float,in_smct:bool}> */
    public function slots(int $schoolYearId, int $level): array
    {
        $subjects = Subject::where('school_year_id', $schoolYearId)->where('grade_level', $level)
            ->where('is_active', true)->orderBy('name')->get();

        $slots = [];
        foreach ($subjects as $s) {
            [$key, $label, $pooled] = $this->classify($s, $level);
            $slots[$key] ??= ['label' => $label, 'pooled' => $pooled, 'subjects' => []];
            $slots[$key]['subjects'][] = $s;
        }

        $out = [];
        foreach ($slots as $key => $slot) {
            $subs = collect($slot['subjects']);
            $units = $slot['pooled'] === 'sum' ? $subs->sum('credit_units') : $subs->max('credit_units');
            $research = $subs->contains(fn ($s) => str_starts_with(mb_strtolower($s->name), 'stem research'));
            // Pooled slots also claim the GENERIC prefix, so a class record that is not in the Subjects list
            // (e.g. "Elective: Computer Science 5") is still covered.
            $patterns = $subs->pluck('name')->all();
            if ($key === 'elective') {
                $patterns[] = 'Elective:';
            } elseif (str_starts_with($key, 'math:')) {
                $patterns[] = 'Mathematics '.substr($key, 5).' Level';
            }
            $out[] = [
                'slot_key' => $key,
                'label' => $slot['label'],
                'subject_ids' => $subs->pluck('id')->map(fn ($i) => (int) $i)->all(),
                'patterns' => implode('|', $patterns),
                'weight' => $research ? 2.0 : round($units / 3, 1),
                'in_smct' => $research || $subs->contains(fn ($s) => (bool) $s->is_stem),
            ];
        }

        return $out;
    }

    /**
     * Creates or refreshes the level's group. Existing slots keep the admin's label/weight/SMCT/order; only their
     * source subjects are refreshed. Slots whose subjects are gone are reported, never deleted.
     *
     * @return array{group:?ScmSubjectGroup,added:int,updated:int,orphaned:list<string>,unmatched:list<string>}
     */
    public function sync(int $schoolYearId, int $level): array
    {
        $slots = $this->slots($schoolYearId, $level);
        if ($slots === []) {
            return ['group' => null, 'added' => 0, 'updated' => 0, 'orphaned' => [], 'unmatched' => []];
        }

        return DB::transaction(function () use ($schoolYearId, $level, $slots) {
            $group = ScmSubjectGroup::firstOrCreate(
                ['school_year_id' => $schoolYearId, 'level_id' => $level, 'strand' => null],
                ['label' => "Grade {$level}"],
            );
            $existing = $group->items()->whereNotNull('slot_key')->get()->keyBy('slot_key');
            $next = (int) ($group->items()->max('sort') ?? -1) + 1;
            $added = $updated = 0;

            foreach ($slots as $slot) {
                if ($item = $existing->get($slot['slot_key'])) {
                    $item->update(['subject_ids' => $slot['subject_ids'], 'patterns' => $slot['patterns']]);
                    $updated++;
                } else {
                    $group->items()->create($slot + ['sort' => $next++]);
                    $added++;
                }
            }

            $seen = array_column($slots, 'slot_key');

            return [
                'group' => $group,
                'added' => $added,
                'updated' => $updated,
                'orphaned' => $existing->reject(fn ($i) => in_array($i->slot_key, $seen, true))->pluck('label')->values()->all(),
                'unmatched' => $this->unmatchedClassRecordSubjects($group->fresh('items')),
            ];
        });
    }

    /** Subject names of this year's class records (this grade level) that no slot of the group claims. */
    public function unmatchedClassRecordSubjects(ScmSubjectGroup $group): array
    {
        $ids = $group->items->flatMap(fn ($i) => $i->subject_ids ?? [])->map(fn ($i) => (int) $i)->all();
        $patterns = $group->items->flatMap(fn ($i) => $i->patternList())->map(fn ($p) => mb_strtolower($p))->all();

        // The grade's STUDENTS decide which class records matter (pool sections such as ELEC-/SCI- are not tied to a level).
        $students = DB::table('student_enrollments')->where('school_year_id', $group->school_year_id)
            ->where('grade_level', $group->level_id)->where('status', 'enrolled')->select('student_id');

        return DB::table('class_records as cr')
            ->join('class_record_quarters as qq', 'qq.class_record_id', '=', 'cr.id')
            ->join('class_record_students as crs', 'crs.class_record_quarter_id', '=', 'qq.id')
            ->whereIn('crs.student_id', $students)
            ->where('cr.school_year_id', $group->school_year_id)->whereNull('cr.archived_at')
            ->select('cr.subject_id', 'cr.subject_name')->distinct()->get()
            ->reject(function ($r) use ($ids, $patterns) {
                if ($r->subject_id !== null && in_array((int) $r->subject_id, $ids, true)) {
                    return true;
                }
                $name = mb_strtolower((string) $r->subject_name);
                foreach ($patterns as $p) {
                    if ($p !== '' && str_contains($name, $p)) {
                        return true;
                    }
                }

                return false;
            })->pluck('subject_name')->unique()->values()->all();
    }

    /** @return array{0:string,1:string,2:string} slot key, label, units rule ('sum' for subject groups, else 'max') */
    private function classify(Subject $s, int $level): array
    {
        $name = trim((string) $s->name);

        if (trim((string) $s->subject_group) !== '') {
            $group = trim((string) $s->subject_group);
            preg_match('/(\d+)/', $name, $m);

            return ['group:'.mb_strtolower($group), mb_strtoupper($group).(isset($m[1]) ? ' '.$m[1] : ''), 'sum'];
        }
        if (stripos($name, 'Elective:') === 0) {
            return ['elective', 'ELECTIVE', 'max'];
        }
        if ($level >= 11 && preg_match('/^(Biology|Chemistry|Physics)\s+\d+\s+Level\s+2/i', $name)) {
            return ['science_core', 'SCIENCE CORE', 'max'];
        }
        if (preg_match('/^Mathematics\s+(\d+)\s+Level\s+\d/i', $name, $m)) {
            return ["math:{$m[1]}", "MATH {$m[1]}", 'max'];
        }

        return ["subject:{$s->id}", $this->abbreviate($name), 'max'];
    }

    private function abbreviate(string $name): string
    {
        $label = mb_strtoupper($name);
        foreach (self::ABBREVIATIONS as $long => $short) {
            $label = str_replace($long, $short, $label);
        }

        return $label;
    }
}
