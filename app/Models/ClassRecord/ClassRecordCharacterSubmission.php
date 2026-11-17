<?php

namespace App\Models\ClassRecord;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A subject teacher's "Character Rating complete" flag for one class-record quarter. */
class ClassRecordCharacterSubmission extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_COMPLETE = 'complete';

    protected $table = 'class_record_character_submissions';

    protected $fillable = ['class_record_quarter_id', 'rater_id', 'status', 'signature_cycle', 'completed_at', 'reopened_at', 'reminded_at'];

    protected $casts = [
        'class_record_quarter_id' => 'integer',
        'rater_id' => 'integer',
        'signature_cycle' => 'integer',
        'completed_at' => 'datetime',
        'reopened_at' => 'datetime',
        'reminded_at' => 'datetime',
    ];

    public function quarter(): BelongsTo
    {
        return $this->belongsTo(ClassRecordQuarter::class, 'class_record_quarter_id');
    }

    public function isComplete(): bool
    {
        return $this->status === self::STATUS_COMPLETE;
    }
}
