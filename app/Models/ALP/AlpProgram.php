<?php

namespace App\Models\ALP;

use App\Models\FacultyLoading\Designation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlpProgram extends Model
{
    protected $table = 'alp_programs';

    protected $fillable = ['designation_id', 'code', 'name', 'head_officer_title', 'nature', 'mission', 'objectives', 'logo_file_id', 'status', 'created_by'];

    protected $casts = ['objectives' => 'array'];

    /** What forms print for the head officer unless the program sets its own (e.g. "Prime Minister"). */
    public const DEFAULT_HEAD_OFFICER_TITLE = 'ALP President';

    public function headOfficerTitle(): string
    {
        return trim((string) $this->head_officer_title) !== '' ? trim($this->head_officer_title) : self::DEFAULT_HEAD_OFFICER_TITLE;
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cycles(): HasMany
    {
        return $this->hasMany(AlpProgramCycle::class);
    }
}
