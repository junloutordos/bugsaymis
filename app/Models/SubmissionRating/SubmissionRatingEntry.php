<?php

namespace App\Models\SubmissionRating;

use App\Models\FacultyLoading\Subject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One submitted document of one member, rated Quality / Efficiency / Timeliness (1-5). */
class SubmissionRatingEntry extends Model
{
    protected $table = 'submission_rating_entries';

    protected $guarded = [];

    protected $casts = [
        'report_id' => 'integer',
        'user_id' => 'integer',
        'subject_id' => 'integer',
        'quality' => 'integer',
        'efficiency' => 'integer',
        'timeliness' => 'integer',
        'submitted_at' => 'datetime',
        'rated_at' => 'datetime',
    ];

    public function isRated(): bool
    {
        return $this->quality !== null && $this->efficiency !== null && $this->timeliness !== null;
    }

    public function average(): ?float
    {
        return $this->isRated() ? round(($this->quality + $this->efficiency + $this->timeliness) / 3, 2) : null;
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(SubmissionRatingReport::class, 'report_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class, 'subject_id');
    }

    public function ratedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_by_id');
    }

    public function tags(): HasMany
    {
        return $this->hasMany(SubmissionRatingIpcrTag::class, 'entry_id');
    }

    /** Manila wall-clock date + time, as printed on the report. */
    public function submittedLabel(): array
    {
        $at = Carbon::parse($this->submitted_at)->timezone('Asia/Manila');

        return ['date' => $at->format('n/j/Y'), 'time' => $at->format('g:i A')];
    }
}
