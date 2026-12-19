<?php

namespace App\Models\IHeat;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One committee member's decision on an assessment under review. */
class Signoff extends Model
{
    public const PENDING  = 'pending';
    public const APPROVED = 'approved';
    public const RETURNED = 'returned';
    public const DECLINED = 'declined';

    protected $table = 'iheat_signoffs';

    protected $fillable = ['assessment_id', 'user_id', 'decision', 'remarks', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
