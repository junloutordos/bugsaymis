<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IPCRRatingPeriod extends Model
{
    protected $table = 'ipcr_rating_periods';

    protected $fillable = ['label', 'year', 'semester', 'start_date', 'end_date', 'status', 'is_active', 'is_current', 'progress_cadence', 'progress_reports_start'];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date'   => 'date:Y-m-d',
        'is_active'  => 'boolean',
        'is_current' => 'boolean',
        'progress_reports_start' => 'date:Y-m-d',
    ];

    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('year')->orderBy('id');
    }

    public function scopeOpen($query)
    {
        return $query->where('status', self::STATUS_OPEN)->orderByDesc('year')->orderByDesc('semester');
    }

    public function scopeCurrent($query)
    {
        return $query->where('is_current', true);
    }

    /**
     * The rating period an academic term belongs to: the one whose dates overlap the term's (the current one wins a
     * tie), falling back to the current period when the dates don't settle it.
     */
    public static function forTerm(?\App\Models\FacultyLoading\AcademicTerm $term): ?self
    {
        if ($term && $term->start_date && $term->end_date) {
            $overlap = static::query()
                ->whereNotNull('start_date')->whereNotNull('end_date')
                ->where('start_date', '<=', $term->end_date)
                ->where('end_date', '>=', $term->start_date)
                ->orderByDesc('is_current')->orderByDesc('start_date')
                ->first();
            if ($overlap) {
                return $overlap;
            }
        }

        return static::current()->first();
    }

    /** Ids of the academic terms that fall inside this period (empty when dates are missing or nothing overlaps). */
    public function termIds(): array
    {
        if (! $this->start_date || ! $this->end_date) {
            return [];
        }

        return \App\Models\FacultyLoading\AcademicTerm::query()
            ->whereNotNull('start_date')->whereNotNull('end_date')
            ->where('start_date', '<=', $this->end_date)
            ->where('end_date', '>=', $this->start_date)
            ->pluck('id')->all();
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    // CSC MC No. 6, s. 2012: accomplished IPCRs are due to HR within 15 days after the rating period ends
    public function hrDeadline(): ?string
    {
        return $this->end_date?->copy()->addDays(15)->format('Y-m-d');
    }

    public function ipcrs()
    {
        return $this->hasMany(EmployeeIPCR::class, 'rating_period_id');
    }
}
