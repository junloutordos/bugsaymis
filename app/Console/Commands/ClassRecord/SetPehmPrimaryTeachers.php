<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SetPehmPrimaryTeachers extends Command
{
    /** PEHM level => surname of the requested primary teacher (PEHM n is grade n + 6). */
    private const SURNAMES = [1 => 'Fulay', 2 => 'Garrido', 3 => 'Valenca', 4 => 'Gumapac'];

    protected $signature = 'class-record:set-pehm-primary-teachers
        {--ids= : Resolve ambiguity explicitly, e.g. "1:123,2:456" (PEHM level:user id)}
        {--commit : Actually write changes; without this flag the command only reports what it would do}';

    protected $description = 'One-off: make the named teacher the primary teacher (teacher_id + is_primary) of every current-school-year PEHM class record of each level. Signed history keeps its original signatures.';

    public function handle(): int
    {
        $commit = (bool) $this->option('commit');
        $this->info($commit ? 'RUNNING IN COMMIT MODE — writes will be made.' : 'DRY RUN — no writes will be made. Pass --commit to apply.');

        $sy = SchoolYear::where('is_current', true)->first();
        if (! $sy) {
            $this->error('No current school year.');

            return self::FAILURE;
        }

        $teachers = $this->resolveTeachers();
        if ($teachers === null) {
            return self::FAILURE;
        }

        foreach ($teachers as $level => $user) {
            $this->line("PEHM {$level} → {$user->name} (#{$user->id})");
        }

        $changed = 0;
        foreach ($teachers as $level => $user) {
            $records = ClassRecord::where('school_year_id', $sy->id)
                ->where('status', '<>', 'archived')
                ->whereHas('subject', fn ($q) => $q->where('subject_group', 'PEHM')->where('grade_level', $level + 6))
                ->with('coTeachers')
                ->get();

            foreach ($records as $record) {
                if ((int) $record->teacher_id === (int) $user->id) {
                    continue;
                }
                $this->line($this->describe($record, $user, $level));
                $changed++;
                if ($commit) {
                    DB::transaction(fn () => $this->apply($record, $user));
                }
            }
        }

        $this->info("{$changed} record(s) ".($commit ? 'updated.' : 'would change.'));

        return self::SUCCESS;
    }

    /** @return array<int,User>|null level => user, or null when any name is missing or ambiguous */
    private function resolveTeachers(): ?array
    {
        $overrides = [];
        foreach (array_filter(explode(',', (string) $this->option('ids'))) as $pair) {
            [$level, $id] = array_pad(explode(':', $pair), 2, null);
            $overrides[(int) $level] = (int) $id;
        }

        $out = [];
        foreach (self::SURNAMES as $level => $surname) {
            if (isset($overrides[$level])) {
                $out[$level] = User::findOrFail($overrides[$level]);

                continue;
            }
            $matches = User::employees()->where('status', '<>', 'inactive')
                ->where(fn ($q) => $q->where('name', 'like', "{$surname},%")->orWhere('name', 'like', "% {$surname}"))
                ->get(['id', 'name', 'status']);
            if ($matches->count() !== 1) {
                $this->error("PEHM {$level} ({$surname}): ".$matches->count().' matching users. Re-run with --ids="'.$level.':<user id>".');
                foreach ($matches as $m) {
                    $this->line("   #{$m->id} {$m->name}");
                }

                return null;
            }
            $out[$level] = $matches->first();
        }

        return $out;
    }

    private function describe(ClassRecord $record, User $user, int $level): string
    {
        $mine = $record->coTeachers->firstWhere('user_id', $user->id);
        $how = $record->coTeachers->isEmpty() ? 'single-teacher record'
            : ($mine ? 'already co-teaches → promoted, previous primary keeps their subject'
                : 'not on the record → takes over the primary subject slot (previous primary leaves the record)');

        return "cr{$record->id} PEHM {$level} teacher #{$record->teacher_id} → #{$user->id}: {$how}";
    }

    private function apply(ClassRecord $record, User $user): void
    {
        $mine = $record->coTeachers->firstWhere('user_id', $user->id);

        if ($record->coTeachers->isNotEmpty()) {
            if ($mine) {
                ClassRecordTeacher::where('class_record_id', $record->id)->update(['is_primary' => false]);
                $mine->update(['is_primary' => true]);
            } else {
                $slot = $record->coTeachers->firstWhere('is_primary', true)
                    ?? $record->coTeachers->firstWhere('user_id', $record->teacher_id);
                if ($slot) {
                    $slot->update(['user_id' => $user->id, 'is_primary' => true]);
                } else {
                    ClassRecordTeacher::create([
                        'class_record_id' => $record->id, 'subject_id' => $record->subject_id,
                        'user_id' => $user->id, 'is_primary' => true,
                    ]);
                }
            }
        }

        $record->update(['teacher_id' => $user->id]);
    }
}
