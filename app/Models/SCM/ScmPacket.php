<?php

namespace App\Models\SCM;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScmPacket extends Model
{
    public const STATUSES = ['draft', 'submitted', 'checked', 'locked'];

    protected $table = 'scm_packets';

    protected $fillable = [
        'section_id', 'school_year_id', 'quarter', 'status', 'snapshot', 'snapshot_at',
        'submitted_by', 'submitted_at', 'checked_by', 'checked_at', 'locked_by', 'locked_at',
    ];

    protected $casts = [
        'section_id' => 'integer',
        'school_year_id' => 'integer',
        'quarter' => 'integer',
        'snapshot' => 'array',
        'snapshot_at' => 'datetime',
        'submitted_at' => 'datetime',
        'checked_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    public function isFrozen(): bool
    {
        return $this->status !== 'draft';
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class, 'school_year_id');
    }

    public function characterRatings(): HasMany
    {
        return $this->hasMany(ScmCharacterRating::class, 'packet_id');
    }

    public function narratives(): HasMany
    {
        return $this->hasMany(ScmNarrative::class, 'packet_id');
    }
}
