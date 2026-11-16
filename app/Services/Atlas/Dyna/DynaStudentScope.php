<?php

namespace App\Services\Atlas\Dyna;

use App\Models\ClassRecord\ClassRecord;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which students' class data a person may see, expressed as the class records they may open:
 *   Administrator, OCD  every class record
 *   Division Chief, CID Chief  class records taught by their division's teachers
 *   everyone else  class records they teach (as primary or co-teacher)
 * Students are reached only through these class records, so a teacher never sees another teacher's students.
 */
class DynaStudentScope
{
    public function __construct(private readonly DynaScope $scope) {}

    /** @return Collection<int,int> */
    public function classRecordIds(User $user): Collection
    {
        $level = $this->scope->level($user);
        $query = ClassRecord::query();

        if ($level === DynaScope::DIVISION) {
            $teachers = User::query()->whereIn('division_id', $this->scope->divisionIds($user) ?: [0])->select('id');
            $query->where(fn ($q) => $q->whereIn('teacher_id', $teachers)
                ->orWhereIn('id', DB::table('class_record_teachers')->whereIn('user_id', $teachers)->select('class_record_id')));
        } elseif ($level === DynaScope::OWN) {
            $query->where(fn ($q) => $q->where('teacher_id', $user->id)
                ->orWhereIn('id', DB::table('class_record_teachers')->where('user_id', $user->id)->select('class_record_id')));
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->values();
    }

    public function label(User $user): string
    {
        return match ($this->scope->level($user)) {
            DynaScope::ALL => 'all class records',
            DynaScope::DIVISION => 'your division\'s class records',
            default => 'the classes you teach',
        };
    }
}
