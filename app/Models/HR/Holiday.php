<?php

namespace App\Models\HR;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    public const COVERAGE_FULL  = 'full';
    public const COVERAGE_AM    = 'am';
    public const COVERAGE_PM    = 'pm';
    public const COVERAGE_RANGE = 'range';

    public const COVERAGES = [self::COVERAGE_FULL, self::COVERAGE_AM, self::COVERAGE_PM, self::COVERAGE_RANGE];

    public const TYPES = ['regular', 'special_non_working', 'special_working', 'local', 'work_suspension'];

    /** Types that excuse employees from work. 'special_working' and 'local' do not touch the DTR. */
    public const EXCUSING_TYPES = ['regular', 'special_non_working', 'work_suspension'];

    /** Fixed AM/PM split for half-day coverage. */
    public const NOON_MINUTE = 720;

    public const AUDIENCE_ALL = 'all';

    /**
     * Who a holiday applies to: everyone, or one exact users.emp_category value (note the
     * "Non-Teaching" / "Non Teaching" spelling difference, which is how the data is stored).
     */
    public const AUDIENCES = [
        self::AUDIENCE_ALL,
        'Plantilla Teaching',
        'Plantilla Non-Teaching',
        'COS Teaching',
        'COS Non Teaching',
    ];

    /**
     * Audiences that include teachers. A work suspension for one of these is mirrored into
     * the Academic Calendar as a campus-wide class suspension (classes can't run without them).
     */
    public const CLASS_SUSPENDING_AUDIENCES = [self::AUDIENCE_ALL, 'Plantilla Teaching', 'COS Teaching'];

    protected $table = 'holidays';

    protected $fillable = [
        'name',
        'holiday_date',
        'type',
        'applies_to',
        'coverage',
        'start_time',
        'end_time',
        'is_recurring',
        'description',
        'is_active',
    ];

    protected $casts = [
        'holiday_date' => 'date:Y-m-d',
        'is_recurring' => 'boolean',
        'is_active'    => 'boolean',
    ];

    protected $appends = ['coverage_label', 'audience_label'];

    public function getCoverageLabelAttribute(): string
    {
        return $this->coverageLabel();
    }

    public function getAudienceLabelAttribute(): string
    {
        return $this->audienceLabel();
    }

    public function getAppliesToAttribute($value): string
    {
        return $value ?: self::AUDIENCE_ALL;
    }

    /** True when this holiday covers an employee of the given emp_category (blank categories only get 'all'). */
    public function appliesToEmployee(?string $empCategory): bool
    {
        return $this->applies_to === self::AUDIENCE_ALL || $this->applies_to === $empCategory;
    }

    public function audienceLabel(): string
    {
        return $this->applies_to === self::AUDIENCE_ALL ? 'All employees' : $this->applies_to;
    }

    /** Whether this row should exist as a class suspension in the Academic Calendar. */
    public function suspendsClasses(): bool
    {
        return $this->type === 'work_suspension'
            && $this->is_active
            && in_array($this->applies_to, self::CLASS_SUSPENDING_AUDIENCES, true);
    }

    /** TIME columns come back as H:i:s; the UI and validation work in H:i. */
    public function getStartTimeAttribute($value): ?string
    {
        return $value ? substr($value, 0, 5) : null;
    }

    public function getEndTimeAttribute($value): ?string
    {
        return $value ? substr($value, 0, 5) : null;
    }

    public function getCoverageAttribute($value): string
    {
        return $value ?: self::COVERAGE_FULL;
    }

    public function excusesWork(): bool
    {
        return in_array($this->type, self::EXCUSING_TYPES, true);
    }

    public function isPartial(): bool
    {
        return $this->coverage !== self::COVERAGE_FULL;
    }

    /**
     * The no-work window as [startMinute, endMinute) of the day, or null for a whole-day holiday.
     *
     * @return array{0:int, 1:int}|null
     */
    public function window(): ?array
    {
        return match ($this->coverage) {
            self::COVERAGE_AM    => [0, self::NOON_MINUTE],
            self::COVERAGE_PM    => [self::NOON_MINUTE, 1440],
            self::COVERAGE_RANGE => ($this->start_time && $this->end_time)
                ? [self::toMinutes($this->start_time), self::toMinutes($this->end_time)]
                : null,
            default => null,
        };
    }

    /** True when this holiday (or its yearly repeat) falls on the given date. */
    public function appliesOn(\DateTimeInterface|string $date): bool
    {
        $d = Carbon::parse($date);
        $h = Carbon::parse($this->holiday_date);

        if ($h->isSameDay($d)) {
            return true;
        }

        return (bool) $this->is_recurring
            && $d->year >= $h->year
            && $d->month === $h->month
            && $d->day === $h->day;
    }

    /**
     * Share of a standard 08:00-12:00 / 13:00-17:00 day still to be worked when this
     * holiday applies: 1.0 for a whole-day row (no partial window), 0.5 for a morning or
     * afternoon holiday, proportionally less for a custom time range. Used where no
     * employee schedule is at hand (e.g. leave-without-pay charging).
     */
    public function workedFraction(): float
    {
        $window = $this->window();
        if ($window === null || ! $this->isPartial()) {
            return 1.0;
        }

        $excused = 0;
        foreach ([[480, 720], [780, 1020]] as [$s, $e]) {
            $excused += max(0, min($e, $window[1]) - max($s, $window[0]));
        }

        return round(max(0.0, 1 - $excused / 480), 4);
    }

    /** Human label for tables and prints, e.g. "Whole day", "Morning only", "1:00 PM - 5:00 PM". */
    public function coverageLabel(): string
    {
        return match ($this->coverage) {
            self::COVERAGE_AM    => 'Morning only',
            self::COVERAGE_PM    => 'Afternoon only',
            self::COVERAGE_RANGE => self::clock12($this->start_time) . ' - ' . self::clock12($this->end_time),
            default              => 'Whole day',
        };
    }

    /**
     * Check if a given date is a whole-day non-working holiday.
     */
    public static function isNonWorking(\DateTimeInterface|string $date): bool
    {
        return static::query()
            ->where('is_active', true)
            ->where('coverage', self::COVERAGE_FULL)
            ->whereIn('type', ['regular', 'special_non_working'])
            ->where('holiday_date', $date)
            ->exists();
    }

    public static function toMinutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }

    private static function clock12(?string $time): string
    {
        return $time ? Carbon::createFromFormat('H:i', substr($time, 0, 5))->format('g:i A') : '';
    }
}
