<?php

namespace App\Models\ClassRecord;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class ClassRecordIlaDate extends Model
{
    protected $table = 'class_record_ila_dates';

    protected $fillable = [
        'class_record_quarter_id',
        'date',
        'is_auto_generated',
        'sort_order',
        'title',
        'is_graded',
        'class_record_assessment_id',
        'graded_by_id',
        'graded_decided_at',
    ];

    protected $casts = [
        'date'               => 'date:Y-m-d',
        'is_auto_generated'  => 'boolean',
        'sort_order'         => 'integer',
        'is_graded'          => 'boolean',
        'graded_decided_at'  => 'datetime',
    ];

    public function quarter(): BelongsTo
    {
        return $this->belongsTo(ClassRecordQuarter::class, 'class_record_quarter_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(ClassRecordIlaRecord::class, 'class_record_ila_date_id');
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(ClassRecordAssessment::class, 'class_record_assessment_id');
    }

    public function gradedBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'graded_by_id');
    }

    /**
     * Eagerly persists a "compliant" record for every active student in this
     * date's quarter who doesn't already have one — mirrors
     * ClassRecordAttendanceController::storeDates()'s eager "present" default
     * so an ILA session is assumed complied-with unless a student is marked
     * otherwise, the same way attendance assumes present unless marked
     * absent. Only fills gaps — never overwrites a status a teacher already
     * set (including non_compliant), and safe to call repeatedly (e.g. the
     * daily GenerateIlaDates rerun touching the same date). insertOrIgnore()
     * (not insert()) because the diff is check-then-insert, not atomic — two
     * near-simultaneous calls (a double-submitted "Add Date", or a manual
     * artisan run overlapping the 05:30 cron) can compute the same "missing"
     * set and both attempt to insert it; insertOrIgnore() lets the loser of
     * the unique-constraint race silently no-op instead of throwing.
     */
    public function seedDefaultCompliance(): void
    {
        $studentIds = ClassRecordStudent::where('class_record_quarter_id', $this->class_record_quarter_id)
            ->where('is_active', true)
            ->pluck('id');

        if ($studentIds->isEmpty()) {
            return;
        }

        $existingStudentIds = ClassRecordIlaRecord::where('class_record_ila_date_id', $this->id)
            ->whereIn('class_record_student_id', $studentIds)
            ->pluck('class_record_student_id');

        $missingStudentIds = $studentIds->diff($existingStudentIds);
        if ($missingStudentIds->isEmpty()) {
            return;
        }

        $now = now();
        $rows = $missingStudentIds->map(fn ($studentId) => [
            'class_record_ila_date_id' => $this->id,
            'class_record_student_id' => $studentId,
            'status' => 'compliant',
            'created_at' => $now,
            'updated_at' => $now,
        ])->values()->all();

        DB::table('class_record_ila_records')->insertOrIgnore($rows);
    }
}
