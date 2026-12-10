<?php

namespace App\Models\Seaap;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One semester's Student Evaluation of ALP Adviser Performance. */
class Period extends Model
{
    protected $table = 'seaap_periods';

    protected $fillable = [
        'school_year_id', 'academic_term_id', 'instrument_version', 'name', 'opens_on', 'closes_on', 'status', 'campus_only',
        'opened_at', 'opened_by', 'closed_at', 'closed_by',
    ];

    protected $casts = [
        'opens_on' => 'date', 'closes_on' => 'date', 'campus_only' => 'boolean',
        'opened_at' => 'datetime', 'closed_at' => 'datetime',
    ];

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class, 'academic_term_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(Response::class);
    }

    public function releases(): HasMany
    {
        return $this->hasMany(Release::class);
    }
}
