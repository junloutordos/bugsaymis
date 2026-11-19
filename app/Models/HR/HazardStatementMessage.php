<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HazardStatementMessage extends Model
{
    public const CONFIRM  = 'confirm';
    public const CONCERN  = 'concern';
    public const REPLY    = 'reply';
    public const DECISION = 'decision';

    public const ACCEPTED = 'accepted';
    public const ADJUSTED = 'adjusted';
    public const DECLINED = 'declined';

    protected $table = 'hazard_statement_messages';

    protected $fillable = ['statement_id', 'revision', 'author_id', 'kind', 'body', 'days', 'evidence_key', 'decision'];

    protected $casts = ['days' => 'array'];

    public function statement(): BelongsTo
    {
        return $this->belongsTo(HazardEmployeeStatement::class, 'statement_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
