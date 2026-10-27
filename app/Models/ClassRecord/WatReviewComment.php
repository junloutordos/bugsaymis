<?php

namespace App\Models\ClassRecord;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WatReviewComment extends Model
{
    public const KIND_COMMENT = 'comment';
    public const KIND_RETURN = 'return';
    public const KIND_NOTE = 'note';
    public const KIND_RESCHEDULE = 'reschedule';

    protected $table = 'wat_review_comments';

    protected $fillable = ['wat_review_id', 'author_id', 'kind', 'cycle', 'body'];

    protected $casts = ['cycle' => 'integer'];

    public function review(): BelongsTo
    {
        return $this->belongsTo(WatReview::class, 'wat_review_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
