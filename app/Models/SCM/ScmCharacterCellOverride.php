<?php

namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

/**
 * An adviser's value for ONE subject teacher's cell in the Character Rating grid (student × trait × teacher column),
 * layered over the teacher's own rating — which is never modified. Where the teacher has no rating for the trait yet
 * the override fills the blank on that teacher's behalf.
 */
class ScmCharacterCellOverride extends Model
{
    protected $table = 'scm_character_cell_overrides';

    protected $fillable = ['school_year_id', 'quarter', 'student_id', 'trait', 'class_record_quarter_id', 'rater_id', 'rating', 'reason', 'is_provisional', 'updated_by'];

    protected $casts = ['school_year_id' => 'integer', 'quarter' => 'integer', 'student_id' => 'integer', 'class_record_quarter_id' => 'integer', 'rater_id' => 'integer', 'is_provisional' => 'boolean'];
}
