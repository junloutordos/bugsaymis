<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterRating as Rating;
use App\Models\ClassRecord\ClassRecordCharacterSubmission as Submission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CIM 4.6 §3.4 / §4.4 — each subject teacher rates every student on 7 traits (E / VG / NI) per
 * quarter, then marks the sheet complete. The adviser's SCM packet consolidates the mode.
 * A teacher's sheet is "complete" only when every active student has all 7 traits rated; the
 * quarter cannot be submitted for approval until every teacher on the record is complete.
 */
class CharacterRatingService
{
    /** @return list<string> */
    public static function traitCodes(): array
    {
        return array_keys(Rating::TRAIT_COLUMNS);
    }

    public function quarterFor(ClassRecord $record, int $quarter): ?ClassRecordQuarter
    {
        return ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)->first();
    }

    /** @return Collection<int,\App\Models\ClassRecord\ClassRecordStudent> */
    public function students(ClassRecordQuarter $quarter): Collection
    {
        return $quarter->students()->get();
    }

    /** class_record_student_id => [A..G => rating|null] for one rater. */
    public function mine(ClassRecordQuarter $quarter, int $raterId): array
    {
        return Rating::where('class_record_quarter_id', $quarter->id)->where('rater_id', $raterId)->get()
            ->mapWithKeys(fn (Rating $r) => [$r->class_record_student_id => $r->traitMap()])->all();
    }

    public function submission(ClassRecordQuarter $quarter, int $raterId): ?Submission
    {
        return Submission::where('class_record_quarter_id', $quarter->id)->where('rater_id', $raterId)->first();
    }

    /** Students whose 7 traits are all rated by $raterId. */
    public function ratedCount(ClassRecordQuarter $quarter, int $raterId, ?Collection $students = null): int
    {
        $ids = ($students ?? $this->students($quarter))->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }
        $q = Rating::where('class_record_quarter_id', $quarter->id)->where('rater_id', $raterId)->whereIn('class_record_student_id', $ids);
        foreach (Rating::TRAIT_COLUMNS as $col) {
            $q->whereNotNull($col);
        }

        return $q->count();
    }

    /** @param array<string,?string> $ratings trait code => E|VG|NI|null (absent codes are left untouched) */
    public function save(ClassRecordQuarter $quarter, int $raterId, int $classRecordStudentId, array $ratings): array
    {
        $this->assertWritable($quarter);
        abort_unless($this->students($quarter)->contains('id', $classRecordStudentId), 422, 'That student is not on this quarter\'s roster.');

        $values = [];
        foreach ($ratings as $code => $rating) {
            abort_unless(isset(Rating::TRAIT_COLUMNS[$code]), 422, "Unknown trait {$code}.");
            abort_unless($rating === null || in_array($rating, Rating::SCALE, true), 422, 'Rating must be E, VG or NI.');
            $values[Rating::TRAIT_COLUMNS[$code]] = $rating;
        }

        $row = DB::transaction(function () use ($quarter, $raterId, $classRecordStudentId, $values) {
            $row = Rating::updateOrCreate(
                ['class_record_quarter_id' => $quarter->id, 'class_record_student_id' => $classRecordStudentId, 'rater_id' => $raterId],
                $values,
            );
            $this->touchDraft($quarter, $raterId);

            return $row;
        });

        return $row->traitMap();
    }

    /** Set every trait of the given students (default: whole roster) to $rating. Returns rows written. */
    public function fill(ClassRecordQuarter $quarter, int $raterId, string $rating, bool $onlyBlank = true, ?array $studentIds = null): int
    {
        $this->assertWritable($quarter);
        abort_unless(in_array($rating, Rating::SCALE, true), 422, 'Rating must be E, VG or NI.');

        $students = $this->students($quarter);
        if ($studentIds !== null) {
            $students = $students->whereIn('id', $studentIds);
        }

        return DB::transaction(function () use ($quarter, $raterId, $rating, $onlyBlank, $students) {
            $existing = Rating::where('class_record_quarter_id', $quarter->id)->where('rater_id', $raterId)->get()->keyBy('class_record_student_id');
            $n = 0;
            foreach ($students as $s) {
                $row = $existing->get($s->id) ?? new Rating([
                    'class_record_quarter_id' => $quarter->id, 'class_record_student_id' => $s->id, 'rater_id' => $raterId,
                ]);
                foreach (Rating::TRAIT_COLUMNS as $col) {
                    if (! $onlyBlank || $row->{$col} === null) {
                        $row->{$col} = $rating;
                    }
                }
                $row->save();
                $n++;
            }
            $this->touchDraft($quarter, $raterId);

            return $n;
        });
    }

    public function complete(ClassRecordQuarter $quarter, int $raterId): Submission
    {
        $this->assertWritable($quarter);
        $students = $this->students($quarter);
        $rated = $this->ratedCount($quarter, $raterId, $students);
        abort_unless($students->isNotEmpty(), 422, 'This quarter has no students to rate.');
        abort_if($rated < $students->count(), 422, ($students->count() - $rated).' student(s) are not fully rated yet — all 7 traits are required.');

        return Submission::updateOrCreate(
            ['class_record_quarter_id' => $quarter->id, 'rater_id' => $raterId],
            ['status' => Submission::STATUS_COMPLETE, 'completed_at' => now()],
        );
    }

    public function reopen(ClassRecordQuarter $quarter, int $raterId): void
    {
        $this->assertWritable($quarter);
        // A fresh signing round starts; the old signature stays as history and no longer prints.
        Submission::where('class_record_quarter_id', $quarter->id)->where('rater_id', $raterId)
            ->where('status', Submission::STATUS_COMPLETE)
            ->update(['status' => Submission::STATUS_DRAFT, 'reopened_at' => now(), 'signature_cycle' => DB::raw('signature_cycle + 1')]);
    }

    /**
     * Completion board for one record-quarter: one row per teacher on the record.
     *
     * @return list<array{rater_id:int,name:string,status:string,rated:int,total:int,completed_at:?string}>
     */
    public function board(ClassRecord $record, ClassRecordQuarter $quarter): array
    {
        $students = $this->students($quarter);
        $total = $students->count();
        $ids = $record->allTeacherIds();
        $names = User::whereIn('id', $ids)->get()->keyBy('id');
        $subs = Submission::where('class_record_quarter_id', $quarter->id)->get()->keyBy('rater_id');
        $rated = $total === 0 ? collect() : $this->fullyRatedByRater($quarter, $students->pluck('id')->all());

        $out = [];
        foreach ($ids as $id) {
            $sub = $subs->get($id);
            $r = (int) ($rated[$id] ?? 0);
            $out[] = [
                'rater_id' => $id,
                'name' => $names->get($id)?->name ?? "User #{$id}",
                'status' => $sub?->isComplete() ? 'complete' : ($r > 0 || $sub ? 'in_progress' : 'not_started'),
                'rated' => $r,
                'total' => $total,
                'completed_at' => $sub?->completed_at?->toIso8601String(),
            ];
        }

        return $out;
    }

    /** Names of teachers on the record who have NOT marked complete; [] when the quarter may be submitted. */
    public function missingRaters(ClassRecord $record, int $quarter): array
    {
        $q = $this->quarterFor($record, $quarter);
        if (! $q || $this->students($q)->isEmpty()) {
            return [];   // nothing to rate
        }

        return array_values(array_map(
            fn ($b) => $b['name'],
            array_filter($this->board($record, $q), fn ($b) => $b['status'] !== 'complete'),
        ));
    }

    /** @return array<int,int> rater_id => count of students with all traits rated */
    private function fullyRatedByRater(ClassRecordQuarter $quarter, array $studentIds): Collection
    {
        $q = Rating::where('class_record_quarter_id', $quarter->id)->whereIn('class_record_student_id', $studentIds);
        foreach (Rating::TRAIT_COLUMNS as $col) {
            $q->whereNotNull($col);
        }

        return $q->selectRaw('rater_id, COUNT(*) as n')->groupBy('rater_id')->pluck('n', 'rater_id');
    }

    private function assertWritable(ClassRecordQuarter $quarter): void
    {
        abort_if($quarter->is_locked, 422, 'This quarter is locked — character ratings can no longer be changed.');
    }

    /** Editing a completed sheet sends it back to draft so the teacher re-confirms it. */
    private function touchDraft(ClassRecordQuarter $quarter, int $raterId): void
    {
        $sub = Submission::firstOrNew(['class_record_quarter_id' => $quarter->id, 'rater_id' => $raterId]);
        if (! $sub->exists) {
            $sub->status = Submission::STATUS_DRAFT;
        } elseif ($sub->isComplete()) {
            $sub->status = Submission::STATUS_DRAFT;
            $sub->reopened_at = now();
            $sub->signature_cycle = (int) $sub->signature_cycle + 1;
        }
        $sub->save();
    }
}
