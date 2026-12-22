<?php

namespace App\Models\IPCRV2;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of the IPCR rating chain: rows matching (match_type, match_id) are rated by (rater_type, rater_ref).
 * match_id is 0 for types that are not tied to a record. covers_teaching also applies the rule to the teaching and
 * research load of whoever holds the matched position.
 */
class IpcrRaterRule extends Model
{
    public const MATCH_TYPES = ['teaching', 'research', 'designation', 'designation_category', 'work_plan', 'committee_chair', 'committee_member'];

    public const RATER_TYPES = ['supervisor', 'designation', 'role', 'academic_unit_head', 'committee_chair', 'campus_director', 'user'];

    protected $table = 'ipcr_rater_rules';

    protected $fillable = ['match_type', 'match_id', 'rater_type', 'rater_ref', 'covers_teaching', 'is_active'];

    protected $casts = [
        'match_id' => 'integer',
        'covers_teaching' => 'boolean',
        'is_active' => 'boolean',
    ];
}
