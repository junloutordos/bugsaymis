<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HazardReviewSignoff extends Model
{
    public const PENDING   = 'pending';
    public const ENDORSED  = 'endorsed';
    public const RETURNED  = 'returned';

    protected $table = 'hazard_review_signoffs';

    protected $fillable = ['review_id', 'user_id', 'decision', 'remarks', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(HazardPeriodReview::class, 'review_id');
    }
}
