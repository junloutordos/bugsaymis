<?php

namespace App\Models\Planning;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\Office;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CalendarActivity extends Model
{
    protected $table = 'calendar_activities';

    public const KINDS = ['activity' => 'Activity', 'competition' => 'Competition'];

    public const BUDGET_PERMISSION = 'planning.calendar.budget';

    protected $fillable = [
        'school_year_id', 'kind', 'title', 'status', 'budget', 'budget_remaining',
        'proponent_id', 'office_id', 'allows_concurrent', 'source', 'document_id', 'remarks', 'created_by',
    ];

    protected $casts = [
        'budget'           => 'decimal:2',
        'budget_remaining' => 'decimal:2',
        'allows_concurrent' => 'boolean',
    ];

    public function dates(): HasMany
    {
        return $this->hasMany(CalendarActivityDate::class)->orderBy('date');
    }

    public function coProponents(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'calendar_activity_co_proponents')->withTimestamps();
    }

    public function proponent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proponent_id');
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(CalendarActivityLog::class)->latest();
    }

    /** Anything still on the calendar (not cancelled). */
    public function scopeActive($query)
    {
        return $query->where('status', '<>', 'cancelled');
    }

    public function canSeeBudget(User $viewer): bool
    {
        if ($viewer->hasPermission(self::BUDGET_PERMISSION)
            || ($this->proponent_id !== null && (int) $this->proponent_id === (int) $viewer->id)) {
            return true;
        }

        // A co-proponent shares the activity (eager-load coProponents:id in lists to avoid a query per row).
        return $this->relationLoaded('coProponents')
            ? $this->coProponents->contains('id', $viewer->id)
            : $this->coProponents()->where('users.id', $viewer->id)->exists();
    }

    /**
     * The only way activity data should reach a page or an export: budget keys
     * are present solely for budget holders and the activity's own proponent.
     */
    public function forUser(User $viewer): array
    {
        $dates = $this->relationLoaded('dates')
            ? $this->dates->pluck('date')->map(fn ($d) => $d->format('Y-m-d'))->all()
            : $this->dates()->pluck('date')->map(fn ($d) => $d->format('Y-m-d'))->all();

        $row = [
            'id'                => $this->id,
            'kind'              => $this->kind,
            'title'             => $this->title,
            'status'            => $this->status,
            'dates'             => $dates,
            'proponent_id'      => $this->proponent_id,
            'office_id'         => $this->office_id,
            'allows_concurrent' => $this->allows_concurrent,
        ];

        if ($this->canSeeBudget($viewer)) {
            $row['budget'] = (float) $this->budget;
            $row['budget_remaining'] = (float) $this->budget_remaining;
        }

        return $row;
    }
}
