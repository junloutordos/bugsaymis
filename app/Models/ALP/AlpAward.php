<?php

namespace App\Models\ALP;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlpAward extends Model
{
    public const CLASSIFICATIONS = ['Competitive Award', 'Special Award', 'Merit Recognition', 'Honorary Recognition', 'Citation', 'Championship Title', 'Other'];

    public const PLACEMENTS = ['Champion', '1st Place', '2nd Place', '3rd Place', '4th Place', '5th Place', 'Gold', 'Silver', 'Bronze', 'Finalist', 'Honorable Mention', 'Unranked', 'Not Applicable'];

    public const LEVELS = ['School/Campus', 'Inter-school', 'District', 'Division/City', 'Provincial', 'Regional', 'Interregional', 'National', 'International'];

    public const FIELDS = ['Academic', 'Science and Technology', 'Research and Innovation', 'Sports and Athletics', 'Arts and Culture', 'Journalism and Communication', 'Leadership and Governance', 'Community Service', 'Other'];

    protected $table = 'alp_awards';

    protected $fillable = ['alp_program_cycle_id', 'title', 'date_received', 'classification', 'classification_other', 'placement', 'level', 'recipient', 'field', 'field_other', 'awarding_body', 'created_by'];

    protected $casts = ['date_received' => 'date:Y-m-d'];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AlpProgramCycle::class, 'alp_program_cycle_id');
    }
}
