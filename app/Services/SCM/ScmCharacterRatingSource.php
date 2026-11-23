<?php

namespace App\Services\SCM;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterRating as Rating;
use App\Models\ClassRecord\ClassRecordCharacterSubmission as Submission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\SCM\ScmCharacterCellOverride;
use App\Models\User;

/**
 * Pulls the subject teachers' CIM 4.6 character ratings out of the class records for one SCM
 * packet (section + quarter). Record discovery mirrors ScmGradeSource: the section's own records
 * plus pooled records (ELEC-/SCI-) found through the roster's membership. One rater on one
 * record is one column — a teacher with two records for a student counts twice (per record).
 * Only ratings from teachers who marked their sheet complete are consolidated.
 */
class ScmCharacterRatingSource
{
    /**
     * @param  list<int>  $studentIds  students.id roster of the section
     * @return array{
     *   ratings: array<int,array<string,list<string>>>,
     *   by: array<int,array<string,list<string>>>,
     *   cells: array<int,array<string,list<array{slot:string,by:string,teacher:?string,override:?array}>>>,
     *   raters: array<int,int>,
     *   roster: array<int,array<string,true>>  student → slots of the teachers who actually teach them (active on that record),
     *   board: list<array{slot:string,record_id:int,subject:string,rater_id:int,rater:string,status:string,rated:int,total:int}>
     * }
     * `ratings`/`by` are the EFFECTIVE values — the adviser's cell overrides (ScmCharacterCellOverride) already applied;
     * `cells` carries, per rating, the teacher's own value and the override that replaced or filled it. A slot is a
     * teacher's column: "{class_record_quarter_id}:{rater_id}".
     */
    public function forSection(int $sectionId, int $schoolYearId, int $quarter, array $studentIds): array
    {
        $empty = ['ratings' => [], 'by' => [], 'cells' => [], 'raters' => [], 'board' => [], 'roster' => []];
        if ($studentIds === []) {
            return $empty;
        }

        $records = ClassRecord::with('coTeachers')->where('school_year_id', $schoolYearId)->whereNull('archived_at')
            ->where(function ($q) use ($sectionId, $studentIds) {
                $q->where('section_id', $sectionId)->orWhereIn('id', function ($sub) use ($studentIds) {
                    $sub->select('qq.class_record_id')->from('class_record_students as crs')
                        ->join('class_record_quarters as qq', 'qq.id', '=', 'crs.class_record_quarter_id')
                        ->whereIn('crs.student_id', $studentIds);
                });
            })->orderBy('id')->get();
        $records = $this->withoutCoveredStandalones($records);
        if ($records->isEmpty()) {
            return $empty;
        }

        $quarters = ClassRecordQuarter::whereIn('class_record_id', $records->pluck('id'))->where('quarter', $quarter)->get()->keyBy('id');
        if ($quarters->isEmpty()) {
            return $empty;
        }

        $roster = ClassRecordStudent::whereIn('class_record_quarter_id', $quarters->keys())
            ->where('is_active', true)->whereIn('student_id', $studentIds)->get(['id', 'class_record_quarter_id', 'student_id']);
        $rosterByQuarter = $roster->groupBy('class_record_quarter_id');
        $studentOf = $roster->pluck('student_id', 'id');

        $ratingRows = Rating::whereIn('class_record_quarter_id', $quarters->keys())
            ->whereIn('class_record_student_id', $roster->pluck('id'))->get();
        $complete = Submission::whereIn('class_record_quarter_id', $quarters->keys())
            ->where('status', Submission::STATUS_COMPLETE)->get()
            ->mapWithKeys(fn ($s) => ["{$s->class_record_quarter_id}:{$s->rater_id}" => true]);

        $users = User::whereIn('id', $records->flatMap(fn ($r) => $r->allTeacherIds())->unique())->get()->keyBy('id');

        $out = $empty;
        // column order: record id, then rater id — stable across reloads
        $labels = [];
        foreach ($records as $record) {
            $q = $quarters->first(fn ($x) => $x->class_record_id === $record->id);
            if (! $q || ! isset($rosterByQuarter[$q->id])) {
                continue;
            }
            $total = $rosterByQuarter[$q->id]->count();
            foreach ($record->allTeacherIds() as $raterId) {
                foreach ($rosterByQuarter[$q->id] as $member) {
                    $out['roster'][(int) $member->student_id]["{$q->id}:{$raterId}"] = true;   // this teacher's column applies to this student
                }
                $mine = $ratingRows->where('class_record_quarter_id', $q->id)->where('rater_id', $raterId);
                $full = $mine->filter(fn (Rating $r) => ! in_array(null, $r->traitMap(), true))->count();
                $isComplete = isset($complete["{$q->id}:{$raterId}"]);
                $subject = (string) $record->subject_name;
                $name = $users->get($raterId)?->name ?? "User #{$raterId}";
                $out['board'][] = [
                    'slot' => "{$q->id}:{$raterId}", 'record_id' => $record->id, 'subject' => $subject, 'rater_id' => $raterId, 'rater' => $name,
                    'status' => $isComplete ? 'complete' : ($full > 0 || $mine->isNotEmpty() ? 'in_progress' : 'not_started'),
                    'rated' => $full, 'total' => $total,
                ];
                $labels["{$q->id}:{$raterId}"] = "{$subject} — {$name}";
            }
        }

        // consolidate complete raters, ordered by (record, rater)
        $order = array_flip(array_keys($labels));
        $sorted = $ratingRows->filter(fn (Rating $r) => isset($complete["{$r->class_record_quarter_id}:{$r->rater_id}"]))
            ->sortBy(fn (Rating $r) => $order["{$r->class_record_quarter_id}:{$r->rater_id}"] ?? PHP_INT_MAX);
        $cells = [];
        foreach ($sorted as $r) {
            $sid = (int) $studentOf[$r->class_record_student_id];
            $slot = "{$r->class_record_quarter_id}:{$r->rater_id}";
            $label = $labels[$slot] ?? 'Teacher';
            foreach ($r->traitMap() as $code => $value) {
                if ($value !== null) {
                    $cells[$sid][$code][$slot] = ['slot' => $slot, 'rating' => $value, 'by' => $label, 'teacher' => $value, 'override' => null];
                }
            }
        }
        $cells = $this->applyCellOverrides($cells, $labels, $schoolYearId, $quarter, $studentIds);

        foreach ($cells as $sid => $traits) {
            $raters = [];
            foreach ($traits as $code => $bySlot) {
                uksort($bySlot, fn ($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
                foreach ($bySlot as $slot => $c) {
                    $out['ratings'][$sid][$code][] = $c['rating'];
                    $out['by'][$sid][$code][] = $c['by'];
                    $out['cells'][$sid][$code][] = ['slot' => $slot, 'by' => $c['by'], 'teacher' => $c['teacher'], 'override' => $c['override']];
                    $raters[$slot] = true;
                }
            }
            $out['raters'][$sid] = count($raters);
        }

        return $out;
    }

    /**
     * The adviser's cell overrides win over the teacher's rating — or, where that teacher has no rating for the trait,
     * fill the blank on their behalf (the cell then counts as a rater). Only applied to traits a teacher already
     * rated, so a manual-grid trait never flips to "teachers" because of an override; slots that are no longer on the
     * board (teacher removed from the record) are ignored.
     *
     * @param  array<int,array<string,array<string,array>>>  $cells  student → trait → slot → cell
     * @param  array<string,string>  $labels  slot → "Subject — Teacher"
     * @param  list<int>  $studentIds
     */
    private function applyCellOverrides(array $cells, array $labels, int $schoolYearId, int $quarter, array $studentIds): array
    {
        $overrides = ScmCharacterCellOverride::where('school_year_id', $schoolYearId)->where('quarter', $quarter)
            ->whereIn('student_id', $studentIds)->get();

        foreach ($overrides as $o) {
            $sid = (int) $o->student_id;
            $slot = "{$o->class_record_quarter_id}:{$o->rater_id}";
            if (! isset($labels[$slot]) || ! isset($cells[$sid][$o->trait])) {
                continue;
            }
            $existing = $cells[$sid][$o->trait][$slot] ?? null;
            if ($o->is_provisional && $existing !== null) {
                continue;   // a provisional fill only stands in for a rating the teacher has not submitted yet
            }
            $cells[$sid][$o->trait][$slot] = [
                'slot' => $slot, 'rating' => $o->rating,
                'by' => $existing['by'] ?? $labels[$slot],
                'teacher' => $existing['teacher'] ?? null,
                'override' => ['rating' => $o->rating, 'reason' => $o->reason, 'updated_by' => $o->updated_by],
            ];
        }

        return $cells;
    }

    /**
     * A shared (co-teacher) record such as PEHM wins over a legacy standalone record for the same subject
     * and teacher — the same rule ScmGradeSource applies to grades — so the teacher is not asked to rate,
     * and the board does not list, that subject twice. A standalone record the shared one does not cover stays.
     *
     * @param  \Illuminate\Support\Collection<int,ClassRecord>  $records
     * @return \Illuminate\Support\Collection<int,ClassRecord>
     */
    private function withoutCoveredStandalones($records)
    {
        $covered = [];
        foreach ($records as $record) {
            foreach ($record->coTeachers as $ct) {
                $covered["{$ct->subject_id}:{$ct->user_id}"] = true;
            }
        }
        if ($covered === []) {
            return $records;
        }

        return $records->reject(fn (ClassRecord $r) => $r->coTeachers->isEmpty()
            && $r->subject_id !== null && $r->teacher_id !== null
            && isset($covered["{$r->subject_id}:{$r->teacher_id}"]))->values();
    }
}
