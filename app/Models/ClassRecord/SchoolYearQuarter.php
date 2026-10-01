<?php

namespace App\Models\ClassRecord;

use App\Models\FacultyLoading\SchoolYear;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SchoolYearQuarter extends Model
{
    protected $table = 'school_year_quarters';

    protected $fillable = ['school_year_id', 'quarter', 'start_date', 'end_date'];

    protected $casts = [
        'quarter'    => 'integer',
        'start_date' => 'date:Y-m-d',
        'end_date'   => 'date:Y-m-d',
    ];

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    public static function hasCalendar(int $schoolYearId): bool
    {
        return static::where('school_year_id', $schoolYearId)->exists();
    }

    /**
     * The quarter number (1-4) whose range contains $date, or null when the date
     * sits in a gap between configured quarters. A null start/end is open-ended;
     * if several ranges match (open-ended overlap) the latest quarter wins.
     */
    public static function quarterForDate(int $schoolYearId, string $date): ?int
    {
        return static::where('school_year_id', $schoolYearId)
            ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $date))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $date))
            ->orderByDesc('quarter')
            ->value('quarter');
    }
}
