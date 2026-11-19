<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One employee's Hazard Pay statement for a review period, as sent to them. */
class HazardEmployeeStatement extends Model
{
    public const SENT        = 'sent';
    public const VIEWED      = 'viewed';
    public const CONFIRMED   = 'confirmed';
    public const CONCERN     = 'concern';
    public const RESOLVED    = 'resolved';
    public const NO_RESPONSE = 'no_response';

    protected $table = 'hazard_employee_statements';

    protected $fillable = [
        'review_id', 'user_id', 'revision', 'snapshot', 'status',
        'viewed_at', 'responded_at', 'email_status', 'email_error',
    ];

    protected $casts = [
        'snapshot'     => 'array',
        'viewed_at'    => 'datetime',
        'responded_at' => 'datetime',
    ];

    public function review(): BelongsTo
    {
        return $this->belongsTo(HazardPeriodReview::class, 'review_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(HazardStatementMessage::class, 'statement_id')->orderBy('id');
    }
}
