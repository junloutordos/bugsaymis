<?php

namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

/** An adviser's overall Character Rating for one student and quarter, set against the computed mode (e.g. per a DO memo). */
class ScmCharacterOverride extends Model
{
    protected $table = 'scm_character_overrides';

    protected $fillable = ['school_year_id', 'quarter', 'student_id', 'rating', 'memo_ref', 'reason', 'updated_by'];

    protected $casts = ['school_year_id' => 'integer', 'quarter' => 'integer', 'student_id' => 'integer'];
}
