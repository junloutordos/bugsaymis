<?php

namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

/**
 * An adviser's own Mode for one trait (A–G) of a scholar's Character Rating, replacing the mode computed from the
 * teacher cells. The cells themselves (and the teachers' ratings) are untouched.
 */
class ScmCharacterTraitOverride extends Model
{
    protected $table = 'scm_character_trait_overrides';

    protected $fillable = ['school_year_id', 'quarter', 'student_id', 'trait', 'rating', 'reason', 'updated_by'];

    protected $casts = ['school_year_id' => 'integer', 'quarter' => 'integer', 'student_id' => 'integer'];
}
