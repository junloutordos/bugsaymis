<?php

namespace App\Models\HomeroomAttendance;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A date (campus-wide or one grade level) on which a subject "absent" beside a homeroom
 * "present/tardy" is NOT inferred to be a cut. Never affects a teacher-marked cut_class row.
 */
class AttendanceCutExemption extends Model
{
    protected $table = 'attendance_cut_exemptions';

    protected $fillable = ['date', 'grade_level', 'reason', 'created_by'];

    protected $casts = ['date' => 'date:Y-m-d', 'grade_level' => 'integer'];

    /**
     * Drop suspected-cut rows that fall on an exempt date for their section's grade.
     * The query must already alias class_record_attendance_dates as `cad` and the matched
     * homeroom_attendance_dates as `had` (its section decides the grade level).
     */
    public static function excludeFrom(Builder $query): Builder
    {
        return $query->whereNotExists(function ($sub) {
            $sub->select(DB::raw(1))
                ->from('attendance_cut_exemptions as ace')
                ->join('sections as ace_s', 'ace_s.id', '=', 'had.section_id')
                ->whereColumn('ace.date', 'cad.date')
                ->where(fn ($g) => $g->whereNull('ace.grade_level')->orWhereColumn('ace.grade_level', 'ace_s.levelid'));
        });
    }

    /**
     * Which of $dates (Y-m-d) are exempt for $gradeLevel — one query for a whole grid.
     *
     * @param  list<string>  $dates
     * @return list<string>
     */
    public static function exemptDates(array $dates, int $gradeLevel): array
    {
        if ($dates === []) {
            return [];
        }

        return static::query()->whereIn('date', $dates)
            ->where(fn ($q) => $q->whereNull('grade_level')->orWhere('grade_level', $gradeLevel))
            ->pluck('date')->map(fn ($d) => $d->toDateString())->unique()->values()->all();
    }
}
