<?php

namespace App\Models\Meetings;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Meeting extends Model
{
    public const STATUS_RECORDING = 'recording';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';
    public const STATUS_PENDING = 'pending';

    /** English + Filipino + Bisaya mixed. Amazon Transcribe has no Bisaya, so it runs as `multi`; the flag tells the cleanup and minutes prompts to expect Bisaya. */
    public const LANG_MULTI3 = 'multi3';

    protected $fillable = [
        'organizer_id', 'title', 'agenda', 'venue', 'language_mode', 'status', 'stage',
        'started_at', 'ended_at', 'ended_reason', 'last_chunk_at', 'duration_ms', 'chunk_count',
        'gaps', 'audio_s3_key', 'audio_format', 'upload_files', 'source', 'audio_purge_after', 'consent_attested_at',
        'transcribe_job_name', 'transcript_cleaned_at', 'speaker_names', 'speaker_suggestions', 'error_message',
        'billable_minutes', 'charged_minutes', 'transcribe_started_at', 'max_duration_ms', 'archived_at', 'archived_by',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'last_chunk_at' => 'datetime',
        'consent_attested_at' => 'datetime',
        'audio_purge_after' => 'date',
        'gaps' => 'array',
        'upload_files' => 'array',
        'speaker_names' => 'array',
        'speaker_suggestions' => 'array',
        'transcript_cleaned_at' => 'datetime',
        'duration_ms' => 'integer',
        'chunk_count' => 'integer',
        'transcribe_started_at' => 'datetime',
        'archived_at' => 'datetime',
        'billable_minutes' => 'integer',
        'charged_minutes' => 'integer',
        'max_duration_ms' => 'integer',
    ];

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(MeetingParticipant::class);
    }

    public function attendees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'meeting_participants', 'meeting_id', 'user_id');
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(MeetingAudioChunk::class);
    }

    public function segments(): HasMany
    {
        return $this->hasMany(MeetingTranscriptSegment::class)->orderBy('idx');
    }

    public function minutes(): HasMany
    {
        return $this->hasMany(MeetingMinutes::class)->orderByDesc('revision');
    }

    public function actionItems(): HasMany
    {
        return $this->hasMany(MeetingActionItem::class);
    }

    /** Audio of a meeting whose minutes were never approved (or that failed) is deleted after this many days. */
    public static function unapprovedPurgeDate(): string
    {
        return now()->addDays(config('meetings.audio_retention_days_unapproved'))->toDateString();
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function isUpload(): bool
    {
        return $this->source === 'upload';
    }

    /** Rows created before normalisation have a null format and hold raw MediaRecorder WebM. */
    public function audioMime(): string
    {
        return $this->audio_format === 'm4a' ? 'audio/mp4' : 'audio/webm';
    }

    /**
     * True when every uploaded file carries an embedded creation time and sorting by it would give a different
     * order from the one the uploader confirmed. Advisory only — the order is never changed silently.
     */
    public function uploadOrderDiffers(): bool
    {
        $files = collect($this->upload_files ?? []);
        if ($files->count() < 2 || $files->contains(fn ($f) => empty($f['creation_time']))) {
            return false;
        }
        $byTime = $files->sortBy(fn ($f) => strtotime($f['creation_time']))->pluck('index')->values()->all();

        return $byTime !== $files->pluck('index')->values()->all();
    }

    /** Organizer, listed participants, and Administrators. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isSuperAdmin()) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('organizer_id', $user->id)
                ->orWhereHas('participants', fn (Builder $p) => $p->where('user_id', $user->id));
        });
    }

    /** "spk_1" → renamed label if set, else "Speaker 2". */
    public function speakerLabel(?string $raw): string
    {
        $raw = $raw ?: 'spk_0';
        $names = $this->speaker_names ?? [];
        if (! empty($names[$raw])) {
            return $names[$raw];
        }

        return 'Speaker '.(((int) preg_replace('/\D/', '', $raw)) + 1);
    }
}
